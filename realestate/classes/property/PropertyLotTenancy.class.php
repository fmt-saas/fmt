<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace realestate\property;

class PropertyLotTenancy extends \equal\orm\Model {

    public static function getModelTable() {
        return 'realestate_ownership_tenancy_rel_property_lot';
    }

    public static function getDescription() {
        return "This entity is meant to be used as a link between Ownerships and PropertyLots in order to be able to keep track of the changes (history) and to map several Property Lots to a same Ownership.";
    }

    public static function getColumns() {

        return [

            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the property lot belongs to.",
                'foreign_object'    => 'realestate\property\Condominium',
                'required'          => true
            ],

            'property_lot_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\property\PropertyLot',
                'description'       => "The Property Lot the tenancy file relates to.",
                'domain'            => [
                    ['condo_id', '=', 'object.condo_id'],
                    ['active_ownership_id', '=', 'object.ownership_id']
                ]
            ],

            'tenancy_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the property lot belongs to.",
                'foreign_object'    => 'realestate\tenancy\Tenancy'
            ],

            'ownership_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'description'       => "The Ownership the tenancy refers to.",
                'foreign_object'    => 'realestate\ownership\Ownership',
                'relation'          => ['tenancy_id' => 'ownership_id'],
                'store'             => true
            ],

            'date_from' => [
                'type'              => 'date',
                'description'       => "The date from which the tenancy owns the property lot.",
                'help'              => "By convention, this date must always be set. If unknown, it should be set to the date of the creation of the ownership (or 1970-01-01 if before)."
            ],

            'date_to' => [
                'type'              => 'date',
                'description'       => "The date from which the tenancy owned the property lot.",
            ]

        ];
    }

    public function getIndexes(): array {
        return [
            ['tenancy_id', 'property_lot_id']
        ];
    }
}
