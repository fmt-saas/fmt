<?php

use equal\orm\usages\UsageUri;
use fmt\import\DataImport;
use hr\employee\Employee;
use identity\Identity;
use identity\IdentityType;
use purchase\supplier\Supplier;
use realestate\ownership\Owner;
use realestate\ownership\Ownership;
use realestate\property\Condominium;
use realestate\property\PropertyLotNature;

[$params, $providers] = eQual::announce([
    'description'   => "Checks a condominium data import.",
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
    'providers'     => ['context', 'orm']
]);

['context' => $context, 'orm' => $orm] = $providers;

$result = [
    'created'   => 0,
    'updated'   => 0,
    'ignored'   => 0,
    'errors'    => 0,
    'processed' => 0,
    'logs'      => []
];

$dataImport = DataImport::id($params['id'])
    ->read(['name', 'import_type', 'condo_id'])
    ->first();

if(!$dataImport) {
    throw new Exception('unknown_data_import', EQ_ERROR_UNKNOWN_OBJECT);
}

if($dataImport['import_type'] !== 'condominium_import') {
    throw new Exception('invalid_data_import_type', EQ_ERROR_INVALID_PARAM);
}

try {
    $data = eQual::run('get', 'fmt_import_DataImport_parse', ['id' => $params['id']]);
}
catch(Exception $e) {
    $error = explode(':', $e->getMessage(), 4);
    if($error[0] !== 'invalid_import_headers') {
        throw $e;
    }

    $sheet_name = $error[1] ?? 'unknown';
    $column = $error[2] ?? 'unknown';
    $expected_header = $error[3] ?? '';
    $result['errors'] = 1;
    if($expected_header !== '') {
        $result['logs'][] = "ERR - invalid column headers in `$sheet_name` sheet at column `$column`: expected `$expected_header`.";
    }
    else {
        $result['logs'][] = "ERR - unexpected column in `$sheet_name` sheet at column `$column`.";
    }

    DataImport::id($params['id'])
        ->update([
            'logs'   => json_encode($result['logs'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'status' => 'failing'
        ]);

    $context->httpResponse()
        ->body(['result' => $result])
        ->send();
    return;
}

$iban_constraints = (new UsageUri('uri/urn.iban'))->getConstraints();
$is_valid_iban = static function(string $iban) use($iban_constraints): bool {
    foreach($iban_constraints as $constraint) {
        $validation_function = $constraint['function'] ?? null;
        if(is_callable($validation_function) && !$validation_function($iban)) {
            return false;
        }
    }

    return true;
};

$field_metadata_cache = [];
$validate_target_map = static function(
    array $data,
    array $target_validation_map,
    array &$result
) use($orm, &$field_metadata_cache): void {
    foreach($target_validation_map as $sheet_name => $targets) {
        if(!isset($data[$sheet_name]) || !is_array($data[$sheet_name])) {
            continue;
        }

        $compiled_targets = [];
        foreach($targets as $target) {
            $entity = $target['entity'];
            foreach($target['fields'] as $source_field => $target_field) {
                if(!isset($field_metadata_cache[$entity][$target_field])) {
                    $model = $orm->getModel($entity);
                    $field = $model ? $model->getField($target_field) : null;
                    if(!$field) {
                        trigger_error(
                            "APP::invalid data import target field `{$entity}::{$target_field}`.",
                            EQ_REPORT_ERROR
                        );
                        throw new Exception('invalid_import_target_mapping', EQ_ERROR_INVALID_PARAM);
                    }

                    $descriptor = $field->getDescriptor();
                    $usage = $field->getUsage();
                    $field_metadata_cache[$entity][$target_field] = [
                        'result_type' => $descriptor['result_type'],
                        'length'      => $usage->getLength()
                    ];
                }

                $compiled_targets[] = [
                    'source_field' => $source_field,
                    'target_field' => $target_field,
                    'metadata'     => $field_metadata_cache[$entity][$target_field]
                ];
            }
        }

        foreach($data[$sheet_name] as $index => $row) {
            foreach($compiled_targets as $target) {
                $source_field = $target['source_field'];
                $value = $row[$source_field] ?? null;
                if($value === null) {
                    continue;
                }

                $metadata = $target['metadata'];
                switch($metadata['result_type']) {
                    case 'string':
                    case 'text':
                    case 'binary':
                    case 'file':
                        $valid_type = is_string($value);
                        break;
                    case 'integer':
                    case 'many2one':
                    case 'date':
                    case 'datetime':
                    case 'time':
                        $valid_type = is_int($value);
                        break;
                    case 'float':
                        $valid_type = is_float($value) || is_int($value);
                        break;
                    case 'boolean':
                        $valid_type = is_bool($value);
                        break;
                    case 'array':
                    case 'one2many':
                    case 'many2many':
                        $valid_type = is_array($value);
                        break;
                    default:
                        $valid_type = null;
                }

                $row_index = $index + 2;
                $target_type = $metadata['result_type'];
                $target_field = $target['target_field'];
                if($valid_type === null) {
                    ++$result['errors'];
                    $result['logs'][] = "ERR - unsupported target type `{$target_type}` for `{$source_field}` targeting `{$target_field}` in {$sheet_name} sheet at row {$row_index}";
                }
                elseif(!$valid_type) {
                    ++$result['errors'];
                    $result['logs'][] = "ERR - invalid type for `{$source_field}` targeting `{$target_field}` (expected `{$target_type}`) in {$sheet_name} sheet at row {$row_index}";
                }
                elseif(
                    in_array($target_type, ['string', 'text'], true)
                    && $metadata['length'] > 0
                    && strlen($value) > $metadata['length']
                ) {
                    ++$result['errors'];
                    $max_length = $metadata['length'];
                    $result['logs'][] = "ERR - invalid length (>{$max_length}) for `{$source_field}` targeting `{$target_field}` in {$sheet_name} sheet at row {$row_index}";
                }
            }
        }
    }
};

    $identity_fields = [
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
        'citizen_identification' => 'citizen_identification',
        'vat_number'             => 'vat_number',
        'registration_number'    => 'registration_number'
    ];

    $target_validation_map = [
        'Condominium' => [
            [
                'entity' => Identity::class,
                'fields' => [
                    'name'                => 'legal_name',
                    'registration_number' => 'registration_number',
                    'has_vat'             => 'has_vat',
                    'vat_number'          => 'vat_number',
                    'street'              => 'address_street',
                    'zip'                 => 'address_zip',
                    'city'                => 'address_city',
                    'country'             => 'address_country'
                ]
            ]
        ],
        'Owners' => [
            [
                'entity' => Identity::class,
                'fields' => $identity_fields
            ]
        ],
        'External_representatives' => [
            [
                'entity' => Identity::class,
                'fields' => $identity_fields
            ]
        ],
        'Ownerships_com_prefs' => [
            [
                'entity' => Ownership::class,
                'fields' => [
                    'ownership_title' => 'address_recipient'
                ]
            ]
        ],
        'Ownerships' => [
            [
                'entity' => Owner::class,
                'fields' => [
                    'shares_full_property' => 'shares_full_property',
                    'shares_bare_property' => 'shares_bare_property',
                    'shares_usufruct'      => 'shares_usufruct'
                ]
            ],
            [
                'entity' => Ownership::class,
                'fields' => [
                    'shares_total' => 'shares_total'
                ]
            ]
        ]
    ];

    $validate_target_map($data, $target_validation_map, $result);

    /*
    if(preg_match_all('/\d+/', $dataImport['name'], $matches)) {
        $condo_code = $matches[0];
        $condominium = Condominium::id((int) $condo_code)->first();
        if(!$condominium) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown condominium_code {$condo_code} retrieved from file name: '" . $dataImport['name'] . "'";
        }
    }
    */

    // 1) map existing codes amongst sheets

    $map_owners_codes = [];
    $map_owners_has_email = [];
    $map_owners_has_complete_address = [];
    foreach($data['Owners'] as $owner) {
        if(isset($owner['code'])) {
            $map_owners_codes[$owner['code']] = true;
            $map_owners_has_email[$owner['code']] =
                (isset($owner['email_1']) && trim((string) $owner['email_1']) !== '')
                || (isset($owner['email_2']) && trim((string) $owner['email_2']) !== '');
            $map_owners_has_complete_address[$owner['code']] =
                trim((string) ($owner['street'] ?? '')) !== ''
                && trim((string) ($owner['city'] ?? '')) !== ''
                && trim((string) ($owner['country'] ?? '')) !== '';
        }
    }

    $map_external_representatives_has_email = [];
    $map_external_representatives_has_complete_address = [];
    foreach($data['External_representatives'] ?? [] as $external_representative) {
        if(isset($external_representative['code'])) {
            $map_external_representatives_has_email[$external_representative['code']] =
                (isset($external_representative['email_1']) && trim((string) $external_representative['email_1']) !== '')
                || (isset($external_representative['email_2']) && trim((string) $external_representative['email_2']) !== '');
            $map_external_representatives_has_complete_address[$external_representative['code']] =
                trim((string) ($external_representative['street'] ?? '')) !== ''
                && trim((string) ($external_representative['city'] ?? '')) !== ''
                && trim((string) ($external_representative['country'] ?? '')) !== '';
        }
    }

    $map_ownerships_codes = [];
    $map_ownerships_owners_codes = [];
    $map_ownerships_representative_owner_code = [];
    $map_ownerships_external_representative_code = [];
    foreach($data['Ownerships'] as $ownership) {
        if(isset($ownership['code'])) {
            $map_ownerships_codes[$ownership['code']] = true;
            if(isset($ownership['owner_code'])) {
                $map_ownerships_owners_codes[$ownership['code']][] = $ownership['owner_code'];
            }
            if(isset($ownership['representative_owner_code']) && trim((string) $ownership['representative_owner_code']) !== '') {
                $map_ownerships_representative_owner_code[$ownership['code']] = $ownership['representative_owner_code'];
            }
            if(isset($ownership['external_representative_code']) && trim((string) $ownership['external_representative_code']) !== '') {
                $map_ownerships_external_representative_code[$ownership['code']] = $ownership['external_representative_code'];
            }
        }
    }

    foreach(array_keys($map_ownerships_codes) as $ownership_code) {
        if(trim((string) $ownership_code) === '') {
            continue;
        }

        $contact_type = null;
        $contact_code = null;
        $has_email = false;
        $has_complete_address = false;

        if(isset($map_ownerships_external_representative_code[$ownership_code])) {
            $contact_type = 'external representative';
            $contact_code = $map_ownerships_external_representative_code[$ownership_code];
            $has_email = $map_external_representatives_has_email[$contact_code] ?? false;
            $has_complete_address = $map_external_representatives_has_complete_address[$contact_code] ?? false;
        }
        else {
            $owner_codes = array_values(array_unique(array_filter(
                $map_ownerships_owners_codes[$ownership_code] ?? [],
                static fn($owner_code) => trim((string) $owner_code) !== ''
            )));
            if(count($owner_codes) !== 1) {
                continue;
            }

            $contact_type = 'sole owner';
            $contact_code = $owner_codes[0];
            $has_email = $map_owners_has_email[$contact_code] ?? false;
            $has_complete_address = $map_owners_has_complete_address[$contact_code] ?? false;
        }

        if($contact_type) {
            if(!$has_complete_address) {
                ++$result['errors'];
                $result['logs'][] = "ERR - missing `street`, `city` or `country` for $contact_type with code '$contact_code' referenced by ownership_code '$ownership_code'";
            }
        }
    }

    $map_property_entrances_codes = [];
    foreach($data['Entrances'] as $property_entrance) {
        if(isset($property_entrance['code'])) {
            $map_property_entrances_codes[$property_entrance['code']] = true;
        }
    }

    $map_property_lots_codes = [];
    foreach($data['Lots'] as $property_lot) {
        if(isset($property_lot['code'])) {
            $map_property_lots_codes[$property_lot['code']] = true;
        }
    }

    $map_apportionment_keys_codes = [];
    foreach($data['Apport_keys'] as $apportionment_key) {
        if(isset($apportionment_key['code'])) {
            $map_apportionment_keys_codes[$apportionment_key['code']] = $apportionment_key;
        }
    }

    $map_suppliers_codes = [];
    foreach($data['Supplierships'] as $suppliership) {
        if(isset($suppliership['supplier_code'])) {
            $map_suppliers_codes[$suppliership['supplier_code']] = true;
        }
    }

    // 2) - check mandatory fields & cross-references consistency

    foreach($data['Condominium'] as $index => $condo) {
        if(isset($condo['fiscal_period']) && !in_array(strtolower($condo['fiscal_period']), ['quarterly', 'tertially', 'semi-annually', 'annually'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `fiscal_period` {$condo['fiscal_period']} in Condominium sheet at row " . ($index + 2);
        }
        if(!isset($condo['code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `code` in Condominium sheet at row " . ($index + 2);
        }
        if($index > 0) {
            ++$result['errors'];
            $result['logs'][] = "ERR - more than one Condominium found in Condominium sheet at row " . ($index + 2);
        }
        $duplicate = Condominium::search([
                ['code', 'ilike', $condo['code']]
            ])
            ->first();
        if($duplicate) {
            ++$result['errors'];
            $result['logs'][] = "ERR - existing Condominium found for `code` {$condo['code']} in Condominium sheet at row " . ($index + 2);
        }
        if(isset($condo['registration_number']) && strlen($condo['registration_number']) > 0) {
            $duplicate = Condominium::search([
                    ['registration_number', '=', $condo['registration_number']]
                ])
                ->first();
            if($duplicate) {
                ++$result['errors'];
                $result['logs'][] = "ERR - existing Condominium found for `registration_number` {$condo['registration_number']} in Condominium sheet at row " . ($index + 2);
            }
            $duplicate = Identity::search([
                    ['registration_number', '=', $condo['registration_number']]
                ])
                ->first();
            if($duplicate) {
                ++$result['errors'];
                $result['logs'][] = "ERR - existing Identity found for `registration_number` {$condo['registration_number']} in Condominium sheet at row " . ($index + 2);
            }
        }
        if(isset($condo['manager_code'])) {
            $managerEmployee = Employee::search(['id', '=', $condo['manager_code']])->first();
            if(!$managerEmployee) {
                ++$result['errors'];
                $result['logs'][] = "ERR - unknown referenced manager employee with code {$condo['manager_code']} in Condominium sheet at row " . ($index + 2);
            }
        }
        if(isset($condo['accountant_code'])) {
            $accountantEmployee = Employee::search(['id', '=', $condo['accountant_code']])->first();
            if(!$accountantEmployee) {
                ++$result['errors'];
                $result['logs'][] = "ERR - unknown referenced accountant employee with code {$condo['accountant_code']} in Condominium sheet at row " . ($index + 2);
            }
        }

    }

    $map_bank_accounts_primary = [];
    foreach($data['Bank_accounts'] as $index => $bank_account) {
        /*
        if(!isset($bank_account['code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `code` in Bank_accounts sheet at row " . ($index + 2);
        }
        */
        if($bank_account['is_primary']) {
            if(isset($map_bank_accounts_primary[$bank_account['type']])) {
                ++$result['errors'];
                $result['logs'][] = "ERR - duplicate `is_primary` in Bank_accounts sheet at row " . ($index + 2);
                continue;
            }
            $map_bank_accounts_primary[$bank_account['type']] = true;
        }
        if(!isset($bank_account['iban'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `iban` in Bank_accounts sheet at row " . ($index + 2);
        }
        elseif(!$is_valid_iban($bank_account['iban'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `iban` ({$bank_account['iban']}) in Bank_accounts sheet at row " . ($index + 2);
        }
    }

    foreach($data['Owners'] as $index => $owner) {
        if(!isset($owner['code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `code` in Owner sheet at row " . ($index + 2);
        }

        foreach(['iban_1', 'iban_2', 'iban_3'] as $iban_field) {
            if(isset($owner[$iban_field]) && !$is_valid_iban($owner[$iban_field])) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid `$iban_field` ({$owner[$iban_field]}) in Owner sheet at row " . ($index + 2);
            }
        }

        // #todo - perform checks based on target schema constraints and fields types

        $owner_type_code = strtoupper(trim((string) ($owner['type'] ?? '')));
        $owner_firstname = trim($owner['firstname'] ?? '');
        // allow letters (Unicode), space, apostrophe, hyphen for individuals
        if($owner_type_code === 'IN' && $owner_firstname !== '' && !preg_match('/^[\p{L}\'\- ]+$/u', $owner_firstname)) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid chars for `firstname` ({$owner['firstname']}) in Owner sheet at row " . ($index + 2);
        }

        if($owner_type_code === 'IN' && $owner_firstname !== '' && strlen($owner_firstname) < 2) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid length (<2) for `firstname` ({$owner['firstname']}) in Owner sheet at row " . ($index + 2);
        }

        $owner_lastname = trim($owner['lastname'] ?? '');
        if($owner_lastname === '') {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `lastname` in Owner sheet at row " . ($index + 2);
        }
        // allow letters (Unicode), space, apostrophe, hyphen for individuals
        elseif($owner_type_code === 'IN' && !preg_match('/^[\p{L}\'\- ]+$/u', $owner_lastname)) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid chars for `lastname` ({$owner['lastname']}) in Owner sheet at row " . ($index + 2);
        }

        if(!preg_match('/^[a-z]{2}$/', $owner['lang'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `lang` ({$owner['lang']}) in Owner sheet at row " . ($index + 2);

        }

        if(!preg_match('/^[A-Z]{2}$/', $owner['country'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `country` ({$owner['country']}) in Owner sheet at row " . ($index + 2);

        }

        if(strlen($owner['email_1']) > 0 && !preg_match('/^([_a-z0-9-\.]+)(\+([_a-z0-9]+))?@(([a-z0-9-]+\.)*)([a-z0-9-]{1,63})(\.[a-z-]{2,24})$/i', $owner['email_1'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `email_1` ({$owner['email_1']}) in Owner sheet at row " . ($index + 2);

        }

        if(strlen($owner['email_2']) > 0 && !preg_match('/^([_a-z0-9-\.]+)(\+([_a-z0-9]+))?@(([a-z0-9-]+\.)*)([a-z0-9-]{1,63})(\.[a-z-]{2,24})$/i', $owner['email_2'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `email_2` ({$owner['email_2']}) in Owner sheet at row " . ($index + 2);

        }

        if(!preg_match('/^\+?[0-9]*$/', $owner['phone_1'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `phone_1` ({$owner['phone_1']}) in Owner sheet at row " . ($index + 2);

        }

        if(!preg_match('/^\+?[0-9]*$/', $owner['phone_2'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `phone_2` ({$owner['phone_2']}) in Owner sheet at row " . ($index + 2);

        }

        if(!preg_match('/^\+?[0-9]*$/', $owner['mobile_1'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `mobile_1` ({$owner['mobile_1']}) in Owner sheet at row " . ($index + 2);
        }

        if(!preg_match('/^\+?[0-9]*$/', $owner['mobile_2'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `mobile_2` ({$owner['mobile_2']}) in Owner sheet at row " . ($index + 2);
        }

    }

    foreach($data['External_representatives'] ?? [] as $index => $external_representative) {
        foreach(['iban_1', 'iban_2', 'iban_3'] as $iban_field) {
            if(isset($external_representative[$iban_field]) && !$is_valid_iban($external_representative[$iban_field])) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid `$iban_field` ({$external_representative[$iban_field]}) in External_representatives sheet at row " . ($index + 2);
            }
        }

        $representative_type_code = strtoupper(trim((string) ($external_representative['type'] ?? '')));
        $representative_firstname = trim($external_representative['firstname'] ?? '');
        // allow letters (Unicode), space, apostrophe, hyphen for individuals
        if($representative_type_code === 'IN' && $representative_firstname !== '' && !preg_match('/^[\p{L}\'\- ]+$/u', $representative_firstname)) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid chars for `firstname` ({$external_representative['firstname']}) in External_representatives sheet at row " . ($index + 2);
        }

        if($representative_type_code === 'IN' && $representative_firstname !== '' && strlen($representative_firstname) < 2) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid length (<2) for `firstname` ({$external_representative['firstname']}) in External_representatives sheet at row " . ($index + 2);
        }

        $representative_lastname = trim($external_representative['lastname'] ?? '');
        if($representative_lastname === '') {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `lastname` in External_representatives sheet at row " . ($index + 2);
        }
        // allow letters (Unicode), space, apostrophe, hyphen for individuals
        elseif($representative_type_code === 'IN' && !preg_match('/^[\p{L}\'\- ]+$/u', $representative_lastname)) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid chars for `lastname` ({$external_representative['lastname']}) in External_representatives sheet at row " . ($index + 2);
        }
    }

    $ownerships_shares = [];

    foreach($data['Ownerships'] as $index => $ownership) {
        $row_index = $index + 2;

        if(!isset($ownership['code']) || $ownership['code'] === '') {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `code` in Ownership sheet at row " . $row_index;
            continue;
        }

        if(!isset($ownership['owner_code']) || $ownership['owner_code'] === '') {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `owner_code` in Ownership sheet at row " . $row_index;
        }
        elseif(!isset($map_owners_codes[$ownership['owner_code']])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `owner_code` '" . $ownership['owner_code'] . "' in Ownership sheet at row " . $row_index;
        }

        $code = $ownership['code'];

        if(!isset($ownerships_shares[$code])) {
            $ownerships_shares[$code] = [
                'rows'                 => [],
                'shares_full_property' => 0.0,
                'shares_bare_property' => 0.0,
                'shares_usufruct'      => 0.0,
                'shares_total'         => (float) $ownership['shares_total']
            ];
        }

        $ownerships_shares[$code]['rows'][] = $row_index;

        foreach(['shares_full_property', 'shares_bare_property', 'shares_usufruct'] as $field) {
            if(isset($ownership[$field]) && $ownership[$field] !== '') {
                if(!is_int($ownership[$field])) {
                    // Target type compatibility is reported by the generic validator.
                    continue;
                }
                if($ownership[$field] < 0) {
                    ++$result['errors'];
                    $result['logs'][] = "ERR - invalid natural integer value for `$field` in Ownership sheet at row " . $row_index;
                }
                else {
                    $ownerships_shares[$code][$field] += (float) $ownership[$field];
                }
            }
        }

        if(isset($ownership['shares_total']) && $ownership['shares_total'] !== '') {
            if(is_int($ownership['shares_total']) && $ownership['shares_total'] < 0) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid natural integer value for `shares_total` in Ownership sheet at row " . $row_index;
            }
        }
    }

    foreach($ownerships_shares as $code => $stats) {
        $rows = implode(', ', $stats['rows']);

        $shares_full_property = $stats['shares_full_property'] ?? 0;
        $shares_bare_property = $stats['shares_bare_property'] ?? 0;
        $shares_usufruct      = $stats['shares_usufruct'] ?? 0;
        $shares_total         = $stats['shares_total'] ?? 0;

        if(abs($shares_bare_property - $shares_usufruct) >= 0.01) {
            ++$result['errors'];
            $result['logs'][] =
                "ERR - invalid ownership shares for code `$code`: " .
                "`shares_bare_property` sum ($shares_bare_property) must equal " .
                "`shares_usufruct` sum ($shares_usufruct) at rows: " . $rows;
        }

        if(abs(($shares_bare_property + $shares_full_property) - $shares_total) >= 0.01) {
            ++$result['errors'];
            $result['logs'][] =
                "ERR - invalid ownership shares for code `$code`: " .
                "`shares_bare_property` sum ($shares_bare_property) + " .
                "`shares_full_property` sum ($shares_full_property) must equal " .
                "`shares_total` sum ($shares_total) at rows: " . $rows;
        }
    }

    foreach($data['Ownerships_com_prefs'] as $index => $ownership_communication) {
        $ownership_code = $ownership_communication['ownership_code'] ?? null;
        $ownership_title = (string) ($ownership_communication['ownership_title'] ?? '');

        if(!isset($ownership_communication['ownership_code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `ownership_code` in Ownership_com sheet at row " . ($index + 2);
        }
        elseif(!isset($map_ownerships_codes[$ownership_code])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `ownership_code` '" . $ownership_code . "' in Ownership_com sheet at row " . ($index + 2);
        }
        if($ownership_title === '') {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `ownership_title` '" . $ownership_code . "' in Ownership_com sheet at row " . ($index + 2);
        }
        $preferences = ['general_assembly_call', 'general_assembly_minutes', 'expense_statement', 'fund_request', 'technical_communication'];
        foreach($preferences as $preference) {
            $has_email_channel = false;
            foreach(explode(',', (string) ($ownership_communication[$preference] ?? '')) as $channel) {
                if(strtolower(trim($channel)) === 'email') {
                    $has_email_channel = true;
                    break;
                }
            }

            if(!$has_email_channel) {
                continue;
            }

            $has_email = false;
            if(isset($map_ownerships_external_representative_code[$ownership_code])) {
                $external_representative_code = $map_ownerships_external_representative_code[$ownership_code];
                $has_email = $map_external_representatives_has_email[$external_representative_code] ?? false;
            }
            elseif(isset($map_ownerships_representative_owner_code[$ownership_code])) {
                $owner_code = $map_ownerships_representative_owner_code[$ownership_code];
                $has_email = $map_owners_has_email[$owner_code] ?? false;
            }
            else {
                foreach($map_ownerships_owners_codes[$ownership_code] ?? [] as $owner_code) {
                    if($map_owners_has_email[$owner_code] ?? false) {
                        $has_email = true;
                        break;
                    }
                }
            }

            if(!$has_email) {
                ++$result['errors'];
                $result['logs'][] = "ERR - missing `email_1` or `email_2` for ownership_code '" . $ownership_code . "' while `email` is used in `{$preference}` in Ownership_com sheet at row " . ($index + 2);
            }
        }
    }

    foreach($data['Entrances'] as $index => $owner) {
        if(!isset($owner['code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `code` in Entrances sheet at row " . ($index + 2);
        }
    }

    foreach($data['Lots'] as $index => $property_lot) {
        if(!isset($property_lot['code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `code` in `Lots` sheet at row " . ($index + 2);
        }
        if(!isset($property_lot['entrance_code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `entrance_code` in `Lots` sheet at row " . ($index + 2);
        }
        if(!isset($map_property_entrances_codes[$property_lot['entrance_code']])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `entrance_code` '" . $property_lot['entrance_code'] . "' in `Lots` sheet at row " . ($index + 2);
        }
        if(!isset($property_lot['ref'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `ref` in `Lots` sheet at row " . ($index + 2);
        }
        if(!isset($property_lot['nature'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `nature` in `Lots` sheet at row " . ($index + 2);
        }

        // check nature consistency

        // #todo - complete
        $nature = [
            'APPARTEMENT'   => 'apartment',
            'APARTMENT'     => 'apartment',
            'PARKING'       => 'parking',
            'GARAGE'        => 'garage',
            'ROOM'          => 'room'
            ][$property_lot['nature']] ?? strtolower($property_lot['nature']);

        $propertyLotNature = PropertyLotNature::search(['code', '=', $nature])
            ->first();

        if(!$propertyLotNature) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown code ({$property_lot['nature']}) for `nature` in `Lots` sheet at row " . ($index + 2);
        }
    }

    $active_ownerships_by_lot = [];
    foreach($data['Ownerships_history'] as $index => $ownership_history) {
        if(!isset($ownership_history['lot_code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing lot_code in Ownerships_history sheet at row " . ($index + 2);
        }
        if(!isset($map_property_lots_codes[$ownership_history['lot_code']])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `lot_code` '" . $ownership_history['lot_code'] . "' in Ownerships_history sheet at row " . ($index + 2);
        }
        if(!isset($ownership_history['ownership_code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `ownership_code` in Ownerships_history sheet at row " . ($index + 2);
        }
        if(!isset($map_ownerships_codes[$ownership_history['ownership_code']])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `ownership_code` '" . $ownership_history['ownership_code'] . "' in Ownerships_history sheet at row " . ($index + 2);
        }
        if(!isset($ownership_history['date_from'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `date_from` in Ownerships_history sheet at row " . ($index + 2);
        }
        if(isset($ownership_history['lot_code'], $ownership_history['ownership_code']) && !isset($ownership_history['date_to'])) {
            $active_ownerships_by_lot[$ownership_history['lot_code']][$ownership_history['ownership_code']][] = $index + 2;
        }

    }

    foreach($active_ownerships_by_lot as $lot_code => $ownerships) {
        if(count($ownerships) > 1) {
            ++$result['errors'];
            $rows = implode(', ', array_merge(...array_values($ownerships)));
            $result['logs'][] = "ERR - multiple active ownerships for `lot_code` '$lot_code' in Ownerships_history sheet at rows: $rows";
        }
    }

    foreach($data['Apport_keys'] as $index => $apportionment_key) {
        if(!isset($apportionment_key['code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `code` in Apport_keys sheet at row " . ($index + 2);
        }
        if(!isset($apportionment_key['total_shares'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `total_shares` in Apport_keys sheet at row " . ($index + 2);
        }
    }

    foreach($data['Apport_shares'] as $index => $apportionment_share) {
        if(!isset($apportionment_share['apport_key_code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `apport_key_code` in Apport_shares sheet at row " . ($index + 2);
        }
        if(!isset($apportionment_share['lot_code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `lot_code` in Apport_shares sheet at row " . ($index + 2);
        }
        if(!isset($apportionment_share['lot_shares'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `lot_shares` in Apport_shares sheet at row " . ($index + 2);
        }
        if(!isset($map_apportionment_keys_codes[$apportionment_share['apport_key_code']])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `apport_key_code` '" . $apportionment_share['apport_key_code'] . "' in Apport_shares sheet at row " . ($index + 2);
        }
        if(!isset($map_property_lots_codes[$apportionment_share['lot_code']])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `lot_code` '" . $apportionment_share['lot_code'] . "' in Apport_shares sheet at row " . ($index + 2);
        }
    }

    foreach($data['Supplierships'] as $index => $suppliership) {
        if(!isset($suppliership['supplier_code'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `supplier_code` in Supplierships sheet at row " . ($index + 2);
        }

        $supplier = null;
        if(str_starts_with($suppliership['supplier_code'], 'uuid-')) {
            $uuid = substr($suppliership['supplier_code'], 5);
            $supplier = Supplier::search(['uuid', '=', $uuid])->first();

            // #todo - fetch the missing supplier from GLOBAL instance
        }
        else {
            $supplier = Supplier::id((int) $suppliership['supplier_code'])->first();
        }

        if(!$supplier) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `supplier_code` '" . $suppliership['supplier_code'] . "' in suppliership sheet at row " . ($index + 2);
        }
    }

    // 3) - check database consistency/constraints

    foreach($data['Condominium'] as $index => $condo) {
        $condominium = null;
        if(isset($condo['registration_number'])) {
            $condominium = Condominium::search(['registration_number', '=', $condo['registration_number']])->first();
            if($condominium) {
                ++$result['errors'];
                $result['logs'][] = "ERR - a condominium with same registration number already exists [{$condo['registration_number']}]";
            }
        }
        if(!$condominium && isset($condo['cadastral_number'])) {
            $condominium = Condominium::search(['cadastral_number', '=', $condo['cadastral_number']])->first();
            if($condominium) {
                ++$result['errors'];
                $result['logs'][] = "ERR - a condominium with same cadastral number already exists [{$condo['cadastral_number']}]";
            }
        }
        if(!$condominium && isset($condo['vat_number'])) {
            $condominium = Condominium::search(['vat_number', '=', $condo['vat_number']])->first();
            if($condominium) {
                ++$result['errors'];
                $result['logs'][] = "ERR - a condominium with same VAT number already exists [{$condo['vat_number']}]";
            }
        }
    }


    $map_apport_shares_totals = [];
    $map_share_totals = [];
    foreach($data['Apport_shares'] as $index => $apportionment_share) {
        if(!isset($map_share_totals[$apportionment_share['apport_key_code']])) {
            $map_share_totals[$apportionment_share['apport_key_code']] = 0;
        }
        $map_share_totals[$apportionment_share['apport_key_code']] += $apportionment_share['lot_shares'];
    }

    foreach($data['Apport_keys'] as $index => $apportionment_key) {
        $total = $map_share_totals[$apportionment_key['code']] ?? 0;
        if($apportionment_key['total_shares'] !== $total) {
            ++$result['errors'];
            $result['logs'][] = "ERR - `total_shares` for apportionment key '" . $apportionment_key['code'] . "' ({$apportionment_key['total_shares']}) does not match total of shares ({$total})";
        }
    }

    /*
    foreach($map_apport_shares_totals as $apport_key_code => $total) {
        $apport_key = $map_apportionment_keys_codes[$apport_key_code];
        if($apport_key['total_shares'] != $total) {
            ++$result['errors'];
            $result['logs'][] = "ERR - `total_shares` for apportionment key '" . $apport_key_code . "' ({$apport_key['total_shares']}) does not match total of shares ({$total})";
        }
    }
    */

if(count($result['logs']) <= 0) {
    $result['logs'][] = "INFO- file is valid (no errors found).";
}

DataImport::id($params['id'])
    ->update([
        'logs'   => json_encode($result['logs'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'status' => ($result['errors'] > 0) ? 'failing' : 'ready'
    ]);

$context->httpResponse()
    ->body(['result' => $result])
    ->send();

