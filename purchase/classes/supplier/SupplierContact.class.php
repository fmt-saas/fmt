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

    public static function getActions() {
        return array_merge(parent::getActions(), [
            'sync_suppliership_contacts' => [
                'description'   => 'Synchronize shared fields on linked suppliership contacts.',
                'policies'      => [],
                'function'      => 'doSyncSuppliershipContacts'
            ]
        ]);
    }

    public static function onafterupdate($self, $values) {
        $self->do('sync_suppliership_contacts');
    }

    protected static function doSyncSuppliershipContacts($self) {
        $fields = ['name', 'email', 'email_alt', 'phone', 'phone_alt', 'type'];
        $self->read($fields);
        foreach($self as $id => $contact) {
            $updates = [];
            foreach($fields as $field) {
                $updates[$field] = $contact[$field];
            }

            // Include drafts and archived contacts, and preserve their current state.
            SuppliershipContact::search([
                    ['supplier_contact_id', '=', $id],
                    ['state', 'in', ['draft', 'instance', 'archive']]
                ])
                ->write($updates);
        }
    }

}
