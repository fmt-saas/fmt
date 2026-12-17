<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace realestate\property;

class Tenancy extends \equal\orm\Model {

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

            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the tenancy relates to.",
                'foreign_object'    => 'realestate\property\Condominium',
                'required'          => true
            ],

            'property_lot_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\property\PropertyLot',
                'description'       => "The Property Lot the tenancy relates to.",
            ],

            'property_lots_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\property\PropertyLot',
                'foreign_field'     => 'active_tenancy_id',
                'description'       => 'Property lots that are currently assigned to this tenancy.',
                'domain'            => ['condo_id', '=', 'object.condo_id']
            ],

            'tenants_ids' => [
                'type'              => 'one2many',
                'description'       => "The identity of the person holding the tenant.",
                'foreign_object'    => 'realestate\property\Tenant',
                'foreign_field'     => 'tenancy_id',
                'domain'            => [
                    ['condo_id', '=', 'object.condo_id'],
                    ['property_lot_id', '=', 'object.property_lot_id']
                ]
            ],

            'date_from' => [
                'type'              => 'date',
                'description'       => "The date from which the tenancy is valid.",
                'required'          => true
            ],

            'date_to' => [
                'type'              => 'date',
                'description'       => "The date from which the tenancy is valid.",
            ],

            'prev_tenancy_id' => [
                'type'              => 'many2one',
                'description'       => "The previous tenancy.",
                'foreign_object'    => 'realestate\property\Tenancy'
            ],

            'next_tenancy_id' => [
                'type'              => 'many2one',
                'description'       => "The next tenancy.",
                'foreign_object'    => 'realestate\property\Tenancy'
            ]

        ];
    }

    public function getIndexes(): array {
        return [
            ['condo_id']
        ];
    }

    protected static function calcName($self) {
        $result = [];
        $self->read(['tenants_ids' => ['name']]);
        foreach($self as $id => $tenancy) {
            $names = [];
            foreach($tenancy['tenants_ids'] as $tenant_id => $tenant) {
                $names[] = $tenant['name'];
            }
            $name = implode(', ', $names);
            if(strlen($name) > 128) {
                $name = substr($name, 0, 128) . '...';
            }
            if(strlen($name) > 0) {
                $result[$id] = $name;
            }
        }
        return $result;
    }
}
