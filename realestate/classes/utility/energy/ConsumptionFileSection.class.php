<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace realestate\utility\energy;

use finance\accounting\Account;

class ConsumptionFileSection extends \equal\orm\Model {

    public static function getColumns() {
        return [
            'condo_id' => [
                'type'           => 'many2one',
                'foreign_object' => 'realestate\property\Condominium',
                'description'    => 'Condominium the section belongs to.',
                'required'       => true,
                'readonly'       => true
            ],

            'name' => [
                'type'        => 'alias',
                'alias'       => 'code',
                'description' => 'Alias of the section code.'
            ],

            'code' => [
                'type'        => 'string',
                'usage'       => 'text/plain:30',
                'description' => 'Code identifying the accounting section in the consumption file.',
                'selection'   => [
                    'heating',
                    'heating_and_hot_water',
                    'hot_water',
                    'cold_water'
                ],
                'dependents'  => ['cost_type'],
                'required'    => true
            ],

            'label' => [
                'type'        => 'string',
                'usage'       => 'text/plain:100',
                'description' => 'Custom label communicated to the allocation provider.'
            ],

            'cost_type' => [
                'type'        => 'computed',
                'result_type' => 'string',
                'usage'       => 'text/plain:30',
                'description' => 'Nature of the expense communicated to the allocation provider.',
                'function'    => 'calcCostType',
                'selection'   => [
                    'maintenance',
                    'heating_provision',
                    'miscellaneous',
                    'heating',
                    'electricity',
                    'miscellaneous_management_fees',
                    'water_heating',
                    'hot_water',
                    'miscellaneous_hot_water_fees',
                    'water_softener',
                    'fixed_water_fees',
                    'water_provision',
                    'cold_water',
                    'water_cost_reduction',
                    'cold_water_fees'
                ],
                'store'       => true,
                'readonly'    => true
            ],

            'cost_type_heating' => [
                'type'        => 'string',
                'usage'       => 'text/plain:30',
                'description' => 'Nature of a heating-section expense.',
                'selection'   => [
                    'maintenance',
                    'heating_provision',
                    'miscellaneous',
                    'heating',
                    'electricity',
                    'miscellaneous_management_fees'
                ],
                'visible'     => ['code', '=', 'heating'],
                'dependents'  => ['cost_type']
            ],

            'cost_type_heating_and_hot_water' => [
                'type'        => 'string',
                'usage'       => 'text/plain:30',
                'description' => 'Nature of a combined heating and hot-water expense.',
                'selection'   => ['heating'],
                'default'     => 'heating',
                'visible'     => ['code', '=', 'heating_and_hot_water'],
                'dependents'  => ['cost_type']
            ],

            'cost_type_hot_water' => [
                'type'        => 'string',
                'usage'       => 'text/plain:30',
                'description' => 'Nature of a hot-water-section expense.',
                'selection'   => [
                    'water_heating',
                    'miscellaneous',
                    'hot_water',
                    'miscellaneous_hot_water_fees',
                    'water_softener',
                    'fixed_water_fees',
                    'miscellaneous_management_fees',
                    'water_provision'
                ],
                'visible'     => ['code', '=', 'hot_water'],
                'dependents'  => ['cost_type']
            ],

            'cost_type_cold_water' => [
                'type'        => 'string',
                'usage'       => 'text/plain:30',
                'description' => 'Nature of a cold-water-section expense.',
                'selection'   => [
                    'water_provision',
                    'cold_water',
                    'water_cost_reduction',
                    'miscellaneous',
                    'water_softener',
                    'miscellaneous_management_fees',
                    'cold_water_fees',
                    'fixed_water_fees'
                ],
                'visible'     => ['code', '=', 'cold_water'],
                'dependents'  => ['cost_type']
            ],

            'energy_source' => [
                'type'        => 'string',
                'usage'       => 'text/plain:20',
                'description' => 'Energy source associated with an energy expense.',
                'selection'   => [
                    'gas',
                    'fuel_oil',
                    'electricity',
                    'other'
                ],
                'visible'     => ['cost_type', '=', 'heating']
            ],

            'allocation_method' => [
                'type'        => 'string',
                'usage'       => 'text/plain:30',
                'description' => 'Allocation method requested from the allocation provider.',
                'selection'   => [
                    'default',
                    'consumption',
                    'property_shares'
                ],
                'default'     => 'default'
            ],

            'calculation_method' => [
                'type'        => 'string',
                'usage'       => 'text/plain:20',
                'description' => 'Method used to determine the submitted amount.',
                'selection'   => [
                    'total_amount',
                    'unit_price'
                ],
                'default'     => 'total_amount'
            ],

            'hot_water_share' => [
                'type'        => 'float',
                'usage'       => 'amount/percent',
                'description' => 'Share of the energy cost assigned to hot-water production.',
                'visible'     => [
                    ['code', '=', 'heating_and_hot_water'],
                    ['cost_type', '=', 'heating']
                ]
            ],

            'description' => [
                'type'        => 'string',
                'usage'       => 'text/plain',
                'description' => 'Additional instructions communicated to the allocation provider.'
            ],

            'units' => [
                'type'        => 'string',
                'usage'       => 'text/plain:20',
                'description' => 'Units of the section in the consumption file.',
                'selection'   => [
                    'm3',
                    'l',
                    'hl',
                    'kWh'
                ]
            ],

            'consumption_file_id' => [
                'type'           => 'many2one',
                'foreign_object' => 'realestate\utility\energy\ConsumptionFile',
                'description'    => 'Consumption file the section belongs to.',
                'domain'         => [
                    ['condo_id', '=', 'object.condo_id'],
                    ['condo_id', '<>', null]
                ],
                'ondelete'       => 'cascade',
                'required'       => true
            ],

            'accounting_account_id' => [
                'type'           => 'many2one',
                'foreign_object' => 'finance\accounting\Account',
                'description'    => 'Accounting account associated with the section.',
                'domain'         => [['condo_id', '=', 'object.condo_id'], ['condo_id', '<>', null]],
                'onupdate'       => 'onupdateAccountingAccountId',
                'required'       => true
            ],

            'apportionment_id' => [
                'type'           => 'many2one',
                'foreign_object' => 'realestate\property\Apportionment',
                'description'    => 'Apportionment used to distribute the allocated amount.',
                'domain'         => [['condo_id', '=', 'object.condo_id'], ['condo_id', '<>', null]],
                'required'       => true
            ]

        ];
    }

