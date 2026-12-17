<?php

use finance\bank\Bank;
use identity\Identity;
use fmt\import\DataImport;
use fmt\setting\Setting;
[$params, $providers] = eQual::announce([
    'description'   => "Imports a bank data import.",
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

$mapBankRowToJson = function (array $row): array {
    return [
        "source"              => "manual",
        "source_type"         => "manual",
        "type_id"             => 3,
        "type"                => "CO",
        "bank_account_iban"   => isset($row['bank_account_iban']) ? preg_replace('/[^A-Z0-9]/i', '', $row['bank_account_iban']) : null,
        "vat_number"          => isset($row['vat_number']) ? preg_replace('/[^A-Z0-9]/i', '', $row['vat_number']) : null,
        "registration_number" => isset($row['registration_number']) ? preg_replace('/[^0-9]/i', '', $row['registration_number']) : null,
        "legal_name"          => $row['legal_name'] ?? '',
        "short_name"          => $row['short_name'] ?? '',
        "has_vat"             => !empty($row['vat_number']),
        "nationality"         => strtoupper($row['country'] ?? 'BE'),
        "lang_id"             => 2,
        "address_street"      => $row['street'] ?? null,
        "address_city"        => $row['city'] ?? null,
        "address_zip"         => $row['zip'] ?? null,
        "address_country"     => $row['country'] ?? 'BE',
        "email"               => $row['email_1'] ?? null,
        "email_alt"           => $row['email_2'] ?? null,
        "phone"               => isset($row['phone_1']) ? str_replace(' ', '', $row['phone_1']) : null,
        "phone_alt"           => isset($row['phone_2']) ? str_replace(' ', '', $row['phone_2']) : null,
        "website"             => $row['website'] ?? null,
        "bic"                 => $row['bic'] ?? null,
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

if($dataImport['import_type'] !== 'banks_import') {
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
        $banks_data = current($data);
        $events = $orm->disableEvents();
        foreach($banks_data as $index => $bank) {
            try {
                $values = $mapBankRowToJson($bank);

                $identity = null;
                $bank = null;

                // #memo - we use only registration_number (in case of identity, the citizen_identification is copied into registration_number
                if($values['registration_number']) {
                    $identity = Identity::search(['registration_number', '=', $values['registration_number']])->first();
                    $bank = Bank::search(['registration_number', '=', $values['registration_number']])->first();
                }

                if(!$identity) {
                    $identity = Identity::create($values)
                        ->do('refresh_bank_accounts')
                        ->do('refresh_addresses')
                        ->first();

                    $result['logs'][] = "INFO- created identity id {$identity['id']} for bank with registration number `{$values['registration_number']}`";
                }
                else {
                    $result['logs'][] = "INFO- retrieved identity id {$identity['id']} for bank with registration number `{$values['registration_number']}`";
                }

                if(!$bank) {
                    $bank = Bank::create([
                            'identity_id'       => $identity['id'],
                            'address_street'    => $values['address_street'],
                            'address_city'      => $values['address_city'],
                            'address_zip'       => $values['address_zip'],
                            'address_country'   => $values['address_country'],
                            'bic'               => $values['bic'],
                            'bank_account_bic'  => $values['bic']
                        ])
                        ->do('sync_from_identity')
                        ->first();

                    $result['logs'][] = "INFO- created new bank with id {$bank['id']} with registration number `{$values['registration_number']}`";
                }
                else {
                    $result['logs'][] = "INFO- retrieved bank id {$bank['id']} for bank with registration number `{$values['registration_number']}`";
                }
            }
            catch(Exception $e) {
                // something went wrong for line $i
                trigger_error("APP::error while importing bank from import file at index $index: " . $e->getMessage(), EQ_REPORT_WARNING);
                $result['logs'][] = "ERR - error while importing bank from import file at index `$index`.";
            }
        }
        $orm->enableEvents($events);

        $result['logs'][] = "---";
        $result['logs'][] = "INFO- Banks imported successfully";

        $is_success = true;
}
catch(Exception $e) {
    trigger_error(
        "APP::unexpected error while processing banks_import: " . $e->getMessage(),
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

