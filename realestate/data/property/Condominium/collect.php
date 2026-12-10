<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use equal\orm\Domain;
use equal\orm\DomainCondition;
use finance\bank\CondominiumBankAccount;

[$params, $providers] = eQual::announce([
    'description'   => 'Advanced search for condominiums by name, address, bank account or registration number.',
    'extends'       => 'core_model_collect',
    'params'        => [
        'entity' => [
            'type'        => 'string',
            'description' => 'Full name of the entity to collect.',
            'default'     => 'realestate\property\Condominium'
        ],
        'domain' => [
            'type'        => 'array',
            'description' => 'Criteria that results have to match.',
            'default'     => []
        ],
        'name' => [
            'type'        => 'string',
            'description' => 'Full or partial name of the condominium.'
        ],
        'address' => [
            'type'        => 'string',
            'description' => 'Full or partial street, postal code or city of the condominium.'
        ],
        'bank_account_iban' => [
            'type'        => 'string',
            'description' => 'Full or partial IBAN of a bank account linked to the condominium.'
        ],
        'registration_number' => [
            'type'        => 'string',
            'description' => 'Full or partial company registration number of the condominium.'
        ]
    ],
    'response'      => [
        'content-type'  => 'application/json',
        'charset'       => 'utf-8',
        'accept-origin' => '*'
    ],
    'providers'     => ['context']
]);

/** @var \equal\php\Context $context */
$context = $providers['context'];

$domain = new Domain($params['domain']);

$name = trim($params['name'] ?? '');
if($name !== '') {
    $domain->addCondition(new DomainCondition('name', 'ilike', "%{$name}%"));
}

$address = trim($params['address'] ?? '');
if($address !== '') {
    $domain->merge(new Domain([
        [['address_street', 'ilike', "%{$address}%"]],
        [['address_zip', 'ilike', "%{$address}%"]],
        [['address_city', 'ilike', "%{$address}%"]]
    ]));
}

$registration_number = preg_replace('/[^0-9]/', '', $params['registration_number'] ?? '');
if($registration_number !== '') {
    $domain->addCondition(new DomainCondition('registration_number', 'ilike', "%{$registration_number}%"));
}

$bank_account_iban = preg_replace('/[^A-Z0-9]/i', '', $params['bank_account_iban'] ?? '');
if($bank_account_iban !== '') {
    $condominiums_ids = [];
    $bank_accounts = CondominiumBankAccount::search([
            ['condo_id', '<>', null],
            ['bank_account_iban', 'ilike', "%{$bank_account_iban}%"]
        ])
        ->read(['condo_id']);

    foreach($bank_accounts as $bank_account) {
        $condominiums_ids[$bank_account['condo_id']] = true;
    }

    $domain->addCondition(new DomainCondition('id', 'in', array_keys($condominiums_ids)));
}

$params['domain'] = $domain->toArray();
$result = eQual::run('get', 'model_collect', $params, true);

$context->httpResponse()
    ->body($result)
    ->send();
