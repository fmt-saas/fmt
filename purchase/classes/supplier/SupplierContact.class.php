<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace purchase\supplier;

use identity\IdentityContact;

class SupplierContact extends IdentityContact {

    public static function getColumns() {
        return [
            'supplier_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'purchase\supplier\Supplier',
                'description'       => 'Supplier the contact belongs to.',
                'required'          => true
            ]
        ];
    }

}
