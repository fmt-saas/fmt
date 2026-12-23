<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace purchase\supplier;

use equal\orm\traits\HasOwnTable;
use identity\IdentityContact;

class SuppliershipContact extends IdentityContact {

    use HasOwnTable;

    public static function getColumns() {
        return [
            'owner_identity_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'identity\Identity',
                'description'       => 'Identity the contact belongs to.',
                'help'              => 'This value is irrelevant for suppliership contacts.',
                'visible'           => false
            ],

            'suppliership_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'purchase\supplier\Suppliership',
                'description'       => 'Suppliership the contact belongs to.',
                'required'          => true
            ],

            'supplier_contact_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'purchase\supplier\SupplierContact',
                'description'       => 'Supplier contact from which this contact was imported.',
                'readonly'          => true,
                'ondelete'          => 'null'
            ]
        ];
    }

    public function getUniques(): array {
        return [
            ['suppliership_id', 'supplier_contact_id']
        ];
    }

}