    public function getUniques(): array {
        return [
            [
                'consumption_file_id',
                'code',
                'cost_type',
                'energy_source',
                'accounting_account_id'
            ]
        ];
    }

    public static function getActions() {
        return array_merge(parent::getActions(), [
            'sync_draft_allocations' => [
                'description' => 'Synchronize draft statement submission lines with this section.',
                'policies'    => [],
                'function'    => 'doSyncDraftAllocations'
            ],
            'remove_draft_allocations' => [
                'description' => 'Remove draft statement submission lines originating from this section.',
                'policies'    => [],
                'function'    => 'doRemoveDraftAllocations'
            ]
        ]);
    }

    public static function onchange($event, $values): array {
        $result = [];

        $cost_type_fields = [
            'heating'              => 'cost_type_heating',
            'heating_and_hot_water' => 'cost_type_heating_and_hot_water',
            'hot_water'            => 'cost_type_hot_water',
            'cold_water'           => 'cost_type_cold_water'
        ];
        if(count(array_intersect(array_keys($event), array_merge(['code'], array_values($cost_type_fields))))) {
            $section_values = array_merge($values, $event);
            $code = $section_values['code'] ?? null;
            $cost_type_field = $cost_type_fields[$code] ?? null;
            $cost_type = $cost_type_field ? ($section_values[$cost_type_field] ?? null) : null;
            $result['cost_type'] = $cost_type;

            if(array_key_exists('code', $event)) {
                $columns = self::getColumns();
                $result['cost_type'] = [
                    'value'     => $cost_type,
                    'selection' => $cost_type_field ? ($columns[$cost_type_field]['selection'] ?? []) : []
                ];
            }

            if($cost_type !== 'heating') {
                $result['energy_source'] = null;
            }
        }

        if(array_key_exists('accounting_account_id', $values)) {
            $account_id = is_array($values['accounting_account_id'])
                ? ($values['accounting_account_id']['id'] ?? null)
                : $values['accounting_account_id'];

            if(!$account_id) {
                return $result;
            }

            $account = Account::id($account_id)
                ->read(['apportionment_id' => ['id', 'name']])
                ->first();

            if($account && $account['apportionment_id']) {
                $result['apportionment_id'] = [
                    'id'   => $account['apportionment_id']['id'],
                    'name' => $account['apportionment_id']['name']
                ];
            }
        }

        return $result;
    }

