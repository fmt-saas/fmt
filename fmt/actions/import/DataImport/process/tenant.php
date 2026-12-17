<?php

use equal\text\TextTransformer;
use finance\bank\BankAccount;
use fmt\import\DataImport;
use fmt\setting\Setting;
use identity\Identity;
use identity\IdentityType;
use realestate\property\Condominium;
use realestate\property\Tenant;

[$params, $providers] = eQual::announce([
    'description'   => "Imports a tenancy data import.",
    'params'        => [
        'id' => [
            'type'           => 'many2one',
            'description'    => "Identifier of the targeted DataImport object.",
            'foreign_object' => 'fmt\import\DataImport',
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
    'providers'     => ['context', 'auth']
]);

['context' => $context, 'auth' => $auth] = $providers;

$result = [
    'created'   => 0,
    'updated'   => 0,
    'ignored'   => 0,
    'errors'    => 0,
    'processed' => 0,
    'logs'      => []
];

$dataImport = DataImport::id($params['id'])
    ->read(['name', 'status', 'import_type', 'logs', 'tenancy_id'])
    ->first();

if(!$dataImport) {
    throw new Exception('unknown_data_import', EQ_ERROR_UNKNOWN_OBJECT);
}

if($dataImport['import_type'] !== 'tenant_import') {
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
    $tenancies_data = current($data) ?: [];

    if(count($tenancies_data) <= 0) {
        ++$result['errors'];
        $result['logs'][] = "ERR - empty tenant import sheet";
    }

    foreach($tenancies_data as $index => $tenant_row) {
        $row_index = $index + 2;
        ++$result['processed'];

        try {
            $condo_code = trim((string) ($tenant_row['condo_code'] ?? ''));
            $condominium = Condominium::search(['code', '=', $condo_code])
                ->read(['id'])
                ->first();
            if(!$condominium) {
                ++$result['errors'];
                $result['logs'][] = "ERR - unable to retrieve condominium for tenancy import sheet at row $row_index.";
                continue;
            }

            $type_code = strtoupper(trim((string) ($tenant_row['type'] ?? '')));
            $type = IdentityType::search(['code', '=', $type_code])
                ->read(['id'])
                ->first();
            if(!$type) {
                ++$result['errors'];
                $result['logs'][] = "ERR - unable to retrieve identity type for tenancy import sheet at row $row_index.";
                continue;
            }

            $identity = null;
            if(!empty($tenant_row['citizen_identification'])) {
                $identity = Identity::search(['citizen_identification', '=', $tenant_row['citizen_identification']])
                    ->read(['id'])
                    ->first();
                if(!$identity) {
                    $identity = Identity::search(['registration_number', '=', $tenant_row['citizen_identification']])
                        ->read(['id'])
                        ->first();
                }
            }
            if(!$identity && !empty($tenant_row['registration_number'])) {
                $identity = Identity::search(['registration_number', '=', $tenant_row['registration_number']])
                    ->read(['id'])
                    ->first();
            }
            if(!$identity && !empty($tenant_row['vat_number'])) {
                $identity = Identity::search(['vat_number', '=', $tenant_row['vat_number']])
                    ->read(['id'])
                    ->first();
            }

            if(!$identity) {
                $zip = trim((string) ($tenant_row['zip'] ?? ''));
                $country = strtoupper(trim((string) ($tenant_row['country'] ?? '')));
                if($type_code === 'IN') {
                    $legal_name = TextTransformer::toAscii(trim((string) ($tenant_row['firstname'] ?? '') . ' ' . (string) ($tenant_row['lastname'] ?? '')));
                }
                else {
                    $legal_name = TextTransformer::toAscii(trim((string) ($tenant_row['lastname'] ?? '')));
                }
                $legal_name = str_replace(["'", ' '], '-', $legal_name);

                if($type_code !== '' && $legal_name !== '' && $zip !== '' && $country !== '') {
                    $slug = strtolower(implode('-', [$type_code, $legal_name, $zip, $country]));
                    if(strlen($slug) > 255) {
                        $slug = substr($slug, 0, 255);
                    }
                    $slug_hash = md5($slug);
                    $identity = Identity::search(['slug_hash', '=', $slug_hash])
                        ->read(['id'])
                        ->first();
                    if($identity) {
                        $result['logs'][] = "INFO- retrieved identity id {$identity['id']} from tenancy import sheet at row $row_index based on hash `{$slug_hash}`";
                    }
                }
            }

            $tenant = null;
            if($identity) {
                $tenant = Tenant::search(['identity_id', '=', $identity['id']])
                    ->read(['id', 'condo_id'])
                    ->first();

                if($tenant && (int) $tenant['condo_id'] !== (int) $condominium['id']) {
                    ++$result['errors'];
                    $result['logs'][] = "ERR - identity id {$identity['id']} is already linked to a tenant in another condominium at row $row_index.";
                    continue;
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
                if(array_key_exists($source_field, $tenant_row) && $tenant_row[$source_field] !== null) {
                    $identity_values[$target_field] = $tenant_row[$source_field];
                }
            }

            $identity_values['type_id'] = $type['id'];
            if($type_code !== 'IN' && !empty($tenant_row['lastname'])) {
                $identity_values['legal_name'] = $tenant_row['lastname'];
                unset($identity_values['firstname'], $identity_values['lastname']);
            }

            if(isset($identity_values['date_of_birth'])) {
                $identity_values['date_of_birth'] = strtotime($identity_values['date_of_birth']) ?: null;
            }

            if(array_key_exists('country', $tenant_row) && $tenant_row['country'] !== null) {
                $identity_values['address_country'] = strtoupper($tenant_row['country']);
                $identity_values['nationality'] = strtoupper($tenant_row['country']);
            }

            if(array_key_exists('lang', $tenant_row) && $tenant_row['lang'] !== null) {
                $lang = strtolower($tenant_row['lang']);
                $identity_values['lang_id'] = ['en' => 1, 'fr' => 2, 'nl' => 3][$lang] ?? null;
            }

            if(!empty($tenant_row['title'])) {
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
                    ][$tenant_row['title']] ?? $tenant_row['title'];
                $gender = [
                        'Madame'   => 'F',
                        'Mme'      => 'F',
                        'Monsieur' => 'M',
                        'M'        => 'M',
                        'Mr'       => 'M',
                        'Mrs'      => 'F',
                        'Ms'       => 'F'
                    ][$tenant_row['title']] ?? null;
                if($gender !== null) {
                    $identity_values['gender'] = $gender;
                }
            }

            if(array_key_exists('vat_number', $identity_values)) {
                $identity_values['has_vat'] = !empty($identity_values['vat_number']);
            }

            if(!$identity) {
                $identity_values['source'] = 'manual';
                $identity_values['source_type'] = 'manual';

                $identity = Identity::create($identity_values)
                    ->do('refresh_legal_name')
                    ->do('refresh_bank_accounts')
                    ->do('refresh_addresses')
                    ->do('refresh_registration_number')
                    ->read(['id'])
                    ->first();

                $result['logs'][] = "INFO- created identity id {$identity['id']} from tenancy import sheet at row $row_index";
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
                if(empty($tenant_row[$iban_field])) {
                    continue;
                }

                $iban = preg_replace('/[^A-Z0-9]/i', '', $tenant_row[$iban_field]);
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

            if(!$tenant) {
                $tenant = Tenant::create([
                        'condo_id'    => $condominium['id'],
                        'identity_id' => $identity['id'],
                        'tenancy_id'  => $dataImport['tenancy_id']
                    ])
                    ->read(['id'])
                    ->first();
                ++$result['created'];
                $result['logs'][] = "INFO- created tenant id {$tenant['id']} for identity id {$identity['id']} from tenancy import sheet at row $row_index";
            }
            else {
                ++$result['updated'];
                $result['logs'][] = "INFO- updated tenant id {$tenant['id']} for identity id {$identity['id']} from tenancy import sheet at row $row_index";
            }

            Identity::id($identity['id'])->update(['tenant_id' => $tenant['id']]);
            Tenant::id($tenant['id'])->do('sync_from_identity');
        }
        catch(Exception $e) {
            ++$result['errors'];
            trigger_error(
                "APP::error while importing tenancy data from import file at index $index: " . $e->getMessage(),
                EQ_REPORT_WARNING
            );
            $result['logs'][] = "ERR - error while importing tenancy data from import file at row `$row_index`.";
        }
    }

    $result['logs'][] = "---";
    if($result['errors'] > 0) {
        $result['logs'][] = "ERR - Tenancy import finished with errors";
    }
    else {
        $result['logs'][] = "INFO- Tenancy imported successfully";
    }
}
catch(Exception $e) {
    trigger_error(
        "APP::unexpected error while processing tenancy_import: " . $e->getMessage(),
        EQ_REPORT_ERROR
    );
    $result['logs'][] = "ERR - unexpected error while processing data import.";
}
finally {
    $logs = json_decode($dataImport['logs'], true);
    if(!is_array($logs)) {
        $logs = [];
    }

    DataImport::id($params['id'])
        ->update([
            'logs' => json_encode(
                array_merge($logs, $result['logs']),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            )
        ])
        ->transition('mark_imported');
}

$context->httpResponse()
    ->status(201)
    ->send();

