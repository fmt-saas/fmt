<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace finance\bank;

use equal\data\DataFormatter;
use equal\orm\Model;
use identity\Identity;
use purchase\supplier\Suppliership;

class BankAccount extends Model {

    public static function constants() {
        return ['FMT_INSTANCE_TYPE'];
    }

    public static function getColumns() {

        return [

            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the Bank Account refers to, if any.",
                'foreign_object'    => 'realestate\property\Condominium',
                'visible'           => ['organisation_id', '=', null]
            ],

            'object_class' => [
                'type'              => 'string',
                'description'       => 'Explicit class name of the object.',
                'help'              => 'This is necessary to distinguish between different types of bank accounts since class uses same table as BankAccount.', 
                'readonly'          => true,
                'default'           => 'finance\bank\BankAccount',
            ],

            'name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'function'          => 'calcName',
                'multilang'         => true,
                'description'       => 'The display name of the account (IBAN) and description, if any.',
                'store'             => true,
                'instant'           => true,
                'readonly'          => true
            ],

            'uuid' => [
                'type'              => 'string',
                'usage'             => 'text/plain:36',
                // #memo - commented for testing because items are on the same instance
                // #todo - uncomment for PROD
                // 'unique'            => true,
                'description'       => 'Unique identifier from the Master instance.'
            ],

            'description' => [
                'type'              => 'string',
                'description'       => 'Short description of the account (purpose).',
                'dependents'        => ['name'],
                'multilang'         => true
            ],

            'bank_account_type' => [
                'type'              => 'string',
                'description'       => 'Type of bank account (current of savings).',
                'help'              => 'Identifiers of this list should match the operation_assignment codes used in the chart of Accounts.',
                'selection'         => [
                    'bank_current',
                    'bank_savings',
                    'bank_tier',
                    // 'bank_loan',
                ],
                'default'           => 'bank_current'
            ],

            'is_primary' => [
                'type'              => 'boolean',
                'description'       => 'Flag marking the account as primary account.',
                'help'              => 'When a primary account is updated, sync is automatically replicated on related identity (from `owner_identity_id`).',
                'default'           => false,
                'visible'           => ['bank_account_type', '=', 'bank_current']
            ],

            'is_active' => [
                'type'              => 'boolean',
                'description'       => 'Flag marking the account as currently in use.',
                'help'              => 'When a bank account is not active, it no longer appears in Views amongst possible choices.',
                'default'           => true,
            ],

