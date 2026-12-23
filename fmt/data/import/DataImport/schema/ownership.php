<?php

[$params, $providers] = eQual::announce([
    'description' => "Returns the ownership data import schema.",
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
        'owners' => [
            'condo_code', 'type', 'lastname', 'firstname', 'title', 'street',
            'zip', 'city', 'country', 'lang', 'phone_1', 'phone_2', 'mobile_1',
            'email_1', 'email_2', 'iban_1', 'iban_2', 'iban_3', 'date_of_birth',
            'citizen_identification', 'vat_number', 'registration_number',
            'shares_full_property', 'shares_bare_property', 'shares_usufruct',
            'shares_total', 'is_representative_owner'
        ]
    ],
    'normalizers' => [
        'owners' => [
            'zip'                       => 'string',
            'citizen_identification'    => 'string',
            'registration_number'       => 'string',
            'shares_full_property'      => 'integer',
            'shares_bare_property'      => 'integer',
            'shares_usufruct'           => 'integer',
            'shares_total'              => 'integer'
        ]
    ]
];

$context->httpResponse()
    ->body($schema)
    ->send();

