<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use identity\Organisation;
use identity\User;
use realestate\property\OwnershipTransfer;
use realestate\property\PropertyLot;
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
        'condo_id',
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
            'consumption_file_lots_ids' => [
                'property_lot_id',
                'property_lot_extref'
            ]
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

$consumptionFile = $consumptionStatement['consumption_file_id'];

$consumptionTypeLabels = [
    'heating'               => 'Chauffage',
    'heating_and_hot_water' => 'Chauffage et eau chaude',
    'hot_water'             => 'Eau chaude',
    'cold_water'            => 'Eau froide'
];
$costTypeLabels = [
    'maintenance'                       => 'Entretien',
    'heating_provision'                 => 'Provision de chauffage',
    'miscellaneous'                     => 'Frais divers',
    'heating'                           => 'Chauffage',
    'electricity'                       => 'Électricité',
    'miscellaneous_management_fees'     => 'Frais de gestion divers',
    'water_heating'                     => "Réchauffement de l'eau",
    'hot_water'                         => 'Eau chaude',
    'miscellaneous_hot_water_fees'      => "Frais divers d'eau chaude",
    'water_softener'                    => "Adoucisseur d'eau",
    'fixed_water_fees'                  => "Frais fixes d'eau",
    'water_provision'                   => "Provision d'eau",
    'cold_water'                        => 'Eau froide',
    'water_cost_reduction'              => "Réduction sur les frais d'eau",
    'cold_water_fees'                   => "Frais d'eau froide"
];
$energySourceLabels = [
    'gas'         => 'Gaz',
    'fuel_oil'    => 'Mazout',
    'electricity' => 'Électricité',
    'other'       => 'Autre énergie'
];
$unitLabels = [
    'm3'  => 'm³',
    'hl'  => 'HL',
    'l'   => 'L',
    'kWh' => 'kWh'
];
$allocationMethodLabels = [
    'consumption'     => 'Selon les consommations',
    'property_shares' => 'Selon les quotes-parts de propriété'
];

$hasColdWater = false;
$submissionLines = [];
foreach($consumptionStatement['consumption_statement_submission_lines_ids'] as $submissionLine) {
    $consumptionType = $submissionLine['consumption_type'];
    $costType = $submissionLine['cost_type'];
    $unit = $submissionLine['units'];

    $hasColdWater = $hasColdWater || $consumptionType === 'cold_water';

    $label = $submissionLine['label'] ?? '';
    if(!$label) {
        $label = $costType === 'heating'
            ? ($energySourceLabels[$submissionLine['energy_source']] ?? 'Énergie')
            : ($costTypeLabels[$costType] ?? 'Frais divers');
    }

    $hotWaterSharePercent = null;
    if(
        $consumptionStatement['has_collective_hot_water']
        && $consumptionStatement['hot_water_cost_method'] === 'energy_share'
        && $costType === 'heating'
        && $consumptionType === 'heating_and_hot_water'
        && $submissionLine['hot_water_share'] !== null
    ) {
        $hotWaterSharePercent = $submissionLine['hot_water_share'] * 100;
    }

    $submissionLines[] = [
        'label'                   => $label,
        'category_label'          => $consumptionTypeLabels[$consumptionType] ?? '',
        'unit_label'              => $unitLabels[$unit] ?? $unit,
        'calculation_method'      => $submissionLine['calculation_method'],
        'amount'                  => $submissionLine['amount'],
        'quantity'                => $submissionLine['quantity'],
        'unit_price'              => $submissionLine['unit_price'],
        'allocation_method_label' => $allocationMethodLabels[$submissionLine['allocation_method']] ?? '',
        'hot_water_share_percent' => $hotWaterSharePercent,
        'description'             => $submissionLine['description'] ?? ''
    ];
}

$allocationRules = [];
if($consumptionStatement['has_collective_heating']) {
    $fixedShare = $consumptionStatement['fixed_share_heating'] * 100;
    $allocationRules[] = [
        'label'          => 'Chauffage',
        'fixed_share'    => $fixedShare,
        'variable_share' => 100 - $fixedShare
    ];
}
if($consumptionStatement['has_collective_hot_water']) {
    $fixedShare = $consumptionStatement['fixed_share_hot_water'] * 100;
    $allocationRules[] = [
        'label'          => 'Eau chaude',
        'fixed_share'    => $fixedShare,
        'variable_share' => 100 - $fixedShare
    ];
}
if($hasColdWater) {
    $fixedShare = $consumptionStatement['fixed_share_cold_water'] * 100;
    $allocationRules[] = [
        'label'          => 'Eau froide',
        'fixed_share'    => $fixedShare,
        'variable_share' => 100 - $fixedShare
    ];
}

