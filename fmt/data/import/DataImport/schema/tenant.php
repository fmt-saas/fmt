<?php

[$params, $providers] = eQual::announce([
    'description' => "Returns the tenancy data import schema.",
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
        'tenants' => [
            'condo_code', 'type', 'lastname', 'firstname', 'title', 'street',
            'zip', 'city', 'country', 'lang', 'phone_1', 'phone_2', 'mobile_1',
            'email_1', 'email_2', 'iban_1', 'iban_2', 'iban_3', 'date_of_birth',
            'citizen_identification', 'vat_number', 'registration_number'
        ]
    ],
    'normalizers' => [
        'tenants' => [
            'zip'                       => 'string',
            'citizen_identification'    => 'string',
            'registration_number'       => 'string'
        ]
    ]
];

$context->httpResponse()
    ->body($schema)
    ->send();

