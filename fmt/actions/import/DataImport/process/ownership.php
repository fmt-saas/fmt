<?php

use equal\text\TextTransformer;
use finance\bank\BankAccount;
use identity\Identity;
use identity\IdentityType;
use realestate\ownership\Owner;
use realestate\ownership\Ownership;
use realestate\property\Condominium;
use fmt\import\DataImport;
use fmt\setting\Setting;
use finance\bank\OwnershipBankAccount;
[$params, $providers] = eQual::announce([
    'description'   => "Imports an ownership data import.",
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

if($dataImport['import_type'] !== 'ownership_import') {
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
        $ownerships_data = current($data) ?: [];
        $condo_id = null;
        $condominium = null;
        $representative_owner_id = null;
        $shares_total = null;
        $shares_full_property_total = 0.0;
        $shares_bare_property_total = 0.0;
        $has_share_values = false;
        $initial_errors = $result['errors'];

        if(count($ownerships_data) <= 0) {
            ++$result['errors'];
            $result['logs'][] = "ERR - empty ownership import sheet";
        }
        else {
            foreach($ownerships_data as $index => $ownership_row) {
                $row_index = $index + 2;
                $row_condo_code = trim((string) ($ownership_row['condo_code'] ?? ''));

                if($row_condo_code === '') {
                    ++$result['errors'];
                    $result['logs'][] = "ERR - missing `condo_code` in ownership import sheet at row $row_index";
                    continue;
                }

                $row_condominium = Condominium::search(['code', '=', $row_condo_code])
                    ->read(['id', 'code', 'fiscal_year_start', 'condo_creation_date', 'construction_compliance_date'])
                    ->first();

                if(!$row_condominium) {
                    ++$result['errors'];
                    $result['logs'][] = "ERR - unknown `condo_code` ($row_condo_code) in ownership import sheet at row $row_index";
                    continue;
                }

                if(!$condo_id) {
                    $condo_id = $row_condominium['id'];
                    $condominium = $row_condominium;
                }
                elseif((int) $condo_id !== (int) $row_condominium['id']) {
                    ++$result['errors'];
                    $result['logs'][] = "ERR - inconsistent `condo_code` ($row_condo_code) in ownership import sheet at row $row_index";
                }
            }
        }

        if(!$condo_id && count($ownerships_data) > 0) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unable to retrieve condominium for ownership import";
        }
        elseif($result['errors'] === $initial_errors) {
            foreach($ownerships_data as $ownership_row) {
                foreach(['shares_full_property', 'shares_bare_property'] as $field) {
                    if(array_key_exists($field, $ownership_row) && $ownership_row[$field] !== null && $ownership_row[$field] !== '') {
                        $has_share_values = true;
                        if(is_numeric($ownership_row[$field])) {
                            if($field === 'shares_full_property') {
                                $shares_full_property_total += (float) $ownership_row[$field];
                            }
                            else {
                                $shares_bare_property_total += (float) $ownership_row[$field];
                            }
                        }
                    }
                }

                if(array_key_exists('shares_total', $ownership_row) && $ownership_row['shares_total'] !== null && $ownership_row['shares_total'] !== '' && is_numeric($ownership_row['shares_total'])) {
                    $shares_total = (float) $ownership_row['shares_total'];
                }
            }

            if($shares_total === null) {
                $shares_total = $has_share_values ? ($shares_full_property_total + $shares_bare_property_total) : 1;
            }

            $date_from = $condominium['fiscal_year_start']
                ?? $condominium['condo_creation_date']
                ?? $condominium['construction_compliance_date']
                ?? strtotime(date('Y-m-d'));

            $ownership = Ownership::create([
                    'condo_id'          => $condo_id,
                    'ownership_type'    => count($ownerships_data) > 1 ? 'joint' : 'unique',
                    'shares_total'      => $shares_total
                ])
                ->first();

            $ownership_id = $ownership['id'];
            ++$result['created'];
            $result['logs'][] = "INFO- created ownership id $ownership_id";

            foreach($ownerships_data as $index => $ownership_row) {
                $row_index = $index + 2;
                ++$result['processed'];

                try {
                    $identity = null;

                    if(!empty($ownership_row['citizen_identification'])) {
                        $identity = Identity::search(['citizen_identification', '=', $ownership_row['citizen_identification']])->read(['id'])->first();

                        if(!$identity) {
                            $identity = Identity::search(['registration_number', '=', $ownership_row['citizen_identification']])->read(['id'])->first();
                        }
                    }

                    if(!$identity && !empty($ownership_row['registration_number'])) {
                        $identity = Identity::search(['registration_number', '=', $ownership_row['registration_number']])->read(['id'])->first();
                    }

                    if(!$identity && !empty($ownership_row['vat_number'])) {
                        $identity = Identity::search(['vat_number', '=', $ownership_row['vat_number']])->read(['id'])->first();
                    }

                    $type_code = strtoupper(trim((string) ($ownership_row['type'] ?? '')));
                    $type = null;
                    if($type_code !== '') {
                        $type = IdentityType::search(['code', '=', $type_code])
                            ->read(['id', 'code'])
                            ->first();
                    }

                    if(!$identity) {
                        $zip = trim((string) ($ownership_row['zip'] ?? ''));
                        $country = strtoupper(trim((string) ($ownership_row['country'] ?? '')));

                        if($type_code === 'IN') {
                            $legal_name = TextTransformer::toAscii(trim((string) ($ownership_row['firstname'] ?? '') . ' ' . (string) ($ownership_row['lastname'] ?? '')));
                        }
                        else {
                            $legal_name = TextTransformer::toAscii(trim((string) ($ownership_row['lastname'] ?? '')));
                        }

                        $legal_name = str_replace(["'", ' '], '-', $legal_name);

                        if(strlen($type_code) > 0 && strlen($legal_name) > 0 && strlen($zip) > 0 && strlen($country) > 0) {
                            $slug_parts = [
                                $type_code,
                                $legal_name,
                                $zip,
                                $country
                            ];

                            $slug = strtolower(implode('-', array_filter($slug_parts)));
                            if(strlen($slug) > 255) {
                                $slug = substr($slug, 0, 255);
                            }
                            $slug_hash = md5($slug);

                            $result['logs'][] = "INFO- searching identity from ownership import sheet at row $row_index with hash `{$slug_hash}` (slug `$slug`)";

                            $identity = Identity::search(['slug_hash', '=', $slug_hash])->read(['id'])->first();

                            if($identity) {
                                $result['logs'][] = "INFO- retrieved identity id {$identity['id']} from ownership import sheet at row $row_index based on hash `{$slug_hash}`";
                            }
                        }
                    }

                    $identity_values = [];
                    $identity_fields_map = [
                        'firstname'              => 'firstname',
                        'lastname'               => 'lastname',
                        'street'                 => 'address_street',
                        'zip'                    => 'address_zip',
                        'city'                   => 'address_city',
                        'country'                => 'address_country',
                        'phone_1'                => 'phone',
                        'phone_2'                => 'phone_alt',
                        'mobile_1'               => 'mobile',
                        'email_1'                => 'email',
                        'email_2'                => 'email_alt',
                        'iban_1'                 => 'bank_account_iban',
                        'date_of_birth'          => 'date_of_birth',
                        'citizen_identification' => 'citizen_identification',
                        'vat_number'             => 'vat_number',
                        'registration_number'    => 'registration_number'
                    ];

                    foreach($identity_fields_map as $source_field => $target_field) {
                        if(array_key_exists($source_field, $ownership_row) && $ownership_row[$source_field] !== null) {
                            $identity_values[$target_field] = $ownership_row[$source_field];
                        }
                    }

                    if($type) {
                        $identity_values['type_id'] = $type['id'];
                        if($type_code !== 'IN' && !empty($ownership_row['lastname'])) {
                            $identity_values['legal_name'] = $ownership_row['lastname'];
                            unset($identity_values['firstname'], $identity_values['lastname']);
                        }
                    }

                    if(isset($identity_values['date_of_birth'])) {
                        $identity_values['date_of_birth'] = strtotime($identity_values['date_of_birth']) ?: null;
                    }

                    if(array_key_exists('country', $ownership_row) && $ownership_row['country'] !== null) {
                        $identity_values['address_country'] = strtoupper($ownership_row['country']);
                        $identity_values['nationality'] = strtoupper($ownership_row['country']);
                    }

                    if(array_key_exists('lang', $ownership_row) && $ownership_row['lang'] !== null) {
                        $lang = strtolower($ownership_row['lang']);
                        $identity_values['lang_id'] = ['en' => 1, 'fr' => 2, 'nl' => 3][$lang] ?? null;
                    }

                    if(array_key_exists('title', $ownership_row) && $ownership_row['title'] !== null && $ownership_row['title'] !== '') {
                        $identity_values['title'] = [
                                'Madame'   => 'Mrs',
                                'Mme'      => 'Mrs',
                                'Monsieur' => 'Mr',
                                'M'        => 'Mr',
                                'Mr'       => 'Mr',
                                'Mrs'      => 'Mrs',
                                'Ms'       => 'Ms',
                                'Dr'       => 'Dr',
                                'Pr'       => 'Pr'
                            ][$ownership_row['title']] ?? $ownership_row['title'];
                        $gender = [
                                'Madame'   => 'F',
                                'Mme'      => 'F',
                                'Monsieur' => 'M',
                                'M'        => 'M',
                                'Mr'       => 'M',
                                'Mrs'      => 'F',
                                'Ms'       => 'F'
                            ][$ownership_row['title']] ?? null;
                        if($gender !== null) {
                            $identity_values['gender'] = $gender;
                        }
                    }

                    if(array_key_exists('vat_number', $identity_values)) {
                        $identity_values['has_vat'] = !empty($identity_values['vat_number']);
                    }

                    if(!$identity) {
                        if(!$type) {
                            ++$result['errors'];
                            $result['logs'][] = "ERR - unable to retrieve or create identity without valid `type` in ownership import sheet at row $row_index";
                            continue;
                        }

                        $identity_values['source'] = 'manual';
                        $identity_values['source_type'] = 'manual';

                        $identity = Identity::create($identity_values)
                            ->do('refresh_legal_name')
                            ->do('refresh_bank_accounts')
                            ->do('refresh_addresses')
                            ->do('refresh_registration_number')
                            ->read(['id'])
                            ->first();

                        $result['logs'][] = "INFO- created identity id {$identity['id']} from ownership import sheet at row $row_index";
                    }
                    elseif(count($identity_values)) {
                        Identity::id($identity['id'])->update($identity_values);
                        Identity::id($identity['id'])
                            ->do('refresh_legal_name')
                            ->do('refresh_bank_accounts')
                            ->do('refresh_addresses')
                            ->do('refresh_registration_number');
                    }

                    foreach(['iban_2', 'iban_3'] as $iban_field) {
                        if(empty($ownership_row[$iban_field])) {
                            continue;
                        }

                        $iban = preg_replace('/[^A-Z0-9]/i', '', $ownership_row[$iban_field]);
                        if(!$iban) {
                            continue;
                        }

                        $bankAccount = BankAccount::search([
                                ['owner_identity_id', '=', $identity['id']],
                                ['bank_account_iban', '=', $iban]
                            ])
                            ->first();

                        if(!$bankAccount) {
                            BankAccount::create([
                                'owner_identity_id' => $identity['id'],
                                'bank_account_iban' => $iban
                            ]);
                        }
                    }

                    $owner_values = [
                        'condo_id'             => $condo_id,
                        'ownership_id'         => $ownership_id,
                        'identity_id'          => $identity['id'],
                        'shares_full_property' => 0
                    ];

                    foreach(['shares_full_property', 'shares_bare_property', 'shares_usufruct'] as $field) {
                        if(array_key_exists($field, $ownership_row) && $ownership_row[$field] !== null && $ownership_row[$field] !== '') {
                            $owner_values[$field] = $ownership_row[$field];
                        }
                    }

                    $ownerObject = Owner::create($owner_values)
                        ->first();

                    Owner::id($ownerObject['id'])->do('sync_from_identity');
                    ++$result['created'];

                    if(array_key_exists('is_representative_owner', $ownership_row) && $ownership_row['is_representative_owner'] !== null && $ownership_row['is_representative_owner'] !== '') {
                        $value = strtolower(trim((string) $ownership_row['is_representative_owner']));
                        $is_representative_owner = is_bool($ownership_row['is_representative_owner'])
                            ? $ownership_row['is_representative_owner']
                            : (is_numeric($ownership_row['is_representative_owner'])
                                ? ((float) $ownership_row['is_representative_owner']) !== 0.0
                                : in_array($value, ['1', 'true', 'yes', 'y', 'oui', 'o', 'x'], true));

                        if($is_representative_owner) {
                            $representative_owner_id = $ownerObject['id'];
                        }
                    }

                    $result['logs'][] = "INFO- created owner id {$ownerObject['id']} for identity id {$identity['id']} from ownership import sheet at row $row_index";
                }
                catch(Exception $e) {
                    ++$result['errors'];
                    trigger_error("APP::error while importing ownership data from import file at index $index: " . $e->getMessage(), EQ_REPORT_WARNING);
                    $result['logs'][] = "ERR - error while importing ownership data from import file at row `$row_index`.";
                }
            }

            if($representative_owner_id) {
                Ownership::id($ownership_id)->update([
                    'has_representative'      => true,
                    'representative_owner_id' => $representative_owner_id
                ]);
            }

            // create ownership bank accounts from owners' primary IBANs
            $owners = Owner::search(['ownership_id', '=', $ownership_id])
                ->read(['identity_id', 'bank_account_iban']);

            foreach($owners as $owner) {
                if(!$owner['identity_id'] || !$owner['bank_account_iban']) {
                    continue;
                }

                $linkOwnershipBankAccount(
                    $condo_id,
                    $ownership_id,
                    $owner['identity_id'],
                    $owner['bank_account_iban']
                );
            }

            $linkExternalRepresentativeBankAccounts($condo_id, $ownership_id);
        }

        $result['logs'][] = "---";
        if($result['errors'] > 0) {
            $result['logs'][] = "ERR - Ownership import finished with errors";
        }
        else {
            $result['logs'][] = "INFO- Ownership imported successfully";
            $is_success = true;
        }
}
catch(Exception $e) {
    trigger_error(
        "APP::unexpected error while processing ownership_import: " . $e->getMessage(),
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

    if(isset($ownership['id'])) {
        $values['ownership_id'] = $ownership['id'];
    }

    DataImport::id($params['id'])
        ->update($values)
        ->transition('mark_imported');
}

$context->httpResponse()
    ->status(201)
    ->send();

