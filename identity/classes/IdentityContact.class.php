<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace identity;

use equal\orm\Model;

class IdentityContact extends Model {

    public static function getColumns() {
        return [
            'name' => [
                'type'              => 'string',
                'description'       => 'Name of the contact.',
                'required'          => true
            ],

            'is_primary' => [
                'type'              => 'boolean',
                'description'       => 'Whether this is a primary contact for the identity.',
                'default'           => false
            ],

            'email' => [
                'type'              => 'string',
                'usage'             => 'email',
                'description'       => 'Email address of the contact.'
            ],

            'email_alt' => [
                'type'              => 'string',
                'usage'             => 'email',
                'description'       => 'Alternative email address of the contact.'
            ],

            'phone' => [
                'type'              => 'string',
                'usage'             => 'phone',
                'description'       => 'Phone number of the contact.'
            ],

            'phone_alt' => [
                'type'              => 'string',
                'usage'             => 'phone',
                'description'       => 'Alternative phone number of the contact.'
            ],

            'type' => [
                'type'              => 'string',
                'description'       => 'Role of the contact for the identity.',
                'selection'         => [
                    'general',
                    'commercial',
                    'accounting',
                    'technical',
                    'customer_support'
                ],
                'default'           => 'general'
            ],

            'owner_identity_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'identity\Identity',
                'description'       => 'Identity the contact belongs to.',
                'required'          => true
            ]
        ];
    }

}
