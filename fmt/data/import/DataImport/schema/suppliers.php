<?php

[$params, $providers] = eQual::announce([
    'description' => "Returns the suppliers data import schema.",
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
        'suppliers' => [
            'legal_name', 'short_name', 'street', 'zip', 'city', 'country',
            'phone_1', 'phone_2', 'mobile_1', 'email_1', 'email_2',
            'iban_1', 'iban_2', 'iban_3', 'vat_number', 'registration_number'
        ]
    ],
    'normalizers' => [
        'suppliers' => [
            'zip'                       => 'string',
            'registration_number'       => 'string'
        ]
    ]
];

$context->httpResponse()
    ->body($schema)
    ->send();

