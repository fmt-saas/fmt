<?php

use equal\text\TextTransformer;
use finance\accounting\AccountChart;
use finance\accounting\FiscalPeriod;
use finance\accounting\FiscalYear;
use finance\bank\BankAccount;
use finance\bank\CondominiumBankAccount;
use hr\employee\Employee;
use hr\role\Role;
use hr\role\RoleAssignment;
use identity\Identity;
use identity\IdentityType;
use purchase\supplier\Supplier;
use purchase\supplier\Suppliership;
use realestate\finance\accounting\CondoFund;
use realestate\ownership\Owner;
use realestate\ownership\Ownership;
use realestate\ownership\OwnershipCommunicationPreference;
use realestate\property\Apportionment;
use realestate\property\Condominium;
use realestate\property\PropertyEntrance;
use realestate\property\PropertyLot;
use realestate\property\PropertyLotApportionmentShare;
use realestate\property\PropertyLotNature;
use realestate\property\PropertyLotOwnership;
use fmt\import\DataImport;
use fmt\setting\Setting;
use finance\bank\OwnershipBankAccount;
[$params, $providers] = eQual::announce([
    'description'   => "Imports a condominium data import.",
    'params'        => [
        'id' => [
            'type'           => 'many2one',
            'description'    => "Identifier of the targeted DataImport object.",
            'foreign_object' => 'fmt\\import\\DataImport',
            'required'       => true
        ]
    ],
    'access'        => [
        'visibility' => 'protected'
    ],
    'response'      => [
        'accept-origin' => '*',
        'content-type'  => 'application/json'
    ],
    'providers'     => ['context', 'orm', 'auth']
]);

['context' => $context, 'orm' => $orm, 'auth' => $auth] = $providers;

$linkOwnershipBankAccount = function ($condo_id, $ownership_id, $owner_identity_id, $iban) {
    $iban = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) $iban));
    if(!$condo_id || !$ownership_id || !$owner_identity_id || !$iban) {
        return null;
    }

    $bankAccount = BankAccount::search([
            ['owner_identity_id', '=', $owner_identity_id],
            ['bank_account_iban', '=', $iban]
        ])
        ->read(['ownership_id'])
        ->first();

    if(!$bankAccount) {
        $bankAccount = BankAccount::create([
                'owner_identity_id' => $owner_identity_id,
                'ownership_id'      => $ownership_id,
                'bank_account_iban' => $iban
            ])
            ->read(['ownership_id'])
            ->first();
    }
    elseif(!$bankAccount['ownership_id']) {
        BankAccount::id($bankAccount['id'])
            ->update(['ownership_id' => $ownership_id]);
    }

    $ownershipBankAccount = OwnershipBankAccount::search([
            ['condo_id', '=', $condo_id],
            ['ownership_id', '=', $ownership_id],
            ['bank_account_id', '=', $bankAccount['id']]
        ])
        ->first();

    if(!$ownershipBankAccount) {
        $ownershipBankAccount = OwnershipBankAccount::create([
                'condo_id'          => $condo_id,
                'ownership_id'      => $ownership_id,
                'owner_identity_id' => $owner_identity_id,
                'bank_account_id'   => $bankAccount['id']
            ])
            ->first();
    }

    return $ownershipBankAccount;
};

$linkExternalRepresentativeBankAccounts = function ($condo_id, $ownership_id) use($linkOwnershipBankAccount) {
    $ownership = Ownership::id($ownership_id)
        ->read(['has_external_representative', 'representative_identity_id'])
        ->first();

    if(
        !$ownership
        || !$ownership['has_external_representative']
        || !$ownership['representative_identity_id']
    ) {
        return;
    }

    $bankAccounts = BankAccount::search([
            ['owner_identity_id', '=', $ownership['representative_identity_id']],
            ['is_active', '=', true]
        ])
        ->read(['bank_account_iban']);

    foreach($bankAccounts as $bankAccount) {
        $linkOwnershipBankAccount(
            $condo_id,
            $ownership_id,
            $ownership['representative_identity_id'],
            $bankAccount['bank_account_iban']
        );
    }
};

$parseMultilangFieldValue = function ($value): ?array {
    if(!is_string($value)) {
        return null;
    }

    $value = trim($value);
    if(!str_starts_with($value, '{') || !str_ends_with($value, '}')) {
        return null;
    }

    $translations = json_decode($value, true);
    if(json_last_error() !== JSON_ERROR_NONE) {
        // Also accept JSON-like objects whose two-letter language keys are not quoted.
        $normalized_value = preg_replace('/([,{]\s*)([a-z]{2})(\s*:)/i', '$1"$2"$3', $value);
        $translations = json_decode($normalized_value, true);
    }

    if(json_last_error() !== JSON_ERROR_NONE || !is_array($translations) || !$translations) {
        return null;
    }

    $result = [];
    foreach($translations as $lang => $translation) {
        if(!is_string($lang) || !preg_match('/^[a-z]{2}$/i', $lang) || !is_string($translation)) {
            return null;
        }

        $result[strtolower($lang)] = $translation;
    }

    return $result;
};

$result = [
    'created'   => 0,
    'updated'   => 0,
    'ignored'   => 0,
    'errors'    => 0,
    'processed' => 0,
    'logs'      => []
];

$dataImport = DataImport::id($params['id'])
    ->read(['name', 'status', 'import_type', 'logs', 'condo_id'])
    ->first();

