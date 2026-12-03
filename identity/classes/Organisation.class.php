<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

namespace identity;

use realestate\management\ManagingAgent;

class Organisation extends Identity {

    /** @deprecated */
    public function getTable() {
        return self::getModelTable();
    }

    public static function getModelTable() {
        return 'identity_organisation';
    }

    public static function getName() {
        return 'Organisation';
    }

    public static function getDescription() {
        return 'Organizations are the legal entities to which the ERP is dedicated. By convention, the main Organization uses ID 1.';
    }

    public static function getColumns() {
        return [

            'object_class' => [
                'type'              => 'string',
                'description'       => 'Class of the current entity .',
                'help'              => 'This is required in order to display the relational fields accordingly.',
                'default'           => 'identity\Organisation'
            ],

            'name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'function'          => 'calcName',
                'store'             => true,
                'instant'           => true,
                'description'       => 'The display name of the identity.',
                'help'              => "The display name is a computed field that returns a concatenated string containing either the firstname+lastname, or the legal name of the Identity, based on the kind of Identity.\n
                    For instance, 'name', for a company with \"My Company\" as legal_name will return \"My Company\". \n
                    Whereas, for an individual having \"John\" as firstname and \"Smith\" as lastname, it will return \"John Smith\"."
            ],

            'type_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'identity\IdentityType',
                'description'       => 'Type of identity.',
                'domain'            => ['id', '<>', 1],
                'default'           => 3
            ],

            'type' => [
                'type'              => 'string',
                'default'           => 'CO',
                'readonly'          => true
            ],

            'bank_account_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'finance\bank\BankAccount',
                'description'       => 'List of the bank account of the organisation',
                // #memo - foreign_field cannot be used here, since it should be identity_id, which points back to current object's `id` instead of `identity_id`
                'domain'            => ['owner_identity_id', '=', 'object.identity_id']
            ],

            'bank_account_iban' => [
                'type'              => 'string',
                'usage'             => 'uri/urn.iban',
                'description'       => "Number of the bank account of the Identity, if any.",
                'onupdate'          => 'onupdateBankAccountIban'
            ],

            'bank_account_bic' => [
                'type'              => 'string',
                'description'       => "Identifier of the Bank related to the Organisation's bank account, when set.",
                'onupdate'          => 'onupdateBankAccountBic'
            ],

            'managing_agent_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\management\ManagingAgent',
                'description'       => "The Managing agent the Organization relates to.",
            ],

            'employees_ids' => [
                'type'            => 'one2many',
                'description'     => "List of employees working for the Organization.",
                'foreign_object'  => 'hr\employee\Employee',
                'foreign_field'   => 'organization_id'
            ]

        ];
    }

    protected static function onupdateIdentityId($self) {
        $self->read(['identity_id']);
        foreach($self as $id => $organisation) {
            if($organisation['identity_id']) {
                Identity::id($organisation['identity_id'])->update(['organisation_id' => $id]);
            }
        }
    }

    protected static function calcName($self) {
        $result = [];
        $self->read(['identity_id' => ['type', 'firstname', 'lastname', 'legal_name', 'short_name']]);
        foreach($self as $id => $organisation) {
            if(!$organisation['identity_id']) {
                continue;
            }
            $identity = $organisation['identity_id'];
            $parts = [];
            if($identity['type'] == 'IN') {
                if(isset($identity['firstname']) && strlen($identity['firstname'])) {
                    $parts[] = ucfirst($identity['firstname']);
                }
                if(isset($identity['lastname']) && strlen($identity['lastname']) ) {
                    $parts[] = mb_strtoupper($identity['lastname']);
                }
            }
            if(empty($parts) ) {
                if(isset($identity['legal_name']) && strlen($identity['legal_name'])) {
                    $parts[] = $identity['legal_name'];
                }
                elseif(isset($identity['short_name']) && strlen($identity['short_name'])) {
                    $parts[] = $identity['short_name'];
                }
            }
            $result[$id] = implode(' ', $parts);
        }
        return $result;
    }

    /**
     * In FMT the main organisation is always linked to a managing agent
     */
    public static function onafterupdate($self, $values, $orm) {
        $self->read(['identity_id' => ['managing_agent_id']]);
        foreach($self as $id => $organisation) {
            if($organisation['identity_id']['managing_agent_id']) {
                ManagingAgent::id($organisation['identity_id']['managing_agent_id'])->do('sync_from_identity');
            }
        }
        parent::onafterupdate($self, $values, $orm);
    }

}
