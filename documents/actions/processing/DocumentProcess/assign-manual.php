<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use documents\processing\DocumentProcess;
use realestate\property\Condominium;

[$params, $providers] = eQual::announce([
    'description' => 'Manually assign a target object to a document process using a contextual search.',
    'params'      => [
        'id' => [
            'type'           => 'many2one',
            'foreign_object' => 'documents\processing\DocumentProcess',
            'description'    => 'Document process to assign manually.',
            'required'       => true
        ],
        'search_target' => [
            'type'        => 'string',
            'description' => 'Type of object to search and assign.',
            'selection'   => [
                'condo' => 'Condominium'
            ],
            'default'     => 'condo',
            'required'    => true
        ],
        'condo_search_mode' => [
            'type'        => 'string',
            'description' => 'Condominium field used to narrow the search.',
            'selection'   => [
                'name'                => 'Name',
                'address'             => 'Address',
                'code'                => 'Code',
                'registration_number' => 'Registration number'
            ],
            'default'     => 'name',
            'visible'     => ['search_target', '=', 'condo'],
            'required'    => true
        ],
        'condo_search_clue' => [
            'type'        => 'string',
            'description' => 'Value used to filter the condominium candidates. SQL wildcards can be used.',
            'visible'     => [
                ['search_target', '=', 'condo'],
                ['condo_search_mode', 'in', ['name', 'address', 'code', 'registration_number']]
            ],
            'required'    => true
        ],
        'condo_search_name_condo_id' => [
            'type'           => 'many2one',
            'foreign_object' => 'realestate\property\Condominium',
            'description'    => 'Condominium matching the provided name.',
            'domain'         => ['name', 'ilike', 'object.condo_search_clue'],
            'visible'        => [
                ['search_target', '=', 'condo'],
                ['condo_search_mode', '=', 'name']
            ]
        ],
        'condo_search_address_condo_id' => [
            'type'           => 'many2one',
            'foreign_object' => 'realestate\property\Condominium',
            'description'    => 'Condominium matching the provided address.',
            'domain'         => [
                [['address_street', 'ilike', 'object.condo_search_clue']],
                [['address_city', 'ilike', 'object.condo_search_clue']]
            ],
            'visible'        => [
                ['search_target', '=', 'condo'],
                ['condo_search_mode', '=', 'address']
            ]
        ],
        'condo_search_code_condo_id' => [
            'type'           => 'many2one',
            'foreign_object' => 'realestate\property\Condominium',
            'description'    => 'Condominium matching the provided code.',
            'domain'         => ['code', 'ilike', 'object.condo_search_clue'],
            'visible'        => [
                ['search_target', '=', 'condo'],
                ['condo_search_mode', '=', 'code']
            ]
        ],
        'condo_search_registration_number_condo_id' => [
            'type'           => 'many2one',
            'foreign_object' => 'realestate\property\Condominium',
            'description'    => 'Condominium matching the provided registration number.',
            'domain'         => ['registration_number', 'ilike', 'object.condo_search_clue'],
            'visible'        => [
                ['search_target', '=', 'condo'],
                ['condo_search_mode', '=', 'registration_number']
            ]
        ]
    ],
    'response'    => [
        'content-type'  => 'application/json',
        'charset'       => 'utf-8',
        'accept-origin' => '*'
    ],
    'providers'   => ['context']
]);

/**
 * @var \equal\php\Context $context
 */
['context' => $context] = $providers;

$documentProcess = DocumentProcess::id($params['id'])
    ->read(['status', 'condo_id'])
    ->first();

if(!$documentProcess) {
    throw new Exception('unknown_document_process', EQ_ERROR_UNKNOWN_OBJECT);
}

if(!in_array($documentProcess['status'], ['created', 'assigned'], true)) {
    throw new Exception('manual_assignment_not_allowed', EQ_ERROR_INVALID_PARAM);
}

if($documentProcess['condo_id']) {
    throw new Exception('condominium_already_assigned', EQ_ERROR_INVALID_PARAM);
}

if($params['search_target'] !== 'condo') {
    throw new Exception('invalid_manual_assignment_target', EQ_ERROR_INVALID_PARAM);
}

$map_condo_param_by_search_mode = [
    'name'                => 'condo_search_name_condo_id',
    'address'             => 'condo_search_address_condo_id',
    'code'                => 'condo_search_code_condo_id',
    'registration_number' => 'condo_search_registration_number_condo_id'
];

$search_mode = $params['condo_search_mode'];
if(!isset($map_condo_param_by_search_mode[$search_mode])) {
    throw new Exception('invalid_condominium_search_mode', EQ_ERROR_INVALID_PARAM);
}

$condo_param = $map_condo_param_by_search_mode[$search_mode];
$condo_id = $params[$condo_param] ?? null;
if(!$condo_id) {
    throw new Exception('missing_condominium_selection', EQ_ERROR_INVALID_PARAM);
}

$search_clue = trim($params['condo_search_clue']);
if($search_clue === '') {
    throw new Exception('missing_condominium_search_clue', EQ_ERROR_INVALID_PARAM);
}

$map_search_domains = [
    'name' => [
        [['id', '=', $condo_id], ['name', 'ilike', $search_clue]]
    ],
    'address' => [
        [['id', '=', $condo_id], ['address_street', 'ilike', $search_clue]],
        [['id', '=', $condo_id], ['address_city', 'ilike', $search_clue]]
    ],
    'code' => [
        [['id', '=', $condo_id], ['code', 'ilike', $search_clue]]
    ],
    'registration_number' => [
        [['id', '=', $condo_id], ['registration_number', 'ilike', $search_clue]]
    ]
];

$condominium = Condominium::search($map_search_domains[$search_mode])
    ->read(['id'])
    ->first();

if(!$condominium) {
    throw new Exception('invalid_condominium_selection', EQ_ERROR_INVALID_PARAM);
}

DocumentProcess::id($params['id'])
    ->update(['condo_id' => $condo_id]);

$context->httpResponse()
    ->status(204)
    ->send();
