<?php

use equal\orm\usages\UsageUri;
use fmt\import\DataImport;
use identity\Identity;
use identity\IdentityType;
use realestate\ownership\Owner;
use realestate\ownership\Ownership;
use realestate\property\Condominium;

[$params, $providers] = eQual::announce([
    'description'   => "Checks an ownership data import.",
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

if($dataImport['import_type'] !== 'ownership_import') {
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

    $ownerships_data = current($data) ?: [];
    $ownership_sheet_name = array_key_first($data);

    $target_validation_map = [
        $ownership_sheet_name => [
            [
                'entity' => Identity::class,
                'fields' => [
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
                ]
            ],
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

    $condo_id = null;
    $identity_rows = [];
    $representative_rows = [];
    $shares = [
        'rows'                 => [],
        'shares_full_property' => 0.0,
        'shares_bare_property' => 0.0,
        'shares_usufruct'      => 0.0,
        'shares_total'         => null
    ];

    if(count($ownerships_data) <= 0) {
        ++$result['errors'];
        $result['logs'][] = "ERR - empty ownership import sheet";
    }

    foreach($ownerships_data as $index => $ownership_row) {
        $row_index = $index + 2;
        $row_condo_code = trim((string) ($ownership_row['condo_code'] ?? ''));

        if($row_condo_code === '') {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `condo_code` in ownership import sheet at row " . $row_index;
        }
        else {
            $condominium = Condominium::search(['code', '=', $row_condo_code])->read(['id'])->first();
            if(!$condominium) {
                ++$result['errors'];
                $result['logs'][] = "ERR - unknown `condo_code` ($row_condo_code) in ownership import sheet at row " . $row_index;
            }
            elseif(!$condo_id) {
                $condo_id = $condominium['id'];
            }
            elseif((int) $condo_id !== (int) $condominium['id']) {
                ++$result['errors'];
                $result['logs'][] = "ERR - inconsistent `condo_code` ($row_condo_code) in ownership import sheet at row " . $row_index;
            }
        }

        $type_code = strtoupper(trim((string) ($ownership_row['type'] ?? '')));
        $type = null;

        if($type_code === '') {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `type` in ownership import sheet at row " . $row_index;
        }
        else {
            $type = IdentityType::search(['code', '=', $type_code])->read(['id'])->first();
            if(!$type) {
                ++$result['errors'];
                $result['logs'][] = "ERR - unknown `type` ({$ownership_row['type']}) in ownership import sheet at row " . $row_index;
            }
        }

        $owner_firstname = trim($ownership_row['firstname'] ?? '');
        if($type_code === 'IN' && $owner_firstname !== '' && !preg_match('/^[\p{L}\'\- ]+$/u', $owner_firstname)) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid chars for `firstname` ({$ownership_row['firstname']}) in ownership import sheet at row " . $row_index;
        }

        if($type_code === 'IN' && $owner_firstname !== '' && strlen($owner_firstname) < 2) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid length (<2) for `firstname` ({$ownership_row['firstname']}) in ownership import sheet at row " . $row_index;
        }

        $owner_lastname = trim($ownership_row['lastname'] ?? '');
        if($owner_lastname === '') {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `lastname` in ownership import sheet at row " . $row_index;
        }
        elseif($type_code === 'IN' && !preg_match('/^[\p{L}\'\- ]+$/u', $owner_lastname)) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid chars for `lastname` ({$ownership_row['lastname']}) in ownership import sheet at row " . $row_index;
        }

        if(!empty($ownership_row['title']) && !in_array($ownership_row['title'], ['Madame', 'Mme', 'Monsieur', 'M', 'Mr', 'Mrs', 'Ms', 'Dr', 'Pr'], true)) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `title` ({$ownership_row['title']}) in ownership import sheet at row " . $row_index;
        }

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

        if(!$identity && $type_code === 'CO' && empty($ownership_row['registration_number'])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `registration_number` for company identity creation in ownership import sheet at row " . $row_index;
        }

        $identity_key = null;
        if($identity) {
            $identity_key = 'identity:' . $identity['id'];
        }
        elseif(!empty($ownership_row['citizen_identification'])) {
            $identity_key = 'citizen_identification:' . $ownership_row['citizen_identification'];
        }
        elseif(!empty($ownership_row['registration_number'])) {
            $identity_key = 'registration_number:' . $ownership_row['registration_number'];
        }
        elseif(!empty($ownership_row['vat_number'])) {
            $identity_key = 'vat_number:' . $ownership_row['vat_number'];
        }
        else {
            $identity_key = 'identity_row:' . $type_code . '|' . strtolower($owner_firstname) . '|' . strtolower($owner_lastname) . '|' . strtolower($ownership_row['zip'] ?? '') . '|' . strtoupper($ownership_row['country'] ?? '');
        }

        if(isset($identity_rows[$identity_key])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - duplicate owner identity in ownership import sheet at rows {$identity_rows[$identity_key]} and $row_index";
            continue;
        }
        $identity_rows[$identity_key] = $row_index;

        if(isset($ownership_row['lang']) && $ownership_row['lang'] !== null && $ownership_row['lang'] !== '' && !in_array(strtolower($ownership_row['lang']), ['en', 'fr', 'nl'], true)) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `lang` ({$ownership_row['lang']}) in ownership import sheet at row " . $row_index;
        }

        if(isset($ownership_row['country']) && $ownership_row['country'] !== null && $ownership_row['country'] !== '' && !preg_match('/^[A-Z]{2}$/', strtoupper($ownership_row['country']))) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `country` ({$ownership_row['country']}) in ownership import sheet at row " . $row_index;
        }

        foreach(['email_1', 'email_2'] as $email_field) {
            if(!empty($ownership_row[$email_field]) && !preg_match('/^([_a-z0-9-\.]+)(\+([_a-z0-9]+))?@(([a-z0-9-]+\.)*)([a-z0-9-]{1,63})(\.[a-z-]{2,24})$/i', $ownership_row[$email_field])) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid `$email_field` ({$ownership_row[$email_field]}) in ownership import sheet at row " . $row_index;
            }
        }

        foreach(['phone_1', 'phone_2', 'mobile_1'] as $phone_field) {
            if(!empty($ownership_row[$phone_field]) && !preg_match('/^\+?[0-9]*$/', $ownership_row[$phone_field])) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid `$phone_field` ({$ownership_row[$phone_field]}) in ownership import sheet at row " . $row_index;
            }
        }

        foreach(['iban_1', 'iban_2', 'iban_3'] as $iban_field) {
            if(isset($ownership_row[$iban_field]) && !$is_valid_iban($ownership_row[$iban_field])) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid `$iban_field` ({$ownership_row[$iban_field]}) in ownership import sheet at row " . $row_index;
            }
        }

        if(!empty($ownership_row['date_of_birth']) && strtotime($ownership_row['date_of_birth']) === false) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `date_of_birth` ({$ownership_row['date_of_birth']}) in ownership import sheet at row " . $row_index;
        }

        if(array_key_exists('is_representative_owner', $ownership_row) && $ownership_row['is_representative_owner'] !== null && $ownership_row['is_representative_owner'] !== '') {
            $value = strtolower(trim((string) $ownership_row['is_representative_owner']));
            $is_valid_boolean = is_bool($ownership_row['is_representative_owner'])
                || is_numeric($ownership_row['is_representative_owner'])
                || in_array($value, ['1', 'true', 'yes', 'y', 'oui', 'o', 'x', '0', 'false', 'no', 'n', 'non'], true);

            if(!$is_valid_boolean) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid `is_representative_owner` ({$ownership_row['is_representative_owner']}) in ownership import sheet at row " . $row_index;
            }
            else {
                $is_representative_owner = is_bool($ownership_row['is_representative_owner'])
                    ? $ownership_row['is_representative_owner']
                    : (is_numeric($ownership_row['is_representative_owner'])
                        ? ((float) $ownership_row['is_representative_owner']) !== 0.0
                        : in_array($value, ['1', 'true', 'yes', 'y', 'oui', 'o', 'x'], true));

                if($is_representative_owner) {
                    $representative_rows[] = $row_index;
                }
            }
        }

        $shares['rows'][] = $row_index;

        foreach(['shares_full_property', 'shares_bare_property', 'shares_usufruct'] as $field) {
            if(array_key_exists($field, $ownership_row) && $ownership_row[$field] !== null && $ownership_row[$field] !== '') {
                if(!is_int($ownership_row[$field])) {
                    // Target type compatibility is reported by the generic validator.
                    continue;
                }
                if($ownership_row[$field] < 0) {
                    ++$result['errors'];
                    $result['logs'][] = "ERR - invalid natural integer value for `$field` in ownership import sheet at row " . $row_index;
                }
                else {
                    $shares[$field] += (float) $ownership_row[$field];
                }
            }
        }

        if(array_key_exists('shares_total', $ownership_row) && $ownership_row['shares_total'] !== null && $ownership_row['shares_total'] !== '') {
            if(!is_int($ownership_row['shares_total'])) {
                // Target type compatibility is reported by the generic validator.
            }
            elseif($ownership_row['shares_total'] < 0) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid natural integer value for `shares_total` in ownership import sheet at row " . $row_index;
            }
            elseif($shares['shares_total'] === null) {
                $shares['shares_total'] = (float) $ownership_row['shares_total'];
            }
            elseif(abs($shares['shares_total'] - (float) $ownership_row['shares_total']) >= 0.01) {
                ++$result['errors'];
                $result['logs'][] = "ERR - inconsistent `shares_total` in ownership import sheet at row " . $row_index;
            }
        }
    }

    if(count($ownerships_data) > 0) {
        $rows = implode(', ', $shares['rows']);
        $shares_full_property = $shares['shares_full_property'] ?? 0;
        $shares_bare_property = $shares['shares_bare_property'] ?? 0;
        $shares_usufruct = $shares['shares_usufruct'] ?? 0;
        $shares_total = $shares['shares_total'] ?? null;

        if($shares_total === null) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing `shares_total` for ownership import shares at rows: " . $rows;
        }
        else {
            if(abs($shares_bare_property - $shares_usufruct) >= 0.01) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid ownership shares: `shares_bare_property` sum ($shares_bare_property) must equal `shares_usufruct` sum ($shares_usufruct) at rows: " . $rows;
            }

            if(abs(($shares_bare_property + $shares_full_property) - $shares_total) >= 0.01) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid ownership shares: `shares_bare_property` sum ($shares_bare_property) + `shares_full_property` sum ($shares_full_property) must equal `shares_total` ($shares_total) at rows: " . $rows;
            }
        }
    }

    if(count($representative_rows) > 1) {
        ++$result['errors'];
        $result['logs'][] = "ERR - multiple representative owners in ownership import sheet at rows: " . implode(', ', $representative_rows);
    }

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

