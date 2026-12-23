<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace realestate\tenancy;

use identity\Identity;

class Tenant extends Identity {

    /** @deprecated */
    public function getTable() {
        return self::getModelTable();
    }

    public static function getModelTable() {
        // force table name to use distinct tables and ID columns
        return 'realestate_property_tenant';
    }

    public static function getDescription() {
        return "A tenant is a renter of a property lot. There can be multiple cohabitants for the same rental. The cohabitants (adults) are jointly responsible for the rental and the associated charges.";
    }

    public static function getColumns() {

        return [
            'object_class' => [
                'type'              => 'string',
                'description'       => 'Class of the current entity.',
                'help'              => 'This is required in order to display the relational fields accordingly.',
                'default'           => self::class
            ],

            'name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => "Name of the tenant.",
                'relation'          => ['identity_id' => ['name']],
                'readonly'          => true,
                'store'             => true
            ],

            'vat_number' => [
                'type'              => 'string',
                'usage'             => 'text/plain:14{10,14}',
                'description'       => 'Value Added Tax identification number, if any.',
                'visible'           => [ ['has_vat', '=', true], ['type', '<>', 'IN'], ['has_parent', '=', false] ],
                'onupdate'          => 'onupdateVatNumber',
                'unique'            => false
            ],

            'registration_number' => [
                'type'              => 'string',
                'description'       => 'Organization registration number (company number).',
                'visible'           => [ ['type', '<>', 'IN'] ],
                'unique'            => false,
                'dependents'        => ['hash_sha256'],
                'onupdate'          => 'onupdateRegistrationNumber'
            ],

            'citizen_identification' => [
                'type'              => 'string',
                'usage'             => 'text/plain:30',
                'description'       => 'Citizen registration number, if any.',
                'visible'           => [ ['type', '=', 'IN'] ],
                'unique'            => false,
                'dependents'        => ['hash_sha256'],
                'onupdate'          => 'onupdateCitizenIdentification'
            ],

            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the tenancy relates to.",
                'foreign_object'    => 'realestate\property\Condominium',
                'required'          => true
            ],

            'tenancy_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\tenancy\Tenancy',
                'description'       => "The Tenancy the tenant relates to.",
                'domain'            => ['condo_id', '=', 'object.condo_id']
            ],

            'date_to' => [
                'type'              => 'computed',
                'result_type'       => 'date',
                'relation'          => ['tenancy_id' => 'date_to'],
                'store'             => true,
                'instant'           => true,
                'description'       => "Date at which the last owned lot was sold by the owners.",
                'help'              => "If set, targeted owner no longer own any lot in the condominium. But we keep it for consistency and historical purposes.",
            ]

        ];
    }
}
