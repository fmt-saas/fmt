<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

namespace realestate\sale\pay;

use documents\Document;
use fmt\setting\Setting;
use finance\accounting\MiscOperation;
use hr\role\RoleAssignment;
use realestate\finance\accounting\MoneyRefund;
use realestate\finance\accounting\MoneyTransfer;
use finance\bank\BankStatementLine;
use identity\User;
use realestate\funding\ExpenseStatement;
use realestate\funding\FundRequestExecution;
use realestate\ownership\Owner;
use realestate\purchase\accounting\invoice\PurchaseInvoice;

class Funding extends \sale\pay\Funding {

    public static function getModelScope(): ?string {
        return null;
    }

    public static function getDescription() {
        return 'Funding for tracking fund requests and expense statements (funds to be received).';
    }

    public static function getColumns() {

        return [
            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the payment relates to.",
                'foreign_object'    => 'realestate\property\Condominium',
                'oncreate'          => 'onupdateCondoId',
                'onupdate'          => 'onupdateCondoId',
                'readonly'          => true
            ],

            'name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'Display name of funding.',
                'function'          => 'calcName',
                'store'             => true
            ],

            'paid_amount' => [
                'type'              => 'computed',
                'result_type'       => 'float',
                'usage'             => 'amount/money:2',
                'description'       => "Total amount that has been received or paid (can exceed due_amount).",
                'function'          => 'calcPaidAmount',
                'store'             => true,
                'instant'           => true
            ],

