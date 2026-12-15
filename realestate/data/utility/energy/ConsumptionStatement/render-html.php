<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use identity\Organisation;
use identity\User;
use realestate\utility\energy\ConsumptionStatement;
use Twig\Environment as TwigEnvironment;
use Twig\Loader\FilesystemLoader as TwigFilesystemLoader;

[$params, $providers] = eQual::announce([
    'description' => 'Render the allocation-provider information for a consumption statement.',
    'params'      => [
        'id' => [
            'description'    => 'Identifier of the consumption statement to render.',
            'type'           => 'many2one',
            'foreign_object' => 'realestate\utility\energy\ConsumptionStatement',
            'required'       => true
        ]
    ],
    'access'      => [
        'visibility' => 'protected'
    ],
    'response'    => [
        'content-type'  => 'text/html',
        'charset'       => 'utf-8',
        'accept-origin' => '*'
    ],
    'providers'   => ['context', 'auth']
]);

/** @var \equal\php\Context $context */
$context = $providers['context'];
/** @var \equal\auth\AuthenticationManager $auth */
$auth = $providers['auth'];

$consumptionStatement = ConsumptionStatement::id($params['id'])
    ->read([
        'date_from',
        'date_to',
        'has_collective_heating',
        'has_collective_hot_water',
        'fixed_share_heating',
        'fixed_share_hot_water',
        'fixed_share_cold_water',
        'has_deduct_advances',
        'hot_water_cost_method',
        'hot_water_unit_price',
        'hot_water_unit',
        'submission_description',
        'consumption_file_id' => [
            'id',
            'code',
            'description'
        ],
        'consumption_statement_submission_lines_ids' => [
            'label',
            'consumption_type',
            'cost_type',
            'energy_source',
            'allocation_method',
            'hot_water_share',
            'description',
            'calculation_method',
            'amount',
            'quantity',
            'units',
            'unit_price'
        ]
    ])
    ->first();

if(!$consumptionStatement) {
    throw new Exception('unknown_consumption_statement', EQ_ERROR_UNKNOWN_OBJECT);
}

$user = User::id($auth->userId())
    ->read(['name'])
    ->first();

$organisation = Organisation::id(1)
    ->read(['name'])
    ->first();

$loader = new TwigFilesystemLoader([
    EQ_BASEDIR . '/packages/realestate/views/utility/energy'
]);
$twig = new TwigEnvironment($loader);

try {
    $template = $twig->load('ConsumptionStatement.allocation-provider-information.html.twig');
    $html = $template->render([
        'consumption_statement' => $consumptionStatement,
        'consumption_file'      => $consumptionStatement['consumption_file_id'],
        'percent_factor'        => 100,
        'sender_name'           => $user['name'] ?? '',
        'sender_company'        => $organisation['name'] ?? ''
    ]);
}
catch(Throwable $throwable) {
    trigger_error(
        'APP::Unable to render consumption statement allocation-provider information: ' . $throwable->getMessage(),
        EQ_REPORT_ERROR
    );
    throw new Exception('template_rendering_failed', EQ_ERROR_INVALID_CONFIG);
}

$context->httpResponse()
    ->body($html)
    ->send();
