<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace realestate\tenancy;

class Tenancy extends \equal\orm\Model {

    public static function getModelTable() {
        return 'realestate_property_tenancy';
    }

    public static function getColumns() {

        return [

            'name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => "Name representing the tenancy (one or more persons).",
                'function'          => 'calcName',
                'readonly'          => true,
                'store'             => true
            ],

            'code' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'function'          => 'calcTenancyCode',
                'store'             => true,
                'description'       => "Code of the ownership.",
                'help'              => "Code is assigned automatically and cannot be changed, and is intended to internal use.",
                'readonly'          => true
            ],

            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the tenancy relates to.",
                'foreign_object'    => 'realestate\property\Condominium',
                'required'          => true
            ],

            'ownership_id' => [
                'type'              => 'many2one',
                'description'       => "The Ownership the tenancy refers to.",
                'foreign_object'    => 'realestate\ownership\Ownership',
                'required'          => true,
                'domain'            => [
                    ['condo_id', '=', 'object.condo_id'],
                    ['date_to', '=', null]
                ]
            ],

            'property_lots_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\property\PropertyLot',
                'foreign_field'     => 'active_tenancy_id',
                'description'       => 'Property lots that are currently assigned to this tenancy.',
                'domain'            => ['condo_id', '=', 'object.condo_id']
            ],

            'property_lot_tenancies_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\property\PropertyLotTenancy',
                'foreign_field'     => 'tenancy_id',
                'description'       => 'Links of property lots currently assigned to this ownership.',
                'domain'            => [
                    ['condo_id', '=', 'object.condo_id'],
                    ['date_from', '=', 'object.date_from']
                ]
            ],

            'tenants_ids' => [
                'type'              => 'one2many',
                'description'       => "The identity of the person holding the tenant.",
                'foreign_object'    => 'realestate\tenancy\Tenant',
                'foreign_field'     => 'tenancy_id',
                'dependents'        => ['name'],
                'domain'            => [
                    ['condo_id', '=', 'object.condo_id']
                ]
            ],

            'date_from' => [
                'type'              => 'date',
                'description'       => 'The date from which the tenancy is valid.',
                'help'              => "Unlike Ownership, a tenancy cannot be updated with different lots. It is fixed for a given tenant and set of lots.",
                'required'          => true
            ],

            'date_to' => [
                'type'              => 'date',
                'description'       => 'The date from which the tenancy is valid.',
                'help'              => "Unlike Ownership, a tenancy cannot be updated with different lots. It is fixed for a given tenant and set of lots.",
            ],

            'status' => [
                'type'              => 'string',
                'description'       => 'Current status of the Tenancy.',
                'selection'         => [
                    'pending',
                    'validated'
                ],
                'default'           => 'pending'
            ]

        ];
    }

    public function getIndexes(): array {
        return [
            ['condo_id']
        ];
    }

    public static function getActions() {
        return array_merge(parent::getActions(), [
            'refresh_name' => [
                'description' => 'Recompute and store the tenancy name.',
                'policies'    => [],
                'function'    => 'doRefreshName'
            ]
        ]);
    }

    protected static function doRefreshName($self) {
        $self
            ->update(['name' => null])
            ->read(['name']);
    }

    public static function getWorkflow() {
        return [
            'pending' => [
                'description' => 'Tenancy being completed, waiting to be validated.',
                'icon'        => 'edit',
                'transitions' => [
                    'validate' => [
                        'description' => 'Update the Tenancy to `validated`.',
                        'policies'    => [/* #todo */],
                        'onafter'     => 'onafterValidate',
                        'status'      => 'validated'
                    ]
                ]
            ],
            'validated' => [
                'description' => 'Validated Tenancy, ready to be used.',
                'icon'        => 'done',
                'transitions' => [
                    'revert' => [
                        'description' => 'Revert to `pending` to allow changes.',
                        'policies'    => [/* #todo */],
                        'status'      => 'pending'
                    ]
                ]
            ]
        ];
    }

    protected static function onafterValidate($self) {
        $self->do('refresh_name');
    }

    protected static function calcName($self) {
        $result = [];
        $self->read(['state', 'code', 'tenants_ids' => ['name']]);
        foreach($self as $id => $tenancy) {
            if($tenancy['state'] === 'draft') {
                continue;
            }
            $names = [];
            foreach($tenancy['tenants_ids'] as $tenant_id => $tenant) {
                $names[] = $tenant['name'];
            }
            $name = implode(', ', $names);
            if(strlen($name) > 128) {
                $name = substr($name, 0, 128) . '...';
            }
            $result[$id] = $tenancy['code'];
            if(strlen($name) > 0) {
                $result[$id] .= ' - ' . $name;
            }
        }
        return $result;
    }

    protected static function calcTenancyCode($self, $orm) {
        $result = [];
        $self->read(['state', 'condo_id']);
        foreach($self as $id => $tenancy) {
            if($tenancy['state'] != 'instance') {
                continue;
            }

            if(!$tenancy['condo_id']) {
                continue;
            }

            $tenancies_ids = $orm->search(self::class, [
                ['condo_id', '=', $tenancy['condo_id']],
                ['id', '<>', $id]
            ]);

            if(is_array($tenancies_ids)) {
                $result[$id] = sprintf('%05d', count($tenancies_ids) + 1);
            }
        }
        return $result;
    }
}