// Pour les lots concernés par ConsumptionFileLot, on regarde si des lots sont concernés par des changements
$map_property_lots_ids = [];

foreach($consumptionFile['consumption_file_lots_ids'] ?? [] as $consumptionFileLot) {
    if(!$consumptionFileLot['property_lot_id']) {
        continue;
    }
    $map_property_lots_ids[$consumptionFileLot['property_lot_id']] = [
        'extref' => $consumptionFileLot['property_lot_extref']
    ];
}

$propertyLots = PropertyLot::ids(array_keys($map_property_lots_ids))
    ->read([
        'name',
        'property_lot_ownerships_ids' => [
            'date_from',
            'date_to',
            'ownership_id' => [
                'name',
                'owners_ids' => ['name', 'address', 'display_email', 'phone', 'phone_alt', 'mobile']
            ]
        ],
        'property_lot_tenancies_ids' => [
            'date_from',
            'date_to',
            'name',
            'tenants_ids' => ['name', 'address', 'display_email', 'phone', 'phone_alt', 'mobile']
        ]
    ]);

$map_property_lot_ownership_transfers = [];
$map_property_lot_tenancy_transfers = [];

$formatContactDetails = static function($contacts) {
    $result = [];

    foreach($contacts ?? [] as $contact) {
        $phones = array_values(array_unique(array_filter([
            $contact['phone'] ?? null,
            $contact['phone_alt'] ?? null,
            $contact['mobile'] ?? null
        ])));
        $details = array_filter([
            $contact['name'] ?? null,
            $contact['address'] ?? null,
            $contact['display_email'] ?? null,
            implode(' / ', $phones)
        ]);

        if(count($details)) {
            $result[] = implode(' — ', $details);
        }
    }

    return $result;
};

foreach($propertyLots as $property_lot_id => $propertyLot) {
    $map_property_lots_ids[$property_lot_id]['name'] = $propertyLot['name'];

    foreach($propertyLot['property_lot_ownerships_ids'] ?? [] as $propertyLotOwnership) {
        if($propertyLotOwnership['date_from'] >= $consumptionStatement['date_from']
            && $propertyLotOwnership['date_from'] <= $consumptionStatement['date_to']
        ) {
            $ownership = $propertyLotOwnership['ownership_id'];
            $map_property_lot_ownership_transfers[$property_lot_id] = [
                'name'     => $ownership['name'],
                'date'     => $propertyLotOwnership['date_from'],
                'contacts' => $formatContactDetails($ownership['owners_ids'] ?? [])
            ];
        }
    }

    foreach($propertyLot['property_lot_tenancies_ids'] ?? [] as $propertyLotTenancy) {
        if($propertyLotTenancy['date_from'] >= $consumptionStatement['date_from']
            && $propertyLotTenancy['date_from'] <= $consumptionStatement['date_to']
        ) {
            $ownershipName = '';
            foreach($propertyLot['property_lot_ownerships_ids'] ?? [] as $propertyLotOwnership) {
                if($propertyLotOwnership['date_from'] > $propertyLotTenancy['date_from']) {
                    continue;
                }
                if($propertyLotOwnership['date_to']
                    && $propertyLotOwnership['date_to'] < $propertyLotTenancy['date_from']
                ) {
                    continue;
                }

                $ownershipName = $propertyLotOwnership['ownership_id']['name'];
                break;
            }

            $map_property_lot_tenancy_transfers[$property_lot_id] = [
                'name'           => $propertyLotTenancy['name'],
                'date'           => $propertyLotTenancy['date_from'],
                'ownership_name' => $ownershipName,
                'contacts'       => $formatContactDetails($propertyLotTenancy['tenants_ids'] ?? [])
            ];
        }
    }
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
        'allocation_rules'      => $allocationRules,
        'submission_lines'      => $submissionLines,
        'property_lots'         => $map_property_lots_ids,
        'ownership_transfers'   => $map_property_lot_ownership_transfers,
        'tenancy_transfers'     => $map_property_lot_tenancy_transfers,
        'hot_water_unit_label'  => $unitLabels[$consumptionStatement['hot_water_unit']]
            ?? $consumptionStatement['hot_water_unit'],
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
