<?php

use finance\bank\BankAccount;
use identity\Identity;
use purchase\supplier\Supplier;
use fmt\import\DataImport;
use fmt\setting\Setting;
[$params, $providers] = eQual::announce([
    'description'   => "Imports a supplier data import.",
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

$mapSupplierRowToJson = function (array $row): array {
    return [
        'source'              => "manual",
        'source_type'         => "manual",
        'type_id'             => 3,
        'type'                => "CO",
        'bank_account_iban'   => isset($row['iban_1']) ? preg_replace('/[^A-Z0-9]/i', '', $row['iban_1']) : null,
        'vat_number'          => isset($row['vat_number']) ? preg_replace('/[^A-Z0-9]/i', '', $row['vat_number']) : null,
        'registration_number' => isset($row['registration_number']) ? preg_replace('/[^0-9]/i', '', $row['registration_number']) : null,
        'legal_name'          => $row['legal_name'] ?? '',
        'short_name'          => $row['short_name'] ?? '',
        'has_vat'             => !empty($row['vat_number']),
        'nationality'         => strtoupper($row['country'] ?? 'BE'),
        'lang_id'             => 2,
        'address_street'      => $row['street'] ?? null,
        'address_city'        => $row['city'] ?? null,
        'address_zip'         => $row['zip'] ?? null,
        'address_country'     => $row['country'] ?? 'BE',
        'email'               => $row['email_1'] ?? null,
        'email_alt'           => $row['email_2'] ?? null,
        'phone'               => isset($row['phone_1']) ? str_replace(' ', '', $row['phone_1']) : null,
        'phone_alt'           => isset($row['phone_2']) ? str_replace(' ', '', $row['phone_2']) : null,
        'mobile'              => isset($row['mobile_1']) ? str_replace(' ', '', $row['mobile_1']) : null
    ];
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

if($dataImport['import_type'] !== 'suppliers_import') {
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
        $suppliers_data = current($data);
        $events = $orm->disableEvents();
        foreach($suppliers_data as $index => $supplier_row) {
            try {
                $values = $mapSupplierRowToJson($supplier_row);

                $identity = null;
                $supplier = null;

                // #memo - we use only registration_number (in case of identity, the citizen_identification is copied into registration_number
                if($values['registration_number']) {
                    $identity = Identity::search(['registration_number', '=', $values['registration_number']])->first();
                    $supplier = Supplier::search(['registration_number', '=', $values['registration_number']])->first();
                }

                if(!$identity) {
                    $identity = Identity::create($values)
                        ->do('refresh_addresses')
                        ->first();

                    $result['logs'][] = "INFO- created identity id {$identity['id']} for supplier with registration number `{$values['registration_number']}`";
                }
                else {
                    $result['logs'][] = "INFO- retrieved identity id {$identity['id']} for supplier with registration number `{$values['registration_number']}`";
                }

                if(!$supplier) {
                    $supplier = Supplier::create([
                            'identity_id'       => $identity['id'],
                            'address_street'    => $values['address_street'],
                            'address_city'      => $values['address_city'],
                            'address_zip'       => $values['address_zip'],
                            'address_country'   => $values['address_country']
                        ])
                        ->do('sync_from_identity')
                        ->first();

                    Identity::id($identity['id'])->update(['supplier_id' => $supplier['id']]);

                    $result['logs'][] = "INFO- created new supplier with id {$supplier['id']} with registration number `{$values['registration_number']}`";
                }
                else {
                    Identity::id($identity['id'])->update(['supplier_id' => $supplier['id']]);
                }

                Identity::id($identity['id'])->do('refresh_bank_accounts');

                try {
                    foreach(['iban_2', 'iban_3'] as $iban_field) {
                        if(!($supplier_row[$iban_field] ?? false)) {
                            continue;
                        }

                        $iban = preg_replace('/[^A-Z0-9]/i', '', $supplier_row[$iban_field]);
                        if(!$iban) {
                            continue;
                        }

                        $bankAccount = BankAccount::search([
                                ['owner_identity_id', '=', $identity['id']],
                                ['bank_account_iban', '=', $iban]
                            ])
                            ->first();

                        if($bankAccount) {
                            BankAccount::id($bankAccount['id'])->update(['supplier_id' => $supplier['id']]);
                        }
                        else {
                            BankAccount::create([
                                'owner_identity_id' => $identity['id'],
                                'bank_account_iban' => $iban,
                                'supplier_id'       => $supplier['id']
                            ]);
                        }
                    }
                }
                catch(Exception $e) {
                    // do nothing
                }
            }
            catch(Exception $e) {
                // something went wrong for line $i
                trigger_error("APP::error while importing supplier from import file at index $index.", EQ_REPORT_WARNING);
            }
        }
        $orm->enableEvents($events);

        $result['logs'][] = "---";
        $result['logs'][] = "INFO- Suppliers imported successfully";

        $is_success = true;
}
catch(Exception $e) {
    trigger_error(
        "APP::unexpected error while processing suppliers_import: " . $e->getMessage(),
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

    DataImport::id($params['id'])
        ->update($values)
        ->transition('mark_imported');
}

$context->httpResponse()
    ->status(201)
    ->send();