            'organisation_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'identity\Organisation',
                'description'       => 'The organization that owns the bank account (if internal).',
                'help'              => 'This field is the symmetrical field of `Organisation::bank_account_ids`.',
                'dependents'        => ['name'],
                'ondelete'          => 'cascade',
                'visible'           => ['condo_id', '=', null]
            ],

            'owner_identity_id' => [
                'type'              => 'many2one',
                'description'       => "The Identity that owns the bank account.",
                'foreign_object'    => 'identity\Identity'
            ],

            'owner_identity_uuid' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'usage'             => 'text/plain:36',
                'store'             => true,
                'instant'           => true,
                'relation'          => ['owner_identity_id' => 'uuid'],
                'description'       => 'Unique owner identity identifier provided by GLOBAL instance.'
            ],

            // #memo - unique key must be made on iban + suffix (to support composition identification)
            // #todo - solve this - iban can be the same for several condo (compte de tiers) and for several owners
            'bank_account_iban' => [
                'type'              => 'string',
                'usage'             => 'uri/urn.iban',
                'description'       => 'The IBAN number of the bank account.',
                'help'              => 'The IBAN number is a unique identifier for the bank account. Example: BE54000000000097',
                'dependents'        => ['name', 'bank_country', 'bank_account_bic', 'bank_name', 'bank_id'],
                // for individuals, several persons might share/have a bank account in common
                // 'unique'            => true
                'required'          => true
            ],

            'bank_account_bic' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'The BIC code of the bank related to the organization\'s bank account.',
                'function'          => 'calcBankAccountBic',
                'store'             => true
            ],

            'bank_account_suffix' => [
                'type'              => 'string',
                'description'       => 'The BIC code of the bank related to the organization\'s bank account.',
                'help'              => 'Additional number for composite identification used by some banks.',
                // #memo - so far this only applies to ING bank
                'visible'           => [
                    ['bank_account_bic', '=', 'BBRUBEBB'],
                    ['bank_account_type', '=', 'bank_savings']
                ]
            ],

            'bank_country' => [
                'type'              => 'computed',
                'function'          => 'calcBankCountry',
                'result_type'       => 'string',
                'usage'             => 'country/iso-3166:2',
                'description'       => 'The country where the organization holds the bank account, specified using the ISO 3166-2 code.',
                'store'             => true,
                'instant'           => true,
                'readonly'          => true
            ],

            'bank_name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'The name of the bank where the organization holds its account.',
                'function'          => 'calcBankName',
                'store'             => true
            ],

            'bank_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'finance\bank\Bank',
                'description'       => "The Bank the account is part of.",
                'store'             => true,
                'instant'           => true,
                'function'          => 'calcBankId'
            ],

            'ownership_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\ownership\Ownership',
                'description'       => "Ownership the bank account belongs to.",
                'help'              => "We need this in order to distinguish ownerships bank accounts."
            ],

            'supplier_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'purchase\supplier\Supplier',
                'description'       => 'The supplier the bank account relates to.',
                'help'              => "We need this in order to distinguish suppliers bank accounts."
            ],

        ];
    }

    protected static function onafterinstantiate($self) {
        $self->do('sync_owner_identity_bank_account');

        $self->read(['supplier_id']);
        foreach($self as $bankAccount) {
            if(!$bankAccount['supplier_id']) {
                continue;
            }

            Suppliership::search(['supplier_id', '=', $bankAccount['supplier_id']])
                ->do('sync_bank_accounts');
        }
    }


    protected static function calcBankId($self) {
        $result = [];
        $self->read(['bank_account_bic']);
        foreach($self as $id => $bankAccount) {
            if(!$bankAccount['bank_account_bic']) {
                continue;
            }
            $bank = Bank::search([
                    ['bic', '=', $bankAccount['bank_account_bic']]
                ])
                ->first();
            if($bank) {
                $result[$id] = $bank['id'];
            }
        }
        return $result;
    }

    public static function onchange($event, $values, $lang) {
        $result = [];

        if(isset($event['bank_account_iban'])) {
            $result['bank_account_iban'] = preg_replace('/[^A-Z0-9]/i', '', $event['bank_account_iban']);
            $result['bank_country'] = self::computeCountryFromIban($result['bank_account_iban']);
            $bank_info = self::computeBankFromIban($result['bank_account_iban'], $lang);
            if($bank_info && isset($bank_info['name']) && isset($bank_info['bic'])) {
                $result['bank_name'] = $bank_info['name'];
                $result['bank_account_bic'] = $bank_info['bic'];
            }
        }

        if(isset($event['bank_account_suffix'])) {
            $result['bank_account_suffix'] = preg_replace('/[^0-9-]/i', '', $event['bank_account_suffix']);
        }

        if(isset($event['bank_account_type'])) {
            if($event['bank_account_type'] !== 'bank_current') {
                $result['is_primary'] = false;
            }
        }

        return $result;
    }

    protected static function calcBankName($self, $lang) {
        $result = [];
        $self->read(['bank_account_iban']);
        foreach($self as $id => $bankAccount) {
            $bank_info = self::computeBankFromIban($bankAccount['bank_account_iban'], $lang);
            if($bank_info) {
                $result[$id] = $bank_info['name'];
            }
        }
        return $result;
    }

    protected static function calcBankCountry($self) {
        $result = [];
        $self->read(['bank_account_iban']);
        foreach($self as $id => $bankAccount) {
            $result[$id]  = self::computeCountryFromIban($bankAccount['bank_account_iban']);
        }
        return $result;
    }

    protected static function calcBankAccountBic($self, $lang) {
        $result = [];
        $self->read(['bank_account_iban']);
        foreach($self as $id => $bankAccount) {
            $bank_info = self::computeBankFromIban($bankAccount['bank_account_iban'], $lang);
            if($bank_info && isset($bank_info['bic'])) {
                $result[$id] = $bank_info['bic'];
            }
        }
        return $result;
    }

    protected static function calcName($self, $lang) {
        $result = [];
        $self->read(['description', 'organisation_id', 'bank_account_iban'], $lang);
        foreach($self as $id => $bankAccount) {
            if($bankAccount['bank_account_iban'] && strlen($bankAccount['bank_account_iban']) > 0) {
                $parts = [];
                $parts[] = DataFormatter::format($bankAccount['bank_account_iban'], 'iban');
                if(strlen($bankAccount['description']) > 0) {
                    $parts[] = $bankAccount['description'];
                }
                $result[$id] = implode(' - ', $parts);
            }
        }
        return $result;
    }

    public static function canupdate($self, $values) {
        // modifications are only allowed on the master instance
        // #todo - apply sync logic
        /*
        if(constant('FMT_INSTANCE_TYPE') !== 'global') {
            return ['id' => ['restricted_action' => 'Bank account cannot be updated directly.']];
        }
        */

        $self->read(['owner_identity_id', 'bank_account_type']);
        foreach($self as $id => $bankAccount) {
            if(isset($values['is_primary']) && $values['is_primary']) {
                $otherBankAccount = self::search([
                        ['id', '<>', $id],
                        ['owner_identity_id', '=', $bankAccount['owner_identity_id']],
                        ['owner_identity_id', '<>', null],
                        ['bank_account_type', '=', $bankAccount['bank_account_type']],
                        ['is_primary', '=', true],
                    ])
                    ->first();
                if($otherBankAccount) {
                    return ['is_primary' => ['duplicate_primary' => 'Only one primary account can be defined.']];
                }
            }
            return parent::canupdate($self);
        }
    }

    public static function candelete($self) {
        return ['id' => ['non_removable' => 'Bank accounts cannot be removed, but only archived.']];
    }

    private static function computeCountryFromIban($iban) {
        $country = null;
        if($iban && strlen($iban) > 2) {
            $country = substr($iban, 0, 2);
        }
        return $country;
    }

    private static function computeBankFromIban($iban, $lang='en') {
        $result = null;

        $normalized_iban = strtoupper(str_replace([' ', '.', '-'], '', trim($iban)));

        if(!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]+$/', $normalized_iban)) {
            return null;
        }

        $country = substr($normalized_iban, 0, 2);

        $iban_formats = [
                'BE' => ['bank_pos' => 4, 'bank_len' => 3],
                'FR' => ['bank_pos' => 4, 'bank_len' => 5],
                'DE' => ['bank_pos' => 4, 'bank_len' => 8],
                'LU' => ['bank_pos' => 4, 'bank_len' => 3],
                'NL' => ['bank_pos' => 4, 'bank_len' => 4],
                // #todo - to complete
            ];

        if(!isset($iban_formats[$country])) {
            return null;
        }

        ['bank_pos' => $pos, 'bank_len' => $len] = $iban_formats[$country];
        $bank_code = substr($normalized_iban, $pos, $len);

        $file = EQ_BASEDIR . "/packages/identity/i18n/{$lang}/bic/{$country}.json";

        if(!file_exists($file)) {
            $file = EQ_BASEDIR . "/packages/identity/i18n/en/bic/{$country}.json";
        }
        if(!file_exists($file)) {
            return null;
        }

        $data = file_get_contents($file);
        $map_bank = json_decode($data, true);
        $result = $map_bank[$bank_code] ?? null;

        return $result;
    }

    /**
     * Synchronize the primary bank account of the identity.
     *
     */
    protected static function onafterupdate($self, $values) {
        if(array_intersect_key($values, array_flip([
            'owner_identity_id',
            'is_primary',
            'bank_account_iban',
            'bank_account_bic'
        ]))) {
            $self->do('sync_owner_identity_bank_account');
        }

        OwnershipBankAccount::search(['bank_account_id', 'in', $self->ids()])
            ->do('refresh_bank_account_fields');
        SuppliershipBankAccount::search(['bank_account_id', 'in', $self->ids()])
            ->do('refresh_bank_account_fields');
    }

    protected static function doSyncOwnerIdentityBankAccount($self) {
        $self->read(['is_primary', 'owner_identity_id', 'bank_account_iban', 'bank_account_bic']);
        foreach($self as $id => $bankAccount) {
            if($bankAccount['is_primary'] && $bankAccount['owner_identity_id']) {
                Identity::id($bankAccount['owner_identity_id'])
                    ->update([
                        'bank_account_iban' => $bankAccount['bank_account_iban'],
                        'bank_account_bic'  => $bankAccount['bank_account_bic']
                    ]);
            }
        }
    }

    protected static function doSyncUuidLinks($self) {
        $self->read(['owner_identity_id', 'owner_identity_uuid']);
        foreach($self as $id => $bank_account) {
            if (!empty($bank_account['owner_identity_uuid'])) {
                $identity = Identity::search(['uuid', '=', $bank_account['owner_identity_uuid']])
                    ->first();

                if($identity && $bank_account['owner_identity_id'] !== $identity['id']) {
                    self::id($id)->update(['owner_identity_id' => $identity['id']]);
                }
            }
        }
    }

    public static function getActions() {
        return [
            'sync_owner_identity_bank_account' => [
                'description'   => 'Synchronize the primary bank account fields with the owner identity.',
                'policies'      => [],
                'function'      => 'doSyncOwnerIdentityBankAccount'
            ],
            'sync_uuid_links' => [
                'description'   => 'Synchronize the uuid links.',
                'policies'      => [],
                'function'      => 'doSyncUuidLinks'
            ]
        ];
    }

}