if(!$dataImport) {
    throw new Exception('unknown_data_import', EQ_ERROR_UNKNOWN_OBJECT);
}

if($dataImport['import_type'] !== 'condominium_import') {
    throw new Exception('invalid_data_import_type', EQ_ERROR_INVALID_PARAM);
}

if($dataImport['status'] !== 'ready') {
    throw new Exception('wrong_data_import_status', EQ_ERROR_UNKNOWN_OBJECT);
}

$user_id = $auth->userId();

// Make sure there is no filter for the current user on condo_id.
Setting::assert_value('fmt', 'organization', 'user.condo_id', null, ['user_id' => $user_id]);
Setting::set_value('fmt', 'organization', 'user.condo_id', null, ['user_id' => $user_id]);

$data = eQual::run('get', 'fmt_import_DataImport_parse', ['id' => $params['id']]);

try {
        $map_roles_ids = [];

        $map_external_representatives = [];
        $map_owners_identity = [];
        $map_ownerships = [];
        $created_owner_ids = [];
        $map_property_entrances = [];
        $map_property_lots = [];
        $map_apportionments = [];

        $condominium = null;
        $roles = Role::search()->read(['id', 'code']);
        foreach($roles as $role_id => $role) {
            $map_roles_ids[$role['code']] = $role['id'];
        }

        /*
        if(preg_match_all('/\d+/', $dataImport['name'], $matches)) {
            $condominium = Condominium::id((int) $matches[0])->first();
        }

        if(!$condominium) {
            $condominium = Condominium::create(['managing_agent_id' => 1])->first();
        }
        */

        $events = $orm->disableEvents();

        // here, we assume that data is valid and complete

        foreach($data['Condominium'] as $condominium_data) {

            $condominiumIdentity = Identity::create([
                    'type_id'                   => 3,
                    'type'                      => "CO",
                    'description'               => null,
                    'bank_account_iban'         => null,
                    'bank_account_bic'          => null,
                    'legal_name'                => $condominium_data['name'],
                    'nationality'               => "BE",
                    'has_vat'                   => $condominium_data['has_vat'],
                    'vat_number'                => $condominium_data['vat_number'],
                    'registration_number'       => $condominium_data['registration_number'],
                    'lang_id'                   => ['en' => 1, 'fr' => 2, 'nl' => 3][$condominium_data['lang']],
                    'address_street'            => $condominium_data['street'],
                    'address_city'              => $condominium_data['city'],
                    'address_zip'               => $condominium_data['zip'],
                    'address_country'           => $condominium_data['country'],
                ])
                ->do('refresh_bank_accounts')
                ->do('refresh_addresses')
                ->first();

            $condo_code = null;
            if($condominium_data['code']) {
                $condo_code = str_pad((string) $condominium_data['code'], 6, '0', STR_PAD_LEFT);
            }

            $fiscal_year_start = null;
            if($condominium_data['fiscal_year_start']) {
                $fiscal_year_start = strtotime($condominium_data['fiscal_year_start']);
            }

            $fiscal_year_end = null;
            if($condominium_data['fiscal_year_end']) {
                $fiscal_year_end = strtotime($condominium_data['fiscal_year_end']);
            }

            $fiscal_period = strtoupper($condominium_data['fiscal_period'] ?? '');

            $expense_mode = strtolower($condominium_data['expense_mode'] ?? '');

            $condominium = Condominium::create([
                    'code'                      => $condo_code,
                    'legal_name'                => $condominium_data['name'],
                    'managing_agent_id'         => 1,
                    'cadastral_number'          => $condominium_data['cadastral_number'],
                    'fiscal_year_start'         => $fiscal_year_start,
                    'fiscal_year_end'           => $fiscal_year_end,
                    'fiscal_period_frequency'   => in_array($fiscal_period, ['Q','T','S','A'], true)
                        ? $fiscal_period
                        : [
                            'quarterly'      => 'Q',
                            'tertially'      => 'T',
                            'semi-annually'  => 'S',
                            'annually'       => 'A'
                        ][strtolower($fiscal_period)] ?? 'A',
                    'expense_management_mode'   => in_array($expense_mode, ['real_expenses', 'provisions'], true)
                        ? $expense_mode
                        : 'provisions',
                    'identity_id'               => $condominiumIdentity['id'],
                    // #memo - this is required for CondoLang Sync
                    'lang_id'                   => ['en' => 1, 'fr' => 2, 'nl' => 3][$condominium_data['lang']]
                ])
                ->do('sync_primary_lang')
                ->first();

            $defaultEmployee = Employee::search([], ['limit' => 1])->first();
            $managerEmployee = Employee::search(['id', '=', $condominium_data['manager_code']])->first();
            $accountantEmployee = Employee::search(['id', '=', $condominium_data['accountant_code']])->first();

            if($accountantEmployee) {
                RoleAssignment::create([
                    'condo_id'      => $condominium['id'],
                    'employee_id'   => $accountantEmployee['id'],
                    'role_id'       => $map_roles_ids['accountant']
                ]);
            }
            else {
                RoleAssignment::create([
                    'condo_id'      => $condominium['id'],
                    'employee_id'   => $defaultEmployee['id'],
                    'role_id'       => $map_roles_ids['accountant']
                ]);
            }

            if($managerEmployee) {
                RoleAssignment::create([
                    'condo_id'      => $condominium['id'],
                    'employee_id'   => $managerEmployee['id'],
                    'role_id'       => $map_roles_ids['condo_manager']
                ]);
            }
            else {
                RoleAssignment::create([
                    'condo_id'      => $condominium['id'],
                    'employee_id'   => $defaultEmployee['id'],
                    'role_id'       => $map_roles_ids['condo_manager']
                ]);
            }

            // #memo - chart of accounts is created at Condominium validation

            // #memo - only one condominium is expected
            break;
        }

        foreach($data['Bank_accounts'] as $bank_account) {

            $bank_account_type = [
                            'current'       => 'bank_current',
                            'savings'       => 'bank_savings',
                        ][$bank_account['type']] ?? strtolower($bank_account['type']);

            $description_translations = $parseMultilangFieldValue($bank_account['description']);
            $description_lang = $description_translations ? array_key_first($description_translations) : null;
            $description = $description_lang
                ? $description_translations[$description_lang]
                : $bank_account['description'];

            $condominium_bank_account = CondominiumBankAccount::create([
                    'condo_id'              => $condominium['id'],
                    'owner_identity_id'     => $condominiumIdentity['id'] ?? null,
                    'description'           => $description,
                    'bank_account_type'     => $bank_account_type,
                    'bank_account_iban'     => $bank_account['iban'],
                    'is_primary'            => (bool) $bank_account['is_primary'] && $bank_account_type === 'bank_current',
                    'is_primary_reserve'    => (bool) $bank_account['is_primary'] && $bank_account_type === 'bank_savings'
                ], $description_lang)
                ->first();

            if($description_translations) {
                foreach($description_translations as $lang => $translated_description) {
                    if($lang === $description_lang) {
                        continue;
                    }

                    CondominiumBankAccount::id($condominium_bank_account['id'])
                        ->update(['description' => $translated_description], $lang);
                }
            }
        }

        foreach($data['External_representatives'] as $external_representative) {

            $identity = null;
            $type = $external_representative['type'];

            // attempt to find existing identity by registration number
            $registration_number = $external_representative['registration_number'] ?? $external_representative['citizen_identification'];

            if($registration_number && strlen($registration_number) > 0) {
                $identity = Identity::search(['registration_number', '=', $registration_number])->read(['id'])->first();

                if($identity) {
                    $result['logs'][] = "INFO- retrieved identity id {$identity['id']} for external representative with code {$external_representative['code']} based on registration_number `{$registration_number}`";
                }
            }

            if(!$identity) {

                $zip = $external_representative['zip'];
                $country = $external_representative['country'];

                if($type === 'IN') {
                    $legal_name = TextTransformer::toAscii($external_representative['firstname'] . ' ' . $external_representative['lastname']);
                }
                else {
                    $legal_name = TextTransformer::toAscii($external_representative['lastname']);
                }

                $legal_name = str_replace(['\'', ' '], '-', $legal_name);
                // attempt to find existing identity by slug
                if(strlen($type) > 0 && strlen($legal_name) > 0 && strlen($zip) > 0 && strlen($country) > 0) {
                    $slug_parts = [
                            $type,
                            $legal_name,
                            $zip,
                            $country
                        ];

                    $slug = strtolower(implode('-', array_filter($slug_parts)));
                    if(strlen($slug) > 255) {
                        $slug = substr($slug, 0, 255);
                    }
                    $slug_hash = md5($slug);

                    $result['logs'][] = "INFO- searching identity for external representative  with code {$external_representative['code']} with hash `{$slug_hash}` (slug `$slug`)";

                    $identity = Identity::search(['slug_hash', '=', $slug_hash])->read(['id'])->first();

                    if($identity) {
                        $result['logs'][] = "INFO- retrieved identity id {$identity['id']} for external representative with code {$external_representative['code']} based on hash `{$slug_hash}`";
                    }

                }
            }

            // create a new identity
            if(!$identity) {
                $type = IdentityType::search(['code', '=', $external_representative['type']])
                    ->read(['id'])
                    ->first();

                $date_of_birth = null;
                if($external_representative['date_of_birth']) {
                    $date_of_birth = strtotime($external_representative['date_of_birth']);
                }

                $is_individual = $external_representative['type'] === 'IN';

                $identity = Identity::create([
                        'type_id'                   => $type['id'],
                        'bank_account_iban'         => $external_representative['iban_1'],
                        'has_vat'                   => $external_representative['vat_number'] ? true : false,
                        'vat_number'                => $external_representative['vat_number'] ?? null,
                        'registration_number'       => $external_representative['registration_number'],
                        'citizen_identification'    => $external_representative['citizen_identification'],
                        'legal_name'                => $is_individual ? null : $external_representative['lastname'],
                        'firstname'                 => $is_individual ? $external_representative['firstname'] : null,
                        'lastname'                  => $is_individual ? $external_representative['lastname'] : null,
                        'gender'                    => ['Madame' => 'F', 'Monsieur' => 'M'][$external_representative['title'] ?? ''] ?? null,
                        'title'                     => ['Madame' => 'Mrs', 'Monsieur' => 'Mr'][$external_representative['title'] ?? ''] ?? null,
                        'date_of_birth'             => $date_of_birth,
                        'lang_id'                   => ['en' => 1, 'fr' => 2, 'nl' => 3][$external_representative['lang']],
                        'address_street'            => $external_representative['street'],
                        'address_city'              => $external_representative['city'],
                        'address_zip'               => $external_representative['zip'],
                        'address_country'           => $external_representative['country'],
                        'email'                     => $external_representative['email_1'],
                        'email_alt'                 => $external_representative['email_2'],
                        'phone'                     => ($external_representative['phone_1']) ?: $external_representative['mobile_2'],
                        'mobile'                    => ($external_representative['mobile_1']) ?: $external_representative['phone_2'],
                    ])
                    // #memo - events are deactivated
                    ->do('refresh_legal_name')
                    ->do('refresh_bank_accounts')
                    ->do('refresh_addresses')
                    ->do('refresh_registration_number')
                    ->read(['slug_hash'])
                    ->first();

                $result['logs'][] = "INFO- created new identity id {$identity['id']} for external representative with code {$external_representative['code']}";

                try {

                    if($external_representative['iban_2'] ?? false) {
                        BankAccount::create([
                            'owner_identity_id' => $identity['id'],
                            'bank_account_iban' => $external_representative['iban_2'],
                        ]);
                    }
                    if($external_representative['iban_3'] ?? false) {
                        BankAccount::create([
                            'owner_identity_id' => $identity['id'],
                            'bank_account_iban' => $external_representative['iban_3'],
                        ]);
                    }

                }
                catch(Exception $e) {
                    // do nothing
                }
            }


            $map_external_representatives[$external_representative['code']] = $identity['id'];
        }

        foreach($data['Owners'] as $owner) {

            $identity = null;
            $type = $owner['type'];

            // attempt to find existing identity by registration number
            $registration_number = ($owner['registration_number'] ?? null) ?: ($owner['citizen_identification'] ?? null);

            if($registration_number && strlen($registration_number) > 0) {
                $identity = Identity::search(['registration_number', '=', $registration_number])->read(['id'])->first();

                if($identity) {
                    $result['logs'][] = "INFO- retrieved identity id {$identity['id']} for owner with code {$owner['code']} based on registration_number `{$registration_number}`";
                }
            }

            if(!$identity) {

                $zip = $owner['zip'];
                $country = $owner['country'];

                if($type === 'IN') {
                    $legal_name = TextTransformer::toAscii($owner['firstname'] . ' ' . $owner['lastname']);
                }
                else {
                    $legal_name = TextTransformer::toAscii($owner['lastname']);
                }

                $legal_name = str_replace(['\'', ' '], '-', $legal_name);
                // attempt to find existing identity by slug
                if(strlen($type) > 0 && strlen($legal_name) > 0 && strlen($zip) > 0 && strlen($country) > 0) {
                    $slug_parts = [
                            $type,
                            $legal_name,
                            $zip,
                            $country
                        ];

                    $slug = strtolower(implode('-', array_filter($slug_parts)));
                    if(strlen($slug) > 255) {
                        $slug = substr($slug, 0, 255);
                    }
                    $slug_hash = md5($slug);

                    $result['logs'][] = "INFO- searching identity for owner with code {$owner['code']} with hash `{$slug_hash}` (slug `$slug`)";

                    $identity = Identity::search(['slug_hash', '=', $slug_hash])->read(['id'])->first();

                    if($identity) {
                        $result['logs'][] = "INFO- retrieved identity id {$identity['id']} for owner with code {$owner['code']} based on hash `{$slug_hash}`";
                    }
                }
            }

            // create a new identity
            if(!$identity) {
                $type = IdentityType::search(['code', '=', $owner['type']])
                    ->read(['id'])
                    ->first();

                $date_of_birth = null;
                if($owner['date_of_birth']) {
                    $date_of_birth = strtotime($owner['date_of_birth']);
                }

                $is_individual = $owner['type'] === 'IN';

                $identity = Identity::create([
                        'type_id'                   => $type['id'],
                        'bank_account_iban'         => $owner['iban_1'],
                        'has_vat'                   => $owner['vat_number'] ? true : false,
                        'vat_number'                => $owner['vat_number'] ?? null,
                        'registration_number'       => $owner['registration_number'],
                        'citizen_identification'    => $owner['citizen_identification'],
                        'legal_name'                => $is_individual ? null : $owner['lastname'],
                        'firstname'                 => $is_individual ? $owner['firstname'] : null,
                        'lastname'                  => $is_individual ? $owner['lastname'] : null,
                        'gender'                    => ['Madame' => 'F', 'Monsieur' => 'M'][$owner['title'] ?? ''] ?? null,
                        'title'                     => ['Madame' => 'Mrs', 'Monsieur' => 'Mr'][$owner['title'] ?? ''] ?? null,
                        'date_of_birth'             => $date_of_birth,
                        'lang_id'                   => ['en' => 1, 'fr' => 2, 'nl' => 3][$owner['lang']],
                        'address_street'            => $owner['street'],
                        'address_city'              => $owner['city'],
                        'address_zip'               => $owner['zip'],
                        'address_country'           => $owner['country'],
                        'email'                     => $owner['email_1'],
                        'email_alt'                 => $owner['email_2'],
                        'phone'                     => ($owner['phone_1']) ?: $owner['mobile_2'],
                        'mobile'                    => ($owner['mobile_1']) ?: $owner['phone_2'],
                    ])
                    // #memo - events are deactivated
                    ->do('refresh_legal_name')
                    ->do('refresh_bank_accounts')
                    ->do('refresh_addresses')
                    ->do('refresh_registration_number')
                    ->read(['slug_hash'])
                    ->first();

                $result['logs'][] = "INFO- created new identity id {$identity['id']} for owner with code {$owner['code']}";

                try {

                    if($owner['iban_2'] ?? false) {
                        BankAccount::create([
                            'owner_identity_id' => $identity['id'],
                            'bank_account_iban' => $owner['iban_2'],
                        ]);
                    }
                    if($owner['iban_3'] ?? false) {
                        BankAccount::create([
                            'owner_identity_id' => $identity['id'],
                            'bank_account_iban' => $owner['iban_3'],
                        ]);
                    }

                }
                catch(Exception $e) {
                    // do nothing
                }
            }

            $map_owners_identity[$owner['code']] = $identity['id'];

            $result['logs'][] = "INFO- assigned identity id {$identity['id']} to owner with code {$owner['code']}";
        }

        $ownerships_with_active_lots = [];
        foreach($data['Ownerships_history'] as $ownership_history) {
            if(!strtotime($ownership_history['date_to'])) {
                $ownerships_with_active_lots[$ownership_history['ownership_code']] = true;
            }
        }

        // ownerships pass 1 - create ownerships
        foreach($data['Ownerships_history'] as $ownership_history) {
            // prevent creating same ownership multiple times
            $ownership_id = $map_ownerships[$ownership_history['ownership_code']] ?? null;

            $date_to = strtotime($ownership_history['date_to']);
            if(!$date_to || isset($ownerships_with_active_lots[$ownership_history['ownership_code']])) {
                $date_to = null;
            }

            if(!$ownership_id) {
                $ownershipObject = Ownership::create([
                        'condo_id'          => $condominium['id'],
                        'date_from'         => strtotime($ownership_history['date_from']),
                        'date_to'           => $date_to,
                        // #memo - cannot be empty
                        'address_recipient' =>  ' '
                    ])
                    ->first();

                $map_ownerships[$ownership_history['ownership_code']] = $ownershipObject['id'];
                $result['logs'][] = "INFO- assigned id {$ownershipObject['id']} to ownership with code {$ownership_history['ownership_code']}";
            }
        }

        // ownerships pass 2 - create owners and link to ownerships
        $map_ownership_owners_ids = [];

        foreach($data['Ownerships'] as $ownership) {

            $ownership_id = $map_ownerships[$ownership['code']] ?? null;

            if(!$ownership_id) {
                // alert: should not happen
                $result['logs'][] = "ERR - unable to retrieve ownership with code {$ownership['code']}";
                continue;
            }

            Ownership::id($ownership_id)->update(['shares_total' => $ownership['shares_total']]);

            $identity_id = $map_owners_identity[$ownership['owner_code']] ?? null;

            if(!$identity_id) {
                // alert: should not happen
                $result['logs'][] = "ERR - unable to retrieve identity for owner with code {$ownership['owner_code']}";
                continue;
            }

            $ownerObject = Owner::create([
                    'condo_id'              => $condominium['id'],
                    'ownership_id'          => $ownership_id,
                    'shares_full_property'  => $ownership['shares_full_property'] ?? 0,
                    'shares_bare_property'  => $ownership['shares_bare_property'],
                    'shares_usufruct'       => $ownership['shares_usufruct'],
                    'identity_id'           => $identity_id
                ])
                ->first();

            $map_ownership_owners_ids[$ownership['code']][$ownership['owner_code']] = $ownerObject['id'];
            $created_owner_ids[] = $ownerObject['id'];
        }

        // ownerships pass 3 - set ownership_type
        foreach($data['Ownerships'] as $ownership) {
            $ownership_id = $map_ownerships[$ownership['code']] ?? null;

            if(!$ownership_id) {
                // alert: should not happen
                $result['logs'][] = "ERR - unable to retrieve ownership with code {$ownership['code']}";
                continue;
            }

            if(count(array_keys($map_ownership_owners_ids[$ownership['code']])) > 1) {
                Ownership::id($ownership_id)->update(['ownership_type' => 'joint']);
            }
        }

        // ownerships pass 4 - link representatives
        foreach($data['Ownerships'] as $ownership) {

            $ownership_id = $map_ownerships[$ownership['code']] ?? null;

            if(!$ownership_id) {
                // alert: should not happen
                $result['logs'][] = "ERR - unable to retrieve ownership with code {$ownership['code']}";
                continue;
            }

            if(isset($ownership['representative_owner_code'])) {
                $owner_id = $map_ownership_owners_ids[$ownership['code']][$ownership['representative_owner_code']] ?? null;

                if(!$owner_id) {
                    // alert: should not happen
                    $result['logs'][] = "ERR - unable to retrieve owner with code {$ownership['representative_owner_code']}";
                    continue;
                }

                $representative_identity_id = $map_owners_identity[$ownership['representative_owner_code']] ?? null;

                if($representative_identity_id) {
                    Ownership::id($ownership_id)
                        ->update([
                            'has_representative'        => true,
                            'representative_owner_id'   => $owner_id
                        ]);
                }
            }

            if(isset($ownership['external_representative_code'])) {
                $identity_id = $map_external_representatives[$ownership['external_representative_code']];

                if(!$identity_id) {
                    // alert: should not happen
                    $result['logs'][] = "ERR - unable to retrieve identity_id for external_representative with code {$ownership['external_representative_code']}";
                    continue;
                }

                Ownership::id($ownership_id)->update([
                        'has_external_representative'   => true,
                        'representative_identity_id'    => $identity_id
                    ]);

            }
        }

        // Entrances
        foreach($data['Entrances'] as $entrance) {
            $name_translations = $parseMultilangFieldValue($entrance['name']);
            $name_lang = $name_translations ? array_key_first($name_translations) : null;
            $name = $name_lang
                ? $name_translations[$name_lang]
                : $entrance['name'];

            $propertyEntrance = PropertyEntrance::create([
                    'name'              => $name,
                    'address_street'    => $entrance['street'],
                    'address_city'      => $entrance['city'],
                    'address_zip'       => $entrance['zip'],
                    'address_country'   => $entrance['country'],
                    'condo_id'          => $condominium['id']
                ], $name_lang)
                ->first();

            if($name_translations) {
                foreach($name_translations as $lang => $translated_name) {
                    if($lang === $name_lang) {
                        continue;
                    }

                    PropertyEntrance::id($propertyEntrance['id'])
                        ->update(['name' => $translated_name], $lang);
                }
            }

            $map_property_entrances[$entrance['code']] = $propertyEntrance['id'];
        }

        // Lots
        foreach($data['Lots'] as $index => $lot) {

            // #todo - complete
            $nature = [
                'APPARTEMENT'   => 'apartment',
                'APARTMENT'     => 'apartment',
                'PARKING'       => 'parking',
                'GARAGE'        => 'garage',
                'ROOM'          => 'room'
                ][$lot['nature']] ?? strtolower($lot['nature']);

            $propertyLotNature = PropertyLotNature::search(['code', '=', $nature])
                ->read(['id'])
                ->first();

            if(!$propertyLotNature) {
                // alert: should not happen
                $result['logs'][] = "ERR - unable to retrieve nature for property_lot with nature {$lot['nature']} in 'Lots' at line " . ($index + 2);
                continue;
            }

            $primary_lot_id = $map_property_lots[$lot['primary_lot_code']] ?? null;
            $is_primary = ($primary_lot_id === null);

            $propertyLot = PropertyLot::create([
                    'property_lot_ref'      => $lot['ref'],
                    'nature_id'             => $propertyLotNature['id'],
                    'property_entrance_id'  => $map_property_entrances[$lot['entrance_code']] ?? null,
                    'condo_id'              => $condominium['id'],
                    'cadastral_number'      => $lot['cadastral_number'],
                    'lot_floor'             => $lot['floor'],
                    'lot_column'            => $lot['column'],
                    'lot_letterbox'         => $lot['letterbox'],
                    'lot_area'              => $lot['area'],
                    'is_primary'            => $is_primary,
                    'primary_lot_id'        => $primary_lot_id
                ])
                ->first();

            $map_property_lots[$lot['code']] = $propertyLot['id'];
        }

        // ownerships history
        foreach($data['Ownerships_history'] as $index => $ownership_history) {
            $ownership_id = $map_ownerships[$ownership_history['ownership_code']] ?? null;

            if(!$ownership_id) {
                // alert: should not happen
                $result['logs'][] = "ERR - unable to retrieve ownership_id for ownership_history {$ownership_history['ownership_code']} in 'Ownerships_history' at line " . ($index + 2);
                continue;
            }

            $property_lot_id = $map_property_lots[$ownership_history['lot_code']] ?? null;

            if(!$property_lot_id) {
                // alert: should not happen
                continue;
            }

            $date_to = strtotime($ownership_history['date_to']);
            if(!$date_to) {
                $date_to = null;
            }

            PropertyLotOwnership::create([
                    'condo_id'          => $condominium['id'],
                    'property_lot_id'   => $property_lot_id,
                    'ownership_id'      => $ownership_id,
                    'date_from'         => strtotime($ownership_history['date_from']),
                    'date_to'           => $date_to
                ]);

            if(!$date_to) {
                PropertyLot::id($property_lot_id)->update(['active_ownership_id' => $ownership_id]);
            }

        }

        foreach($data['Ownerships_com_prefs'] as $communication_preferences) {
            $ownership_id = $map_ownerships[$communication_preferences['ownership_code']] ?? null;

            if(!$ownership_id) {
                // alert: should not happen
                continue;
            }

            $preferences = ['general_assembly_call', 'general_assembly_minutes', 'expense_statement', 'fund_request', 'technical_communication'];

            $ownership = Ownership::id($ownership_id)
                ->read([
                    'has_external_representative',
                    'representative_identity_id',
                    'representative_owner_id' => ['identity_id']
                ])
                ->first();

            $representative_owner_id = $ownership['representative_owner_id']['id'] ?? null;
            $representative_owner_identity_id = $ownership['representative_owner_id']['identity_id'] ?? null;
            $has_external_representative = $ownership['has_external_representative'] ?? false;

            // Create preferences for the representative owner only when there is no external representative.
            foreach($preferences as $preference) {
                if($has_external_representative || !$communication_preferences[$preference]) {
                    continue;
                }

                $values = [
                    'condo_id'                              => $condominium['id'],
                    'ownership_id'                          => $ownership_id,
                    'is_owner'                              => true,
                    'identity_id'                           => $representative_owner_identity_id,
                    'owner_id'                              => $representative_owner_id,
                    'communication_reason'                  => strtolower($preference),
                    'has_channel_email'                     => false,
                    'has_channel_postal'                    => false,
                    'has_channel_postal_registered'         => false,
                    'has_channel_postal_registered_receipt' => false
                ];

                $parts = explode(',', $communication_preferences[$preference]);
                foreach($parts as $part) {
                    $channel = trim($part);
                    if($channel === 'email') {
                        $values['has_channel_email'] = true;
                        continue;
                    }
                    if($channel === 'postal') {
                        $values['has_channel_postal'] = true;
                        continue;
                    }
                    if($channel === 'registered') {
                        $values['has_channel_postal_registered'] = true;
                        continue;
                    }
                    if($channel === 'registered_receipt') {
                        $values['has_channel_postal_registered_receipt'] = true;
                        continue;
                    }
                }

                OwnershipCommunicationPreference::create($values);
            }

            // Create preferences for the external representative, if any.
            $external_representative_identity_id = $ownership['representative_identity_id'] ?? null;
            if($has_external_representative && $external_representative_identity_id) {
                foreach($preferences as $preference) {
                    OwnershipCommunicationPreference::create([
                        'condo_id'                              => $condominium['id'],
                        'ownership_id'                          => $ownership_id,
                        'is_owner'                              => false,
                        'identity_id'                           => $external_representative_identity_id,
                        'owner_id'                              => null,
                        'communication_reason'                  => strtolower($preference),
                        'has_channel_email'                     => true,
                        'has_channel_postal'                    => false,
                        'has_channel_postal_registered'         => false,
                        'has_channel_postal_registered_receipt' => false
                    ]);
                }
            }

            if($communication_preferences['ownership_title']) {
                Ownership::id($ownership_id)->update(['address_recipient' => $communication_preferences['ownership_title']]);
            }

        }

        // Apport_keys
        foreach($data['Apport_keys'] as $apportionment_key) {

            $is_statutory = ($apportionment_key['code'] === 'stat');

            $description_translations = $parseMultilangFieldValue($apportionment_key['description']);
            $description_lang = $description_translations ? array_key_first($description_translations) : null;
            $description = $description_lang
                ? $description_translations[$description_lang]
                : $apportionment_key['description'];

            $apportionment = Apportionment::create([
                    'condo_id'          => $condominium['id'],
                    'description'       => $description,
                    'total_shares'      => $apportionment_key['total_shares'],
                    'is_statutory'      => $is_statutory
                ], $description_lang)
                ->first();

            if($description_translations) {
                foreach($description_translations as $lang => $translated_description) {
                    if($lang === $description_lang) {
                        continue;
                    }

                    Apportionment::id($apportionment['id'])
                        ->update(['description' => $translated_description], $lang);
                }
            }

            $map_apportionments[$apportionment_key['code']] = $apportionment['id'];
        }

        // Apport_shares
        foreach($data['Apport_shares'] as $apportionment_share) {

            $apportionment_id = $map_apportionments[$apportionment_share['apport_key_code']] ?? null;
            $property_lot_id = $map_property_lots[$apportionment_share['lot_code']] ?? null;

            if(!$apportionment_id) {
                // alert: should not happen
                continue;
            }

            if(!$property_lot_id) {
                // alert: should not happen
                continue;
            }

            PropertyLotApportionmentShare::create([
                    'condo_id'              => $condominium['id'],
                    'apportionment_id'      => $apportionment_id,
                    'property_lot_id'       => $property_lot_id,
                    'property_lot_shares'   => $apportionment_share['lot_shares']
                ]);
        }

        // Supplierships
        foreach($data['Supplierships'] as $suppliership) {

            $supplier = null;
            if(str_starts_with($suppliership['supplier_code'], 'uuid-')) {
                $uuid = substr($suppliership['supplier_code'], 5);
                $supplier = Supplier::search(['uuid', '=', $uuid])->first();
            }
            else {
                $supplier = Supplier::id((int) $suppliership['supplier_code'])->first();
            }

            if(!$supplier) {
                // alert: should not happen
                continue;
            }

            Suppliership::create([
                    'condo_id'      => $condominium['id'],
                    'supplier_id'   => $supplier['id']
                ]);
        }


        $orm->enableEvents($events);

        // trigger refresh & sync events on created objects

        if(count($created_owner_ids)) {
            Owner::ids(array_values(array_unique($created_owner_ids)))->do('sync_from_identity');
        }

        Condominium::id($condominium['id'])
            ->do('sync_from_identity')
            ->transition('validate');

        $result['logs'][] = "INFO- validated condominium ({$condominium['id']})";

        Apportionment::ids(array_values($map_apportionments))
            ->transition('validate');

        $result['logs'][] = "INFO- validated apportionments";

        AccountChart::search(['condo_id', '=', $condominium['id']])
            ->do('import_accounts', ['chart_template_id' => 1])
            ->transition('activation');

        $result['logs'][] = "INFO- activated chart of accounts";

        PropertyLot::search(['condo_id', '=', $condominium['id']])
            ->read(['code']);

        $result['logs'][] = "INFO- assigned property lots codes";

        Ownership::search(['condo_id', '=', $condominium['id']])
            ->read(['code'])
            ->transition('validate');

        $result['logs'][] = "INFO- validated ownerships";

        // create supplierships for managing agent
        Suppliership::create(["condo_id" => $condominium['id'], "supplier_id" => 1]);

        Suppliership::search(['condo_id', '=', $condominium['id']])
            ->read(['code'])
            ->transition('validate');

        $result['logs'][] = "INFO- validated supplierships";


        $condominiums = Condominium::id($condominium['id']);

        // create first fiscal year draft
        $condominiums->do('create_draft_fiscal_year');

        $result['logs'][] = "INFO- created draft fiscal year";

        FiscalYear::search([['condo_id', '=', $condominium['id']], ['status', '=', 'draft']])
            ->do('generate_periods')
            ->transition('preopen');

        $result['logs'][] = "INFO- generated fiscal year periods & preopen";

        // create following fiscal year draft
        $condominiums->do('create_draft_fiscal_year');

        $result['logs'][] = "INFO- created next fiscal year periods";

        FiscalYear::search([['condo_id', '=', $condominium['id']], ['status', '=', 'draft']])
            ->do('generate_periods');

        $result['logs'][] = "INFO- generated fiscal year periods";

        // open candidate fiscal year
        $condominiums->do('open_fiscal_year');

        $result['logs'][] = "INFO- opened fiscal year";

        // force computing names
        FiscalPeriod::search([['condo_id', '=', $condominium['id']], ['status', '=', 'pending']])
            ->read(['name']);

        $apportionment_id = null;
        foreach($map_apportionments as $apportionment_code => $apportionment_id) {
            if($apportionment_code !== 'stat') {
                break;
            }
        }

        $working_fund_description_value = '{fr:"Fonds de roulement",en:"Working capital",nl:"Werkkapitaal"}';
        $working_fund_description_translations = $parseMultilangFieldValue($working_fund_description_value);
        $working_fund_description_lang = $working_fund_description_translations
            ? array_key_first($working_fund_description_translations)
            : null;
        $working_fund_description = $working_fund_description_lang
            ? $working_fund_description_translations[$working_fund_description_lang]
            : $working_fund_description_value;

        $working_fund = CondoFund::create([
                'description'           => $working_fund_description,
                'condo_id'              => $condominium['id'],
                'apportionment_id'      => $apportionment_id,
                'fund_type'             => 'working_fund'
            ], $working_fund_description_lang)
            ->first();

        if($working_fund_description_translations) {
            foreach($working_fund_description_translations as $lang => $translated_description) {
                if($lang === $working_fund_description_lang) {
                    continue;
                }

                CondoFund::id($working_fund['id'])
                    ->update(['description' => $translated_description], $lang);
            }
        }

        CondoFund::id($working_fund['id'])
            ->transition('validate');

        $result['logs'][] = "INFO- created & validated working fund";

        $reserve_fund_description_value = '{fr:"Fonds de réserve",en:"Reserve fund",nl:"Reservefonds"}';
        $reserve_fund_description_translations = $parseMultilangFieldValue($reserve_fund_description_value);
        $reserve_fund_description_lang = $reserve_fund_description_translations
            ? array_key_first($reserve_fund_description_translations)
            : null;
        $reserve_fund_description = $reserve_fund_description_lang
            ? $reserve_fund_description_translations[$reserve_fund_description_lang]
            : $reserve_fund_description_value;

        $reserve_fund = CondoFund::create([
                'description'           => $reserve_fund_description,
                'condo_id'              => $condominium['id'],
                'apportionment_id'      => $apportionment_id,
                'fund_type'             => 'reserve_fund'
            ], $reserve_fund_description_lang)
            ->first();

        if($reserve_fund_description_translations) {
            foreach($reserve_fund_description_translations as $lang => $translated_description) {
                if($lang === $reserve_fund_description_lang) {
                    continue;
                }

                CondoFund::id($reserve_fund['id'])
                    ->update(['description' => $translated_description], $lang);
            }
        }

        CondoFund::id($reserve_fund['id'])
            ->transition('validate');

        $result['logs'][] = "INFO- created & validated reserve fund";

        // create ownership bank accounts from owners' primary IBANs
        $owners = Owner::search(['condo_id', '=', $condominium['id']])
            ->read(['ownership_id', 'identity_id', 'bank_account_iban']);

        foreach($owners as $owner) {
            if(!$owner['ownership_id'] || !$owner['identity_id'] || !$owner['bank_account_iban']) {
                continue;
            }

            $linkOwnershipBankAccount(
                $condominium['id'],
                $owner['ownership_id'],
                $owner['identity_id'],
                $owner['bank_account_iban']
            );
        }

        $ownerships = Ownership::search(['condo_id', '=', $condominium['id']])
            ->read(['id']);
        foreach($ownerships as $ownership) {
            $linkExternalRepresentativeBankAccounts($condominium['id'], $ownership['id']);
        }

        // validate bank accounts & assign accounting accounts
        CondominiumBankAccount::search([
                ['condo_id', '=', $condominium['id']],
                ['object_class', '=', 'finance\bank\CondominiumBankAccount']
            ])
            ->transition('validate');

        $result['logs'][] = "INFO- created & validated reserve fund";

        $result['logs'][] = "---";
        $result['logs'][] = "INFO- Condominium imported successfully";

        $is_success = true;
}
catch(Exception $e) {
    trigger_error(
        "APP::unexpected error while processing condominium_import: " . $e->getMessage(),
        EQ_REPORT_ERROR
    );
    $result['logs'][] = "ERR - unexpected error while processing data import.";
}
finally {
    $logs = json_decode($dataImport['logs'], true);
    if(!is_array($logs)) {
        $logs = [];
    }

    $values = [
        'logs' => json_encode(
            array_merge($logs, $result['logs']),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )
    ];

    if($condominium) {
        $values['condo_id'] = $condominium['id'];
    }

    DataImport::id($params['id'])
        ->update($values)
        ->transition('mark_imported');
}

$context->httpResponse()
    ->status(201)
    ->send();