            'funding_allocations_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\sale\pay\FundingAllocation',
                'foreign_field'     => 'funding_id',
                'description'       => 'Allocations (payments) of the funding.',
                'dependents'        => ['remaining_amount', 'paid_amount', 'is_paid']
            ],

            'payments_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\sale\pay\Payment',
                'foreign_field'     => 'funding_id',
                'description'       => 'Payments of the funding.',
                'dependents'        => ['paid_amount', 'remaining_amount', 'is_paid']
            ],

            'accounting_entry_line_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\finance\accounting\AccountingEntryLine',
                'description'       => "Accounting entry line the Funding related to.",
                'help'              => "From the accounting entry of the accounting document the Funding originates.",
                'domain'            => [
                    ['condo_id', '=', 'object.condo_id'],
                    ['account_id', '=', 'object.accounting_account_id']
                ]
            ],

            'bank_account_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'finance\bank\CondominiumBankAccount',
                'domain'            => [['condo_id', '=', 'object.condo_id'], ['ownership_id', '=', null], ['is_active', '=', true]],
                'description'       => 'The Bank account the funding relates to.',
                'help'              => 'This is the bank account to which payment is expected to be received, or from which payment is expected to be made.',
                'dependents'        => ['bank_account_iban']
            ],

            'counterpart_bank_account_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'finance\bank\BankAccount',
                'domain'            => [
                    // condominium bank accounts
                    [
                        ['owner_identity_id', '=', 'object.condo_identity_id'],
                        ['owner_identity_id', '<>', null],
                        ['ownership_id', '=', 'object.ownership_id'],
                        ['supplier_id', '=', 'object.supplier_id'],
                        ['is_active', '=', true]
                    ],
                    // supplier bank accounts
                    [
                        ['owner_identity_id', '=', 'object.supplier_identity_id'],
                        ['owner_identity_id', '<>', null],
                        ['ownership_id', '=', 'object.ownership_id'],
                        ['is_active', '=', true]
                    ],
                    // ownership bank account
                    [
                        ['owner_identity_id', '=', null],
                        ['ownership_id', '=', 'object.ownership_id'],
                        ['ownership_id', '<>', null],
                        ['is_active', '=', true]
                    ]
                ],
                'description'       => 'Counterpart bank account, when applying.',
                'help'              => 'The bank account used as the counterpart in a transfer. Required when the funding represents an internal transfer between two bank accounts.',
                'dependents'        => ['counterpart_bank_account_iban']
            ],

            'funding_type' => [
                'type'              => 'string',
                'selection'         => [
                    'installment',
                    // money_refund
                    'refund',
                    // money transfer
                    'transfer',
                    'purchase_invoice',
                    'sale_invoice',
                    'fund_request',
                    'expense_statement',
                    'misc_operation',
                    'statement_line',
                    // #deprecated - based on instant ownership accounting balance
                    'due_balance',
                    'reminder'
                ],
                'required'          => true,
                'dependents'        => ['payment_reference'],
                'description'       => "Type of funding. Either an installment, a specific invoice, a fund request, or an expense statement."
            ],

            'fund_request_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\funding\FundRequest',
                'description'       => 'The fund request targeted by the funding, if any.',
                'readonly'          => true,
                'visible'           => ['funding_type', '=', 'fund_request']
            ],

            'fund_request_execution_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\funding\FundRequestExecution',
                'description'       => 'The fund request execution targeted by the funding, if any.',
                'help'              => 'As a convention, this field is set when a funding relates to a fund request. Fund request executions are sale invoices (with invoice_type set to fund_request).',
                'visible'           => ['funding_type', '=', 'fund_request'],
                'readonly'          => true
            ],

            'expense_statement_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\funding\ExpenseStatement',
                'description'       => 'The fund request execution targeted by the funding, if any.',
                'help'              => 'As a convention, this field is set when a funding relates to a fund request. Fund request executions are sale invoices (with invoice_type set to fund_request).',
                'visible'           => ['funding_type', '=', 'expense_statement'],
                'readonly'          => true
            ],

            'purchase_invoice_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\purchase\accounting\invoice\PurchaseInvoice',
                'description'       => 'The purchase invoice targeted by the funding, if any.',
                'help'              => 'As a convention, this field is set when a funding relates to an invoice: either because the funding has been invoiced (downpayment or balance invoice), or because it is an installment (deduced from the due amount).',
                'readonly'          => true,
                'visible'           => ['funding_type', '=', 'purchase_invoice'],
            ],

            'money_transfer_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\finance\accounting\MoneyTransfer',
                'description'       => 'Miscellaneous operation targeted by the funding, if any.',
                'help'              => 'Money transfer is a particular case of misc operation.',
                'readonly'          => true,
                'visible'           => ['funding_type', '=', 'transfer'],
            ],

            'money_refund_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\finance\accounting\MoneyRefund',
                'description'       => 'Miscellaneous operation targeted by the funding, if any.',
                'help'              => 'Money refund is a particular case of misc operation.',
                'readonly'          => true,
                'visible'           => ['funding_type', '=', 'refund'],
            ],

            'misc_operation_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'finance\accounting\MiscOperation',
                'description'       => 'Miscellaneous operation targeted by the funding, if any.',
                'help'              => 'This is for the unexpected movements, for which the Funding was created at bank statement line reconcile.',
                'readonly'          => true,
                'visible'           => ['funding_type', '=', 'misc_operation'],
            ],

            'bank_statement_line_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'finance\bank\BankStatementLine',
                'description'       => 'The bank statement line targeted by the funding, if any.',
                'visible'           => ['funding_type', '=', 'statement_line'],
            ],

            'ownership_id' => [
                'type'              => 'many2one',
                'description'       => "The ownership that the funding refers to.",
                'foreign_object'    => 'realestate\ownership\Ownership',
                'ondelete'          => 'cascade',
                'domain'            => ['condo_id', '=', 'object.condo_id'],
                'readonly'          => true
            ],

            'suppliership_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'purchase\supplier\Suppliership',
                'description'       => 'The supplier the funding relates to.',
                'domain'            => ['condo_id', '=', 'object.condo_id'],
                'readonly'          => true,
                'dependents'        => ['supplier_id', 'supplier_identity_id']
            ],

            'supplier_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'purchase\supplier\Supplier',
                'description'       => 'The supplier the funding relates to.',
                'domain'            => ['condominium_id', '=', 'object.condo_id'],
                'relation'          => ['suppliership_id' => 'supplier_id'],
                'readonly'          => true,
                'instant'           => true,
                'store'             => true
            ],

            'supplier_identity_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'purchase\supplier\Supplier',
                'description'       => 'The supplier identity the funding relates to.',
                'domain'            => ['condominium_id', '=', 'object.condo_id'],
                'relation'          => ['suppliership_id' => ['supplier_id' => 'identity_id']],
                'readonly'          => true,
                'instant'           => true,
                'store'             => true
            ],

            'condo_identity_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'identity\Identity',
                'description'       => 'The Condominium identity the funding relates to.',
                'relation'          => ['condo_id' => 'identity_id'],
                'readonly'          => true,
                'instant'           => true,
                'store'             => true
            ],

            'payment_reference' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'Message for identifying the purpose of the transaction.',
                'store'             => true,
                'instant'           => true,
                'readonly'          => true,
                'function'          => 'calcPaymentReference'
            ],

            'assigned_employee_id' => [
                'type'           => 'many2one',
                'foreign_object' => 'hr\employee\Employee',
                'description'    => 'Employee currently in charge of the processing.',
                'help'           => 'Assigned employee can evolve over time, and might depend on Role.',
                'readonly'       => true
            ],

            'alert' => [
                'type'              => 'computed',
                'usage'             => 'icon',
                'result_type'       => 'string',
                'description'       => 'Alert flag for the invoice.',
                'help'              => "Indicates if there is an issue with the invoice that needs attention, by providing an icon: success, info, warn, major, error.",
                'function'          => 'calcAlert',
                'store'             => true
            ],

            'payment_reminder_owner_lines_ids' => [
                'type'              => 'one2many',
                'description'       => "Owners present in the reminder.",
                'foreign_object'    => 'realestate\funding\PaymentReminderOwnerLine',
                'foreign_field'     => 'funding_id'
            ],

            'download_link' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'usage'             => 'uri/url.relative',
                'description'       => 'URL for downloading the export.',
                'function'          => 'calcDownloadLink',
                'store'             => false,
                'readonly'          => true,
                'visible'           => ['ownership_id', '<>', null]
            ],

            'payment_reminders_ids' => [
                'type'              => 'many2many',
                'foreign_object'    => 'realestate\funding\PaymentReminder',
                'foreign_field'     => 'fundings_ids',
                'rel_table'         => 'realestate_ownership_transfer_rel_documents',
                'rel_foreign_key'   => 'payment_reminder_id',
                'rel_local_key'     => 'funding_id'
            ],

        ];
    }

    public function getIndexes(): array {
        return array_merge(parent::getIndexes(), [
                ['condo_id'],
                ['condo_id', 'accounting_account_id','bank_account_id'],
                ['condo_id', 'accounting_account_id','status']
        ]);
    }

    public static function getActions() {
        return array_merge(parent::getActions(), [
            'refresh_status' => [
                'description'   => 'Update status according to currently paid amount.',
                'policies'      => [],
                'function'      => 'doRefreshStatus'
            ],
            'sync_employee_assignment' => [
                'description'   => 'Update assigned_employee_id according to roles defined in Condo.',
                'policies'      => [],
                'function'      => 'doSyncEmployeeAssignment'
            ]
        ]);
    }

    protected static function calcDownloadLink($self, $auth) {
        $result = [];
        $user_id = $auth->userId();
        $user = User::id($user_id)->read(['identity_id'])->first();

        $self->read(['condo_id', 'ownership_id', 'funding_type', 'expense_statement_id', 'fund_request_execution_id']);
        foreach($self as $id => $funding) {
            if(!$funding['ownership_id']) {
                continue;
            }
            if(!in_array($funding['funding_type'], ['fund_request', 'expense_statement', 'reminder'])) {
                continue;
            }

            $owner = Owner::search([['ownership_id', '=', $funding['ownership_id']], ['identity_id', '=', $user['identity_id']]])->first();

            if(!$owner) {
                continue;
            }

            $domain = [
                ['condo_id', '=', $funding['condo_id']],
                ['ownership_id', '=', $funding['ownership_id']]
            ];

            if($funding['funding_type'] === 'fund_request') {
                $domain[] = ['fund_request_execution_id', '=', $funding['fund_request_execution_id']];
            }
            elseif($funding['funding_type'] === 'expense_statement') {
                $domain[] = ['expense_statement_id', '=', $funding['expense_statement_id']];
            }

            // first search for exact owner
            $document = Document::search(array_merge($domain, [['owner_id', '=', $owner['id']]]))
                ->read(['hash'])
                ->first();

            if(!$document) {
                // second, fallback to doc for whole ownership
                $document = Document::search($domain)
                    ->read(['hash'])
                    ->first();
            }

            if($document) {
                $result[$id] = '/document/' . $document['hash'];
            }
        }
        return $result;
    }

    protected static function calcName($self) {
        $result = [];
        $self->read(['state', 'due_amount', 'payment_reference', 'free_payment_reference', 'has_free_payment_reference',
                'money_transfer_id'         => ['name'],
                'money_refund_id'           => ['name'],
                'bank_statement_line_id'    => ['name'],
                'misc_operation_id'         => ['name'],
                'expense_statement_id'      => ['name'],
                'purchase_invoice_id'       => ['name'],
                'fund_request_execution_id' => ['name']
            ]);
        foreach($self as $id => $funding) {
            if($funding['state'] === 'draft') {
                continue;
            }

            if(is_null($funding['due_amount'])) {
                continue;
            }

            $result[$id] = '';

            if($funding['purchase_invoice_id']) {
                $result[$id] .= $funding['purchase_invoice_id']['name'];
            }
            elseif($funding['fund_request_execution_id']) {
                $result[$id] .= $funding['fund_request_execution_id']['name'];
            }
            elseif($funding['expense_statement_id']) {
                $result[$id] .= $funding['expense_statement_id']['name'];
            }
            elseif($funding['bank_statement_line_id']) {
                $result[$id] .= $funding['bank_statement_line_id']['name'];
            }
            elseif($funding['misc_operation_id']) {
                $result[$id] .= $funding['misc_operation_id']['name'];
            }
            elseif($funding['money_transfer_id']) {
                $result[$id] .= $funding['money_transfer_id']['name'];
            }
            elseif($funding['money_refund_id']) {
                $result[$id] .= $funding['money_refund_id']['name'];
            }


            $result[$id] .= '  |  ' . Setting::format_number_currency($funding['due_amount']);

            /*
            if($funding['payment_reference']) {
                $result[$id] .= '  ' . DataFormatter::format($funding['payment_reference'], 'scor');
            }
            */

            if($funding['free_payment_reference']) {
                $result[$id] .= '  |  ' . $funding['free_payment_reference'];
            }

        }

        return $result;
    }

    protected static function calcPaidAmount($self) {
        $result = [];
        $self->read(['funding_allocations_ids' => ['status', 'amount']]);
        foreach($self as $id => $funding) {
            $result[$id] = array_reduce($funding['funding_allocations_ids']->get(true), function ($c, $a) {
                return ($a['status'] === 'posted') ? ($c + $a['amount']) : $c;
            }, 0.0);
        }
        return $result;
    }

    protected static function calcAlert($self, $orm) {
        $result = [];
        foreach($self as $id => $funding) {
            $messages_ids = $orm->search('core\alert\Message',[ ['object_class', '=', 'realestate\sale\pay\Funding'], ['object_id', '=', $id]]);
            if($messages_ids > 0 && count($messages_ids)) {
                $max_alert = 0;
                $map_alert = array_flip([
                    'notice',           // weight = 1, might lead to a warning
                    'warning',          // weight = 2, might be important, might require an action
                    'important',        // weight = 3, requires an action
                    'error'             // weight = 4, requires immediate action
                ]);
                $messages = $orm->read(\core\alert\Message::getType(), $messages_ids, ['severity']);
                foreach($messages as $mid => $message){
                    $weight = $map_alert[$message['severity']];
                    if($weight > $max_alert) {
                        $max_alert = $weight;
                    }
                }
                switch($max_alert) {
                    case 0:
                        $result[$id] = 'info';
                        break;
                    case 1:
                        $result[$id] = 'warn';
                        break;
                    case 2:
                        $result[$id] = 'major';
                        break;
                    case 3:
                    default:
                        $result[$id] = 'error';
                        break;
                }
            }
            else {
                $result[$id] = 'success';
            }
        }
        return $result;
    }

    protected static function onafterinstantiate($self) {
        $self->do('sync_employee_assignment');
    }

    protected static function onupdateCondoId($self) {
        $self->do('sync_employee_assignment');
    }

    protected static function onupdateDocumentProcessId($self) {
        $self->do('sync_employee_assignment');
    }

    protected static function doSyncEmployeeAssignment($self) {
        $self->read(['condo_id']);

        foreach($self as $id => $funding) {
            $roleAssignment = RoleAssignment::search([
                    ['role_code', '=', 'accountant'],
                    ['condo_id', '=', $funding['condo_id']]
                ])
                ->read(['employee_id'])
                ->first();

            $assigned_employee_id = $roleAssignment['employee_id'] ?? null;

            if($assigned_employee_id) {
                self::id($id)->update([
                    'assigned_employee_id' => $assigned_employee_id
                ]);
            }
        }
    }

    protected static function doRefreshStatus($self) {
        parent::doRefreshStatus($self);

        $self->read([
                'status',
                'funding_type',
                'money_refund_id',
                'money_transfer_id',
                'misc_operation_id',
                'purchase_invoice_id',
                'expense_statement_id',
                'fund_request_execution_id',
                'bank_statement_line_id'
            ]);

        foreach($self as $id => $funding) {
            if($funding['status'] === 'pending') {
                continue;
            }
            switch($funding['funding_type']) {
                case 'statement_line':
                    BankStatementLine::id($funding['bank_statement_line_id'])->update(['payment_status' => $funding['status']]);
                    break;
                case 'expense_statement':
                    ExpenseStatement::id($funding['expense_statement_id'])->update(['payment_status' => $funding['status']]);
                    break;
                case 'fund_request':
                    FundRequestExecution::id($funding['fund_request_execution_id'])->update(['payment_status' => $funding['status']]);
                    break;
                case 'purchase_invoice':
                    PurchaseInvoice::id($funding['purchase_invoice_id'])->update(['payment_status' => $funding['status']]);
                    break;
               case 'misc_operation':
                    MiscOperation::id($funding['misc_operation_id'])->update(['payment_status' => $funding['status']]);
                    break;
                case 'refund':
                    MoneyRefund::id($funding['money_refund_id'])->update(['payment_status' => $funding['status']]);
                    break;
                case 'transfer':
                    MoneyTransfer::id($funding['money_transfer_id'])->update(['payment_status' => $funding['status']]);
                    break;
            }
        }
    }

    /**
     * Generate payment reference according to SCOR/VCS logic
     *
     */
    protected static function calcPaymentReference($self) {
        $result = [];
        $self->read([
                'funding_type',
                'description',
                'purchase_invoice_id', 'money_transfer_id', 'money_refund_id', 'misc_operation_id', 'bank_statement_line_id',
                'condo_id' => ['code'],
                'ownership_id' => ['code'],
                'suppliership_id' => ['code']
            ]);
        foreach($self as $id => $funding) {
            if(!$funding['funding_type']) {
                continue;
            }

            $reference = str_pad('', 12, '0');

            switch($funding['funding_type']) {
                // incoming payments (no sale_invoice)
                case 'expense_statement':
                case 'fund_request':
                    $reference =
                        substr(str_pad((int) $funding['condo_id']['code'], 6, '0', STR_PAD_LEFT), 0, 6) .
                        substr(str_pad((int) $funding['ownership_id']['code'], 4, '0', STR_PAD_LEFT), 0, 4);
                    break;
                // outgoing payments (purchase invoice)
                case 'purchase_invoice':
                    // #memo payment_reference is always provided at PurchaseInvoice level - this code should never been reached
                    // by convention, references for purchase invoices start with '9'
                    // this reference might be overwritten by the reference given by the supplier
                    $reference = sprintf("9%09d", $funding['purchase_invoice_id']);
                    break;
                case 'statement_line':
                case 'misc_operation':
                    if($funding['ownership_id']) {
                        $reference =
                            substr(str_pad((int) $funding['condo_id']['code'], 6, '0', STR_PAD_LEFT), 0, 6) .
                            substr(str_pad((int) $funding['ownership_id']['code'], 4, '0', STR_PAD_LEFT), 0, 4);
                    }
                    elseif($funding['suppliership_id']) {
                        $reference =
                            substr(str_pad((int) $funding['suppliership_id']['code'], 4, '0', STR_PAD_LEFT), 0, 4) . $funding['description'];
                    }
                    break;
                case 'refund':
                    // by convention, references for refunds start with '8'
                    $reference = sprintf("8%09d", $funding['money_refund_id']);
                    break;
                case 'transfer':
                    // by convention, references for money transfers start with '7'
                    $reference = sprintf("7%09d", $funding['money_transfer_id']);
                    break;
                case 'installment':
                    // #memo - non relevant here
                    break;
            }

            $prefix = substr($reference, 0, 3);
            $suffix = substr($reference, 3);

            $result[$id] = self::computePaymentReference($prefix, $suffix);
        }
        return $result;
    }

    /**
     * Check if the Funding relates to an Ownership for which a property transfer is in progress,
     * and, if it is the case, dispatch `sale.pay.funding.ownership_transfer`.
     *
     */
    protected static function oncreate($self) {
        \eQual::run('do', 'realestate_sale_pay_Funding_check-transfer', ['ids' => $self->ids()]);
    }

    public static function candelete($self) {
        $self->read(['is_paid', 'paid_amount']);
        foreach($self as $funding) {
            // #memo - always allow removal - payments, if any, will be considered through their accounting entries in future Funding
            /*
            if($funding['is_paid'] || $funding['paid_amount'] != 0) {
                return ['payments_ids' => ['non_removable_funding' => 'Funding paid or partially paid cannot be deleted.']];
            }
            */
        }

        return [];
    }
}
