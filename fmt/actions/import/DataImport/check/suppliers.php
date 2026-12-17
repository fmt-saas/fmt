<?php

use equal\orm\usages\UsageUri;
use fmt\import\DataImport;
use identity\Identity;

[$params, $providers] = eQual::announce([
    'description'   => "Checks a supplier data import.",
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

if($dataImport['import_type'] !== 'suppliers_import') {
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

    $suppliers_data = current($data);
    $supplier_sheet_name = array_key_first($data);
    $target_validation_map = [
        $supplier_sheet_name => [
            [
                'entity' => Identity::class,
                'fields' => [
                    'legal_name'         => 'legal_name',
                    'short_name'         => 'short_name',
                    'street'             => 'address_street',
                    'zip'                => 'address_zip',
                    'city'               => 'address_city',
                    'country'            => 'address_country',
                    'phone_1'            => 'phone',
                    'phone_2'            => 'phone_alt',
                    'mobile_1'           => 'mobile',
                    'email_1'            => 'email',
                    'email_2'            => 'email_alt',
                    'iban_1'             => 'bank_account_iban',
                    'vat_number'         => 'vat_number',
                    'registration_number' => 'registration_number'
                ]
            ]
        ]
    ];

    $validate_target_map($data, $target_validation_map, $result);

    foreach($suppliers_data as $index => $supplier) {
        if(!$supplier['legal_name']) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing mandatory `legal_name` in suppliers sheet at row " . ($index + 2);
        }
        if(!$supplier['registration_number']) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing mandatory `registration_number` in suppliers sheet at row " . ($index + 2);
        }
        if(!$supplier['street']) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing mandatory `street` in suppliers sheet at row " . ($index + 2);
        }
        if(!$supplier['zip']) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing mandatory `zip` in suppliers sheet at row " . ($index + 2);
        }
        if(!$supplier['city']) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing mandatory `city` in suppliers sheet at row " . ($index + 2);
        }
        if(!$supplier['country']) {
            ++$result['errors'];
            $result['logs'][] = "ERR - missing mandatory `country` in suppliers sheet at row " . ($index + 2);
        }

        foreach(['iban_1', 'iban_2', 'iban_3'] as $iban_field) {
            if(isset($supplier[$iban_field]) && !$is_valid_iban($supplier[$iban_field])) {
                ++$result['errors'];
                $result['logs'][] = "ERR - invalid `$iban_field` ({$supplier[$iban_field]}) in suppliers sheet at row " . ($index + 2);
            }
        }

        // attempt to find existing identity by registration number
        $identity = Identity::search(['registration_number', '=', $supplier['registration_number']])->first();

        if($identity) {
            ++$result['errors'];
            $result['logs'][] = "ERR - duplicated `{$supplier['registration_number']}` already assigned to identity id {$identity['id']} in suppliers sheet at row " . ($index + 2);
        }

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

