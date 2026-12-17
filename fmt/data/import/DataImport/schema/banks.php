<?php

[$params, $providers] = eQual::announce([
    'description' => "Returns the banks data import schema.",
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
        'bank' => [
            'legal_name', 'short_name', 'street', 'zip', 'city', 'country',
            'phone_1', 'phone_2', 'email_1', 'email_2', 'website',
            'vat_number', 'registration_number', 'bic'
        ]
    ],
    'normalizers' => [
        'bank' => [
            'zip'                       => 'string',
            'registration_number'       => 'string'
        ]
    ]
];

$context->httpResponse()
    ->body($schema)
    ->send();