    protected static function calcCostType($self): array {
        $result = [];
        $cost_type_fields = [
            'heating'               => 'cost_type_heating',
            'heating_and_hot_water' => 'cost_type_heating_and_hot_water',
            'hot_water'             => 'cost_type_hot_water',
            'cold_water'            => 'cost_type_cold_water'
        ];

        $self->read(array_merge(['code'], array_values($cost_type_fields)));
        foreach($self as $id => $section) {
            $cost_type_field = $cost_type_fields[$section['code']] ?? null;
            $result[$id] = $cost_type_field ? ($section[$cost_type_field] ?? null) : null;
        }

        return $result;
    }

    protected static function onafterinstantiate($self) {
        $self->do('sync_draft_allocations');
    }

    protected static function onupdateAccountingAccountId($self) {
        $self->read(['accounting_account_id' => ['apportionment_id']]);

        foreach($self as $id => $section) {
            if(!$section['accounting_account_id'] || !$section['accounting_account_id']['apportionment_id']) {
                continue;
            }

            self::id($id)->update([
                'apportionment_id' => $section['accounting_account_id']['apportionment_id']
            ]);
        }
    }

    protected static function onbeforeupdate($self, $values) {

        if(!array_key_exists('consumption_file_id', $values)) {
            return;
        }

        $new_consumption_file_id = $values['consumption_file_id'] ?? null;
        $self->read(['consumption_file_id']);
        foreach($self as $id => $section) {
            if($section['consumption_file_id'] !== $new_consumption_file_id) {
                self::id($id)->do('remove_draft_allocations');
            }
        }
    }

    protected static function onafterupdate($self) {
        $self->do('sync_draft_allocations');
    }

    protected static function onbeforedelete($self) {
        $self->do('remove_draft_allocations');
    }

    protected static function doSyncDraftAllocations($self) {
        $self->read(['consumption_file_id']);
        foreach($self as $section_id => $section) {
            if(!$section['consumption_file_id']) {
                continue;
            }

            $statement_ids = ConsumptionStatement::search([
                    ['consumption_file_id', '=', $section['consumption_file_id']],
                    ['status', '=', 'draft']
                ])
                ->ids();

            if(count($statement_ids)) {
                ConsumptionStatement::ids($statement_ids)->do('sync_submission_lines');
            }
        }
    }

    protected static function doRemoveDraftAllocations($self) {
        $self->read(['consumption_file_id']);
        foreach($self as $section_id => $section) {
            $statement_ids = ConsumptionStatement::search([
                    ['consumption_file_id', '=', $section['consumption_file_id']],
                    ['status', '=', 'draft']
                ])
                ->ids();

            if(!count($statement_ids)) {
                continue;
            }

            ConsumptionStatementSubmissionLine::search([
                    ['consumption_statement_id', 'in', $statement_ids],
                    ['consumption_file_section_id', '=', $section_id]
                ])
                ->delete(true);
        }
    }

}
