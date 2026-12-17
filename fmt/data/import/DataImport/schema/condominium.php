<?php

[$params, $providers] = eQual::announce([
    'description' => "Returns the condominium data import schema.",
    'params'      => [],
    'access'      => [
        'visibility' => 'protected'
    ],
    'response'    => [
        'accept-origin' => '*',
        'content-type'  => 'application/json',
        'charset'       => 'utf-8'
    ],
    'providers'   => ['context']
]);

['context' => $context] = $providers;

$schema = [
    'sheets' => [
        'Condominium' => [
            'code', 'name', 'registration_number', 'cadastral_number', 'has_vat',
            'vat_number', 'street', 'zip', 'city', 'country', 'lang',
            'manager_code', 'accountant_code', 'fiscal_year_start',
            'fiscal_year_end', 'fiscal_period', 'expense_mode',
            'chart_accounts_code'
        ],
        'Bank_accounts' => ['description', 'type', 'iban', 'is_primary'],
        'External_representatives' => [
            'code', 'type', 'lastname', 'firstname', 'title', 'street', 'zip',
            'city', 'country', 'lang', 'phone_1', 'phone_2', 'mobile_1',
            'mobile_2', 'email_1', 'email_2', 'iban_1', 'iban_2', 'iban_3',
            'date_of_birth', 'citizen_identification', 'vat_number',
            'registration_number'
        ],
        'Owners' => [
            'code', 'type', 'lastname', 'firstname', 'title', 'street', 'zip',
            'city', 'country', 'lang', 'phone_1', 'phone_2', 'mobile_1',
            'mobile_2', 'email_1', 'email_2', 'iban_1', 'iban_2', 'iban_3',
            'date_of_birth', 'citizen_identification', 'vat_number',
            'registration_number'
        ],
        'Ownerships' => [
            'code', 'owner_code', 'shares_full_property', 'shares_bare_property',
            'shares_usufruct', 'shares_total', 'representative_owner_code',
            'external_representative_code', 'extref'
        ],
        'Ownerships_com_prefs' => [
            'ownership_code', 'general_assembly_call', 'general_assembly_minutes',
            'expense_statement', 'fund_request', 'technical_communication',
            'ownership_title'
        ],
        'Entrances' => ['code', 'name', 'street', 'zip', 'city', 'country'],
        'Lots' => [
            'code', 'ref', 'nature', 'entrance_code', 'floor', 'column',
            'letterbox', 'area', 'primary_lot_code', 'cadastral_number'
        ],
        'Ownerships_history' => ['lot_code', 'ownership_code', 'date_from', 'date_to'],
        'Apport_keys' => ['code', 'description', 'total_shares'],
        'Apport_shares' => ['apport_key_code', 'lot_code', 'lot_shares'],
        'Supplierships' => ['supplier_code']
    ],
    'normalizers' => [
        'Condominium' => [
            'has_vat'                   => 'boolean',
            'zip'                       => 'string',
            'registration_number'       => 'string'
        ],
        'Bank_accounts' => [
            'is_primary'                => 'boolean'
        ],
        'Ownerships' => [
            'shares_full_property'      => 'integer',
            'shares_bare_property'      => 'integer',
            'shares_usufruct'           => 'integer',
            'shares_total'              => 'integer'
        ],
        'Owners' => [
            'zip'                       => 'string',
            'citizen_identification'    => 'string'
        ],
        'External_representatives' => [
            'zip'                       => 'string'
        ],
        'Entrances' => [
            'zip'                       => 'string'
        ]
    ]
];

$context->httpResponse()
    ->body($schema)
    ->send();

