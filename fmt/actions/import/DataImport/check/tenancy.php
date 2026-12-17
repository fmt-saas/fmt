<?php

use equal\orm\usages\UsageUri;
use equal\text\TextTransformer;
use fmt\import\DataImport;
use identity\Identity;
use identity\IdentityType;
use realestate\property\Condominium;
use realestate\property\Tenant;

[$params, $providers] = eQual::announce([
    'description'   => "Checks a tenancy data import.",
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
    ->read(['name', 'import_type'])
    ->first();

if(!$dataImport) {
    throw new Exception('unknown_data_import', EQ_ERROR_UNKNOWN_OBJECT);
}

if($dataImport['import_type'] !== 'tenancy_import') {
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

$tenancies_data = current($data) ?: [];
$tenancy_sheet_name = array_key_first($data);

$target_validation_map = [
    $tenancy_sheet_name => [
        [
            'entity' => Condominium::class,
            'fields' => [
                'condo_code' => 'code'
            ]
        ],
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
        ]
    ]
];

$validate_target_map($data, $target_validation_map, $result);

$identity_rows = [];

if(count($tenancies_data) <= 0) {
    ++$result['errors'];
    $result['logs'][] = "ERR - empty tenancy import sheet";
}

foreach($tenancies_data as $index => $tenancy_row) {
    $row_index = $index + 2;
    $row_condo_code = trim((string) ($tenancy_row['condo_code'] ?? ''));
    $condominium = null;

    if($row_condo_code === '') {
        ++$result['errors'];
        $result['logs'][] = "ERR - missing `condo_code` in tenancy import sheet at row $row_index";
    }
    else {
        $condominium = Condominium::search(['code', '=', $row_condo_code])
            ->read(['id'])
            ->first();
        if(!$condominium) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `condo_code` ($row_condo_code) in tenancy import sheet at row $row_index";
        }
    }

    $type_code = strtoupper(trim((string) ($tenancy_row['type'] ?? '')));
    $type = null;

    if($type_code === '') {
        ++$result['errors'];
        $result['logs'][] = "ERR - missing `type` in tenancy import sheet at row $row_index";
    }
    else {
        $type = IdentityType::search(['code', '=', $type_code])
            ->read(['id'])
            ->first();
        if(!$type) {
            ++$result['errors'];
            $result['logs'][] = "ERR - unknown `type` ({$tenancy_row['type']}) in tenancy import sheet at row $row_index";
        }
    }

    $firstname = trim((string) ($tenancy_row['firstname'] ?? ''));
    if($type_code === 'IN' && $firstname !== '' && !preg_match('/^[\p{L}\'\- ]+$/u', $firstname)) {
        ++$result['errors'];
        $result['logs'][] = "ERR - invalid chars for `firstname` ({$tenancy_row['firstname']}) in tenancy import sheet at row $row_index";
    }
    if($type_code === 'IN' && $firstname !== '' && strlen($firstname) < 2) {
        ++$result['errors'];
        $result['logs'][] = "ERR - invalid length (<2) for `firstname` ({$tenancy_row['firstname']}) in tenancy import sheet at row $row_index";
    }

    $lastname = trim((string) ($tenancy_row['lastname'] ?? ''));
    if($lastname === '') {
        ++$result['errors'];
        $result['logs'][] = "ERR - missing `lastname` in tenancy import sheet at row $row_index";
    }
    elseif($type_code === 'IN' && !preg_match('/^[\p{L}\'\- ]+$/u', $lastname)) {
        ++$result['errors'];
        $result['logs'][] = "ERR - invalid chars for `lastname` ({$tenancy_row['lastname']}) in tenancy import sheet at row $row_index";
    }

    if(!empty($tenancy_row['title']) && !in_array($tenancy_row['title'], ['Madame', 'Mme', 'Monsieur', 'M', 'Mr', 'Mrs', 'Ms', 'Dr', 'Pr'], true)) {
        ++$result['errors'];
        $result['logs'][] = "ERR - invalid `title` ({$tenancy_row['title']}) in tenancy import sheet at row $row_index";
    }

    $identity = null;
    if(!empty($tenancy_row['citizen_identification'])) {
        $identity = Identity::search(['citizen_identification', '=', $tenancy_row['citizen_identification']])
            ->read(['id'])
            ->first();
        if(!$identity) {
            $identity = Identity::search(['registration_number', '=', $tenancy_row['citizen_identification']])
                ->read(['id'])
                ->first();
        }
    }
    if(!$identity && !empty($tenancy_row['registration_number'])) {
        $identity = Identity::search(['registration_number', '=', $tenancy_row['registration_number']])
            ->read(['id'])
            ->first();
    }
    if(!$identity && !empty($tenancy_row['vat_number'])) {
        $identity = Identity::search(['vat_number', '=', $tenancy_row['vat_number']])
            ->read(['id'])
            ->first();
    }

    if(!$identity) {
        $zip = trim((string) ($tenancy_row['zip'] ?? ''));
        $country = strtoupper(trim((string) ($tenancy_row['country'] ?? '')));
        $legal_name = $type_code === 'IN'
            ? TextTransformer::toAscii(trim($firstname . ' ' . $lastname))
            : TextTransformer::toAscii($lastname);
        $legal_name = str_replace(["'", ' '], '-', $legal_name);

        if($type_code !== '' && $legal_name !== '' && $zip !== '' && $country !== '') {
            $slug = strtolower(implode('-', [$type_code, $legal_name, $zip, $country]));
            if(strlen($slug) > 255) {
                $slug = substr($slug, 0, 255);
            }
            $identity = Identity::search(['slug_hash', '=', md5($slug)])
                ->read(['id'])
                ->first();
        }
    }

    if(!$identity && $type_code === 'CO' && empty($tenancy_row['registration_number'])) {
        ++$result['errors'];
        $result['logs'][] = "ERR - missing `registration_number` for company identity creation in tenancy import sheet at row $row_index";
    }

    if($identity) {
        $identity_key = 'identity:' . $identity['id'];
    }
    elseif(!empty($tenancy_row['citizen_identification'])) {
        $identity_key = 'citizen_identification:' . $tenancy_row['citizen_identification'];
    }
    elseif(!empty($tenancy_row['registration_number'])) {
        $identity_key = 'registration_number:' . $tenancy_row['registration_number'];
    }
    elseif(!empty($tenancy_row['vat_number'])) {
        $identity_key = 'vat_number:' . $tenancy_row['vat_number'];
    }
    else {
        $identity_key = 'identity_row:' . $type_code . '|' . strtolower($firstname) . '|' . strtolower($lastname) . '|' . strtolower((string) ($tenancy_row['zip'] ?? '')) . '|' . strtoupper((string) ($tenancy_row['country'] ?? ''));
    }

    if(isset($identity_rows[$identity_key])) {
        ++$result['errors'];
        $result['logs'][] = "ERR - duplicate tenant identity in tenancy import sheet at rows {$identity_rows[$identity_key]} and $row_index";
    }
    else {
        $identity_rows[$identity_key] = $row_index;
    }

    if($identity && $condominium) {
        $tenant = Tenant::search(['identity_id', '=', $identity['id']])
            ->read(['id', 'condo_id'])
            ->first();
        if($tenant && (int) $tenant['condo_id'] !== (int) $condominium['id']) {
            ++$result['errors'];
            $result['logs'][] = "ERR - identity id {$identity['id']} is already assigned to tenant id {$tenant['id']} in another condominium at row $row_index";
        }
    }

    if(isset($tenancy_row['lang']) && $tenancy_row['lang'] !== null && $tenancy_row['lang'] !== '' && !in_array(strtolower($tenancy_row['lang']), ['en', 'fr', 'nl'], true)) {
        ++$result['errors'];
        $result['logs'][] = "ERR - invalid `lang` ({$tenancy_row['lang']}) in tenancy import sheet at row $row_index";
    }

    if(isset($tenancy_row['country']) && $tenancy_row['country'] !== null && $tenancy_row['country'] !== '' && !preg_match('/^[A-Z]{2}$/', strtoupper($tenancy_row['country']))) {
        ++$result['errors'];
        $result['logs'][] = "ERR - invalid `country` ({$tenancy_row['country']}) in tenancy import sheet at row $row_index";
    }

    foreach(['email_1', 'email_2'] as $email_field) {
        if(!empty($tenancy_row[$email_field]) && !filter_var($tenancy_row[$email_field], FILTER_VALIDATE_EMAIL)) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `$email_field` ({$tenancy_row[$email_field]}) in tenancy import sheet at row $row_index";
        }
    }

    foreach(['phone_1', 'phone_2', 'mobile_1'] as $phone_field) {
        if(!empty($tenancy_row[$phone_field]) && !preg_match('/^\+?[0-9]*$/', $tenancy_row[$phone_field])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `$phone_field` ({$tenancy_row[$phone_field]}) in tenancy import sheet at row $row_index";
        }
    }

    foreach(['iban_1', 'iban_2', 'iban_3'] as $iban_field) {
        if(isset($tenancy_row[$iban_field]) && !$is_valid_iban($tenancy_row[$iban_field])) {
            ++$result['errors'];
            $result['logs'][] = "ERR - invalid `$iban_field` ({$tenancy_row[$iban_field]}) in tenancy import sheet at row $row_index";
        }
    }

    if(!empty($tenancy_row['date_of_birth']) && strtotime($tenancy_row['date_of_birth']) === false) {
        ++$result['errors'];
        $result['logs'][] = "ERR - invalid `date_of_birth` ({$tenancy_row['date_of_birth']}) in tenancy import sheet at row $row_index";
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

