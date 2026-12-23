<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace purchase\supplier;

use finance\accounting\Account;
use finance\bank\SuppliershipBankAccount;
use fmt\setting\Setting;
use realestate\purchase\accounting\invoice\PurchaseInvoice;

class Suppliership extends \equal\orm\Model {

    public static function getName() {
        return 'Supplier';
    }

    public static function getDescription() {
        return 'A suppliership describes a relation between a supplier and a condominium.';
    }

    public static function getColumns() {
        return [
            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the property lot belongs to.",
                'foreign_object'    => 'realestate\property\Condominium',
                'required'          => true,
                'dependents'        => ['code', 'name']
            ],

            'supplier_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'purchase\supplier\Supplier',
                'description'       => "Supplier the Suppliership relates to.",
                'required'          => true,
                'dependents'        => ['name', 'code'],
            ],

            'name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => "The condominium the property lot belongs to.",
                'function'          => 'calcName',
                'store'             => true
            ],

            'code' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'function'          => 'calcSuppliershipCode',
                'store'             => true,
                'description'       => "Code of the supplier for the Condominium.",
                'help'              => "Code is assigned automatically, cannot be changed, and is intended to internal use.",
                'readonly'          => true
            ],

            'suppliership_contracts_ids' => [
                'type'              => 'one2many',
                'description'       => "The contracts of the condominium for the supplier.",
                'foreign_object'    => 'purchase\supplier\SuppliershipContract',
                'foreign_field'     => 'suppliership_id',
                'domain'            => ['condo_id', '=', 'object.condo_id']
            ],

            'suppliership_references_ids' => [
                'type'              => 'one2many',
                'description'       => "The references used by the supplier for targeting the condominium.",
                'foreign_object'    => 'purchase\supplier\SuppliershipReference',
                'foreign_field'     => 'suppliership_id',
                'domain'            => ['condo_id', '=', 'object.condo_id']
            ],

            'suppliership_property_lot_references_ids' => [
                'type'              => 'one2many',
                'description'       => "The contracts of the condominium for the supplier.",
                'foreign_object'    => 'realestate\property\PropertyLotSuppliershipReference',
                'foreign_field'     => 'suppliership_id',
                'domain'            => ['condo_id', '=', 'object.condo_id']
            ],

            'suppliership_bank_accounts_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'finance\bank\SuppliershipBankAccount',
                'foreign_field'     => 'suppliership_id',
                'description'       => "The bank accounts of the supplier.",
                'domain'            => ['condo_id', '=', 'object.condo_id']
            ],

            'suppliership_contacts_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'purchase\supplier\SuppliershipContact',
                'foreign_field'     => 'suppliership_id',
                'description'       => 'Contacts assigned to the suppliership.'
            ],

            'accounting_account_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'finance\accounting\Account',
                'domain'            => [['condo_id', '=', 'object.condo_id'], ['condo_id', '<>', null]]
            ],

            'status' => [
                'type'              => 'string',
                'description'       => 'Current status of the Suppliership.',
                'selection'         => [
                    'pending',
                    'validated'
                ],
                'default'           => 'pending'
            ]

        ];
    }

    public function getUnique() {
        return [
            ['condo_id', 'supplier_id']
        ];
    }

    protected static function onafterinstantiate($self) {
        /*
        $self->read(['status']);
        */
        try {
            $self->transition('validate');
            /*
            foreach($self as $id => $suppliership) {
                if($suppliership['status'] != 'validated') {
                    self::id($id)->transition('validate');
                }
            }
            */
        }
        catch(\Exception $e) {
            trigger_error('APP::unable to validate Suppliership after instantiation', EQ_REPORT_ERROR);
        }
    }

    public static function getWorkflow() {
        return [
            'pending' => [
                'description' => 'Ownership being completed, waiting to be validated.',
                'icon'        => 'edit',
                'transitions' => [
                    'validate' => [
                        'description' => 'Update the Ownership to `validated`.',
                        'policies'    => ['is_valid'],
                        'onafter'     => 'onafterValidate',
                        'status'      => 'validated'
                    ]
                ]
            ],
            'validated' => [
                'description' => 'Validated Ownership, ready to be used.',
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

    public static function getActions() {
        return [
            'generate_accounts' => [
                'description'   => 'Generate mandatory accounting Accounts for Suppliership.',
                'policies'      => [],
                'function'      => 'doGenerateAccounts'
            ],
            'sync_bank_accounts' => [
                'description'   => 'Import the primary bank account of the Supplier as a first Suppliership Bank Account.',
                'policies'      => [],
                'function'      => 'doSyncBankAccounts'
            ],
            'sync_contacts' => [
                'description'   => 'Import missing contacts from the supplier.',
                'policies'      => [],
                'function'      => 'doSyncContacts'
            ],
            'remove' => [
                'description'   => 'Permanently remove the suppliership.',
                'policies'      => ['can_remove'],
                'function'      => 'doRemove'
            ]
        ];
    }

    public static function getPolicies(): array {
        return [
            'is_valid' => [
                'description' => 'Verifies that the mandatory values are present for Condominium validation.',
                'function'    => 'policyIsValid'
            ],
            'can_remove' => [
                'description' => 'Verifies that the suppliership can be removed.',
                'function'    => 'policyCanRemove'
            ]
        ];
    }

    public static function getOperationPolicies(): array {
        return [
            EQ_R_DELETE => ['can_remove']
        ];
    }

    protected static function policyIsValid($self) {
        $result = [];

        $self->read(['condo_id', 'supplier_id' => ['type', 'registration_number', 'bank_account_iban', 'has_vat', 'vat_number']]);
        foreach($self as $id => $suppliership) {

            if(!$suppliership['condo_id']) {
                $result[$id] = [
                    'missing_cond_id' => 'The condominium must be provided.'
                ];
                continue;
            }

            if(!$suppliership['supplier_id']) {
                $result[$id] = [
                    'missing_supplier_id' => 'The supplier must be provided.'
                ];
                continue;
            }
            /*
            #memo - some suppliership are not meant to handle purchase invoices (e.g. banks) - and do not provide a bank account
            if(strlen($suppliership['supplier_id']['bank_account_iban'] ?? '') <= 0) {
                $result[$id] = [
                    'missing_supplier_bank_account' => "The supplier bank account must be provided [{$id}]."
                ];
                continue;
            }
            */
            if($suppliership['supplier_id']['type'] == 'CO') {
                if(strlen($suppliership['supplier_id']['registration_number'] ?? '') <= 0) {
                    $result[$id] = [
                        'missing_supplier_registration_number' => "The supplier registration number must be provided [{$id}]."
                    ];
                    continue;
                }
                /*
                // #memo - non VAT subject companies/organizations are allowed to emit invoices without VAT number (C2C or C2B for managing agents)
                if(!($suppliership['supplier_id']['has_vat'] ?? false)) {
                    $result[$id] = [
                        'supplier_not_marked_for_vat' => "The supplier must be marked as subject to VAT [{$id}]."
                    ];
                    continue;
                }
                if(strlen($suppliership['supplier_id']['vat_number'] ?? '') <= 0) {
                    $result[$id] = [
                        'missing_supplier_vat_number' => "The supplier VAT number must be provided [{$id}]."
                    ];
                    continue;
                }
                */
            }

            $assignmentAccount = Account::search([
                    ['condo_id', '=', $suppliership['condo_id']],
                    ['operation_assignment', '=', 'suppliers'],
                    ['suppliership_id', '=', null]
                ])
                ->first();

            if(!$assignmentAccount) {
                trigger_error("APP::Could not find account candidate for condominium {$suppliership['condo_id']} for operation assignment `suppliers`", EQ_REPORT_ERROR);
                $result[$id] = [
                    'missing_accounting_account_id' => 'No matching accounting account template for suppliers.'
                ];
            }
        }
        return $result;
    }

    protected static function calcName($self) {
        $result = [];
        $self->read(['state', 'code', 'supplier_id' => ['name']]);
        foreach($self as $id => $suppliership) {
            if($suppliership['state'] != 'instance') {
                continue;
            }
            if($suppliership['supplier_id'] && strlen($suppliership['supplier_id']['name'])) {
                $result[$id] = sprintf("%s - %s", $suppliership['code'], $suppliership['supplier_id']['name']);
            }
        }
        return $result;
    }

    /**
     * #memo - realestate.main.suppliership.sequence is initialized at Condominium creation (doGenerateSequences)
     */
    protected static function calcSuppliershipCode($self) {
        $result = [];
        $self->read(['state', 'condo_id', 'supplier_id']);
        foreach($self as $id => $suppliership) {
            if($suppliership['state'] != 'instance') {
                continue;
            }

            /*
            $sequence = Setting::fetch_and_add(
                    'realestate',
                    'organization',
                    "suppliership.sequence",
                    1,
                    [
                        'condo_id' => $suppliership['condo_id']
                    ]
                );
            if($sequence) {
                $result[$id] = sprintf("%05d", $sequence);
            }
            */
            $result[$id] = sprintf("%05d", $suppliership['supplier_id']);
        }
        return $result;
    }

    protected static function doSyncBankAccounts($self) {
        $self->read(['condo_id', 'supplier_id' => ['identity_id' => ['bank_accounts_ids' /*=> ['@domain' => ['is_primary', '=', true]] */]]]);
        foreach($self as $id => $suppliership) {
            if(!$suppliership['supplier_id']) {
                continue;
            }
            if(!isset($suppliership['supplier_id']['identity_id']['bank_accounts_ids']) || count($suppliership['supplier_id']['identity_id']['bank_accounts_ids']) <= 0) {
                continue;
            }
            foreach($suppliership['supplier_id']['identity_id']['bank_accounts_ids'] as $bank_account_id) {

                $suppliershipBankAccounts = SuppliershipBankAccount::search([
                        ['condo_id', '=', $suppliership['condo_id']],
                        ['suppliership_id', '=', $id],
                        ['bank_account_id', '=', $bank_account_id]
                    ]);

                // if bank account already exists, reset computed fields
                if($suppliershipBankAccounts->count() > 0) {
                    $suppliershipBankAccounts->update(['name' => null, 'bank_account_type' => null, 'bank_account_iban' => null, 'bank_account_bic' => null]);
                }
                // otherwise, create a new bank account (link)
                else {
                    SuppliershipBankAccount::create([
                            'condo_id'          => $suppliership['condo_id'],
                            'suppliership_id'   => $id,
                            'bank_account_id'   => $bank_account_id
                        ]);
                }
            }
        }
    }

    protected static function doSyncContacts($self) {
        $synced_fields = ['name', 'is_primary', 'email', 'email_alt', 'phone', 'phone_alt', 'type'];

        $self->read(['supplier_id']);

        foreach($self as $id => $suppliership) {
            // Keep track of contacts that were imported and later archived.
            $imported_contacts = SuppliershipContact::search([
                    ['suppliership_id', '=', $id],
                    ['supplier_contact_id', '<>', null]
                ])
                ->read(['supplier_contact_id']);

            $imported_ids = [];

            foreach($imported_contacts as $contact) {
                $imported_ids[$contact['supplier_contact_id']] = true;
            }

            $source_contacts = SupplierContact::search(['supplier_id', '=', $suppliership['supplier_id']])
                ->read($synced_fields);

            foreach($source_contacts as $contact_id => $contact) {
                if(isset($imported_ids[$contact_id])) {
                    continue;
                }

                $values = [
                    'suppliership_id'     => $id,
                    'supplier_contact_id' => $contact_id
                ];

                foreach($synced_fields as $field) {
                    $values[$field] = $contact[$field];
                }

                SuppliershipContact::create($values);
            }
        }
    }

    /**
     * Upon creation of a suppliership, it is necessary to create accounts for:
     * - 440xxxxx:        suppliers
     */
    protected static function doGenerateAccounts($self) {
        $self->read(['condo_id', 'name', 'code']);

        foreach($self as $id => $suppliership) {
            if(!$suppliership['condo_id']) {
                continue;
            }

            $assignmentAccount = Account::search([
                    ['condo_id', '=', $suppliership['condo_id']],
                    ['operation_assignment', '=', 'suppliers'],
                    ['suppliership_id', '=', null]
                ])
                ->read(['code', 'account_category', 'account_chart_id'])
                ->first();

            if(!$assignmentAccount) {
                trigger_error("APP::Could not find account candidate for condominium {$suppliership['condo_id']} for operation assignment `suppliers`", EQ_REPORT_ERROR);
                throw new \Exception("missing_mandatory_account", EQ_ERROR_INVALID_CONFIG);
            }

            $parentAccount = Account::search([
                    ['condo_id', '=', $suppliership['condo_id']],
                    ['code', '=', $assignmentAccount['code'] . $suppliership['code']]
                ])
                ->read(['id', 'code'])
                ->first();

            if(!$parentAccount) {
                // #memo - a single account per Supplier
                $parentAccount = Account::create([
                        'code'                  => $assignmentAccount['code'] . $suppliership['code'],
                        'condo_id'              => $suppliership['condo_id'],
                        'account_chart_id'      => $assignmentAccount['account_chart_id'],
                        'account_category'      => $assignmentAccount['account_category'],
                        'description'           => $suppliership['name'],
                        // 'is_control_account'    => true,
                        'operation_assignment'  => 'suppliers_supplier',
                        'suppliership_id'       => $id,
                        'parent_account_id'     => $assignmentAccount['id']
                    ])
                    ->read(['id', 'code'])
                    ->first();
            }

            /*
            $operation_assignments = [
                    'suppliers' => 'suppliers_supplier',
                ];

            foreach($operation_assignments as $operation_assignment) {
                // find the account based on operation_assignment to use it as "template"
                $assignmentAccount = Account::search([
                        ['condo_id', '=', $suppliership['condo_id']],
                        ['operation_assignment', '=', $operation_assignment],
                        ['suppliership_id', '=', null]
                    ])
                    ->read(['code', 'account_category', 'account_chart_id'])
                    ->first();

                if(!$assignmentAccount) {
                    throw new \Exception("missing_mandatory_account", EQ_ERROR_INVALID_CONFIG);
                }

                $account_exists = (bool) count(Account::search([['condo_id', '=', $suppliership['condo_id']], ['code', '=', $assignmentAccount['code'] . $suppliership['code']]])->ids());

                if(!$account_exists) {
                    $account = Account::create([
                            'code'                  => $assignmentAccount['code'] . $suppliership['code'],
                            'condo_id'              => $suppliership['condo_id'],
                            'parent_account_id'     => $assignmentAccount['id'],
                            'account_chart_id'      => $assignmentAccount['account_chart_id'],
                            'account_category'      => $assignmentAccount['account_category'],
                            'description'           => $suppliership['name'],
                            'operation_assignment'  => $operation_assignment,
                            'suppliership_id'       => $id
                        ])
                        ->read(['name'])
                        ->first();

                    self::id($id)->update(['accounting_account_id' => $account['id']]);
                }

            }
            */
        }
    }

    protected static function onafterValidate($self) {
        $self
            ->do('generate_accounts')
            ->do('sync_bank_accounts')
            ->do('sync_contacts');
    }

    protected static function doRemove($self) {
        $self->delete(true);
    }

    protected static function policyCanRemove($self): array {
        $result = [];
        foreach($self->ids() as $id) {
            $count_invoices = PurchaseInvoice::search(['suppliership_id', '=', $id])->count();
            if($count_invoices) {
                $result[$id] = [
                    'non_removable' => 'Supplier referenced in Accounting cannot be removed.'
                ];
            }
        }
        return $result;
    }

}
