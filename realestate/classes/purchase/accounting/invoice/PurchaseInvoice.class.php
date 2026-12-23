<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

namespace realestate\purchase\accounting\invoice;

use documents\Document;
use documents\DocumentType;
use documents\processing\DocumentProcess;
use finance\accounting\FiscalPeriod;
use finance\accounting\FiscalYear;
use finance\accounting\Account;
use finance\accounting\Journal;
use finance\accounting\MiscOperation;
use finance\accounting\MiscOperationLine;
use finance\bank\CondominiumBankAccount;
use finance\bank\SuppliershipBankAccount;
use fmt\setting\Setting;
use identity\User;
use purchase\supplier\Suppliership;
use realestate\property\Condominium;
use realestate\finance\accounting\AccountingEntry;
use realestate\finance\accounting\AccountingEntryLine;
use realestate\sale\pay\Funding;
use realestate\sale\pay\FundingAllocation;

class PurchaseInvoice extends \purchase\accounting\invoice\PurchaseInvoice {

    public static function getModelScope(): ?string {
        return null;
    }

    public static function getLink() {
        return "/app/#/condo/:condo_id/accounting/purchase-invoice/object.id";
    }

    public static function getColumns() {
        return [
            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the invoice refers to.",
                'foreign_object'    => 'realestate\property\Condominium',
                'readonly'          => false,
                'onupdate'          => 'onupdateCondoId'
            ],

            'document_data' => [
                'type'              => 'binary',
                'description'       => 'Raw binary data of the uploaded document',
                'help'              => 'This field is meant to be used for the subsequent document creation, and is emptied once the document creation is confirmed.',
                'onupdate'          => 'onupdateDocumentData'
            ],

            'document_name' => [
                'type'              => 'string',
                'description'       => "Name of the processed document."
            ],

            'supplier_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'purchase\supplier\Supplier',
                'description'       => 'The supplier the invoice relates to.',
                'relation'          => ['suppliership_id' => 'supplier_id'],
                'store'             => true
            ],

            'supplier_identity_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'identity\Identity',
                'description'       => 'The supplier the invoice relates to.',
                'relation'          => ['suppliership_id' => ['supplier_id' => 'identity_id']],
                'store'             => true,
                'instant'           => true
            ],

            'suppliership_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'purchase\supplier\Suppliership',
                'description'       => 'The supplier the invoice relates to.',
                'domain'            => ['condo_id', '=', 'object.condo_id'],
                'onupdate'          => 'onupdateSuppliershipId',
                'required'          => true,
                'dependents'        => ['supplier_id', 'supplier_identity_id']
            ],

            'suppliership_bank_account_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'finance\bank\SuppliershipBankAccount',
                'description'       => 'The bank account of the supplier to be used.',
                'domain'            => [['condo_id', '=', 'object.condo_id'], ['condo_id', '<>', null], ['suppliership_id', '=', 'object.suppliership_id']],
                'onupdate'          => 'onupdateSuppliershipBankAccountId',
            ],

            'condo_bank_account_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'finance\bank\CondominiumBankAccount',
                'description'       => 'The bank account of the condominium to be used.',
                'domain'            => [
                    ['condo_id', '=', 'object.condo_id'],
                    ['condo_id', '<>', null],
                    ['bank_account_type', 'in', ['bank_current', 'bank_tier']],
                    ['object_class', '=', 'finance\bank\CondominiumBankAccount']
                ]
            ],

            'invoice_lines_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\purchase\accounting\invoice\PurchaseInvoiceLine',
                'foreign_field'     => 'invoice_id',
                'description'       => 'Detailed lines of the invoice.',
                'ondetach'          => 'delete',
                'dependents'        => ['total', 'price'],
                'domain'            => ['condo_id', '=', 'object.condo_id']
            ],

            'has_fund_usage' => [
                'type'              => 'boolean',
                'description'       => 'Use one or more reserve funds for paying this invoice.',
                'default'           => false
            ],

            // #memo - this info is not relevant for the whole invoice and is mostly (exclusively ?) used at line level
            'has_instant_reinvoice' => [
                'type'              => 'boolean',
                'description'       => 'Immediate reinvoicing of private charges.',
                'help'              => 'When enabled, private charges are automatically reinvoiced as soon as they are recorded, without waiting for the end of the period or manual grouping.',
                'default'           => false
            ],

            'fund_usage_lines_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\purchase\accounting\FundUsageLine',
                'foreign_field'     => 'invoice_id',
                'description'       => 'Lines of reserve funds usages for paying the invoice.',
                'ondetach'          => 'delete',
                'domain'            => ['condo_id', '=', 'object.condo_id']
            ],

            'accounting_entry_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\finance\accounting\AccountingEntry',
                'description'       => "Accounting entry of the invoice."
            ],

            'accounting_entries_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\finance\accounting\AccountingEntry',
                'foreign_field'     => 'origin_object_id',
                'domain'            => ['origin_object_class', '=', 'realestate\purchase\accounting\invoice\PurchaseInvoice'],
                'description'       => 'Accounting entries relating to the invoice.',
                'help'              => "Purchase invoices might be subject to several accounting entries."
            ],

            'fundings_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\sale\pay\Funding',
                'foreign_field'     => 'purchase_invoice_id',
                'domain'            => ['funding_type', '=', 'purchase_invoice'],
                'description'       => 'Fundings created from the invoice.'
            ],

            // #memo - emission_date presence is checked upon completion / validation
            'emission_date' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Date at which the invoice was emitted by the supplier.',
                // 'required'          => true,
                'dependents'        => ['fiscal_year_id', 'fiscal_period_id']
            ],

            'fiscal_year_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'finance\accounting\FiscalYear',
                'description'       => "Fiscal year the invoice relates to.",
                'domain'            => [['condo_id', '=', 'object.condo_id'], ['condo_id', '<>', null]],
                'help'              => "Fiscal Year is automatically assigned based on emission_date or posting_date.",
                'function'          => 'calcFiscalYearId',
                'store'             => true,
                'instant'           => true,
                'readonly'          => true
            ],

            'fiscal_period_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'finance\accounting\FiscalPeriod',
                'description'       => "Period of the fiscal year the invoice relates to.",
                'help'              => "Period is automatically assigned based on emission_date or posting_date.",
                'domain'            => [
                    ['condo_id', '=', 'object.condo_id'],
                    ['condo_id', '<>', null],
                    ['fiscal_year_id', '=', 'object.fiscal_year_id'],
                    ['status', '=', 'open']
                ],
                'function'          => 'calcFiscalPeriodId',
                'store'             => true,
                'instant'           => true,
                'readonly'          => true
            ],

            'posting_date' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'The date on which the invoice is recorded in the accounting system.',
                'visible'           => ['has_date_range', '=', false]
            ],

            'due_date' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Deadline for the payment is expected.',
                // 'required'          => true
            ],

            'document_process_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'documents\processing\DocumentProcess',
                'description'       => 'Document Process the invoice originates from.',
                'domain'            => ['condo_id', '=', 'object.condo_id']
            ],

            'document_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'documents\Document',
                'description'       => 'Received Document that the invoice is issued from.',
                'help'              => 'Target document has is_origin set to true.',
                'dependents'        => ['document_hash']
            ],

            'document_hash' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'Received Document Hash.',
                'relation'          => ['document_id' => 'hash'],
                'store'             => true
            ],

            'documents_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'documents\Document',
                'foreign_field'     => 'purchase_invoice_id',
                'description'       => 'All documents linked to the purchase invoice.',
            ],

            'document_link' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'usage'             => 'uri/url.relative',
                'description'       => 'URL for visualizing the document.',
                'function'          => 'calcDocumentLink',
            ],

            'email_subject' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'Subject of the email at the origin of the purchase invoice\'s document.',
                'store'             => false,
                'relation'          => ['document_id' => ['email_id' => 'subject']]
            ],

            'email_body' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'usage'             => 'text/html.medium',
                'description'       => 'Body of the email at the origin of the purchase invoice\'s document.',
                'store'             => false,
                'relation'          => ['document_id' => ['email_id' => 'body']]
            ],

            'condo_bank_account_available_balance' => [
                'type'              => 'computed',
                'result_type'       => 'float',
                'usage'             => 'amount/money:2',
                'description'       => 'Related bank account balance.',
                'store'             => false,
                'function'          => 'calcCondoBankAccountAvailableBalance'
            ],

            'payable_amount' => [
                'type'              => 'float',
                'usage'             => 'amount/money:2',
                'description'       => 'Expected Final tax-included invoiced amount.',
                'help'              => 'This field is used to compare with sum of invoice lines prices.',
                'dependents'        => ['price']
            ],

            'total_vat' => [
                'type'              => 'float',
                'usage'             => 'amount/money:2',
                'description'       => 'Total tax amount included in invoiced amount.',
                'help'              => 'This field may be required for an ACP subject to VAT.'
            ],

            // #todo - for now we limit this to VCS - with validation
            'payment_reference' => [
                'type'              => 'string',
                'description'       => 'Code provided by the supplier to use as reference in the wire transfer.'
            ],

            'has_date_range' => [
                'type'              => 'boolean',
                'description'       => 'Service delivered over a period of time.',
                'help'              => '',
                'default'           => true,
                'onupdate'          => 'onupdateHasDateRange'
            ],

            'date_from' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'First date of the date range.',
                'default'           => function () { return time(); },
                'visible'           => ['has_date_range', '=', true],
                'onupdate'          => 'onupdateDateFrom'
            ],

            'date_to' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Last date of the date range.',
                'default'           => function () { return time(); },
                'visible'           => ['has_date_range', '=', true],
                'onupdate'          => 'onupdateDateTo'
            ],

            // #memo - some actions of this entity rely on status from DocumentProcessing
            'document_process_status' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'Current status of the Document Processing.',
                'help'              => "This value is used in addition to the status, in order to check allowed actions.",
                'selection'         => [
                    'created',
                    'assigned',
                    'completed',
                    'validated',
                    'integrated',
                    'cancelled',
                    'removed'
                ],
                'relation'          => ['document_process_id' => 'status'],
                'store'             => true,
                'readonly'          => true
            ],

            'assigned_employee_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'hr\employee\Employee',
                'description'       => 'Employee currently in charge of the processing.',
                'help'              => 'Assigned employee can evolve over time, and might depend on Role.',
                'relation'          => ['document_process_id' => 'assigned_employee_id'],
                'store'             => true,
                'readonly'          => true,
                'instant'           => true
            ],

            'alert' => [
                'type'              => 'computed',
                'usage'             => 'icon',
                'result_type'       => 'string',
                'description'       => 'Alert flag for the invoice.',
                'help'              => "Indicates if there is an issue with the invoice that needs attention, by providing an icon: success, info, warn, major, error.",
                'function'          => 'calcAlert',
                'onrevert'          => 'onrevertAlert',
                'store'             => true
            ],

            'logs' => [
                'type'              => 'string',
                'usage'             => 'text/plain',
                'description'       => 'Logs of accounting entry and fundings generation.'
            ]

        ];
    }

    public static function getWorkflow() {
        return [
            'proforma' => [
                'description' => 'Proforma invoice, pending and still waiting to be completed.',
                'icon' => 'edit',
                'transitions' => [
                    'post' => [
                        'description' => 'Update the invoice status based on the `invoice` field.',
                        'help'        => 'Assign invoice number, generate accounting entries and validate accounting entries.',
                        'policies'    => [
                            'can_post',
                            'can_prepare_fundings',
                            'can_assign_invoice_number',
                            'can_be_allocated'
                        ],
                        'onbefore'  => 'onbeforePost',
                        'onafter'   => 'onafterPost',
                        'status'    => 'posted',
                    ]
                ],
            ],
            'posted' => [
                'description' => 'Invoice can no longer be modified and can be sent to the customer.',
                'icon' => 'receipt_long',
                'transitions' => [
                    'cancel' => [
                        'description' => 'Set the invoice and receivables statuses as cancelled.',
                        'policies'  => ['can_cancel'],
                        'onbefore'  => 'onbeforeCancel',
                        'status' => 'cancelled',
                    ]
                ],
            ],
            'cancelled' => [
                'description' => 'The invoice is cancelled. There are no transitions available.',
                'icon' => 'cancel',
                'transitions' => []
            ],
        ];
    }

    public static function getActions() {
        return array_merge(parent::getActions(), [
            'create_fundings' => [
                'description'   => 'Create the funding according to the invoice.',
                'policies'      => ['is_proforma', 'can_create_fundings'],
                'function'      => 'doCreateFundings'
            ],
            'update_document_json' => [
                'description'   => 'Update the document data JSON with the newly provided data.',
                'policies'      => [],
                'function'      => 'doUpdateDocumentJson'
            ],
            'sync_date_range' => [
                'description'   => 'Synchronize the date range with the related fiscal period.',
                'policies'      => [],
                'function'      => 'doSyncDateRange'
            ],
            'assign_invoice_number' => [
                'description'   => 'Creates accounting entries according to invoice lines.',
                'policies'      => [],
                'function'      => 'doAssignInvoiceNumber'
            ],
            'unlock' => [
                'description'   => 'Unlocks the invoice for editing.',
                'help'          => 'Reverts posted accounting entries, preserves the original sequence number, deletes the entries from the invoice, and returns the invoice to a proforma state while keeping its invoice_number. Allowed only if no entry has been cleared.',
                'policies'      => [
                    // not going to cancel but we use can_cancel to check the status and whether there are any "cleared" lines
                    'can_cancel'
                ],
                'function'      => 'doUnlock'
            ],
            'cancel' => [
                'description'   => 'Cancels the invoice permanently (non-reversible).',
                'help'          => 'Creates invisible reversal entries for all posted accounting entries and marks both the invoice and its entries as invisible. The invoice is permanently voided without creating a credit note and cannot be edited again.',
                'policies'      => ['can_cancel'],
                'function'      => 'doCancel'
            ],
            'mark_completed' => [
                'description'   => 'Mark the (proforma) invoice as complete and ready to be validated.',
                'help'          => 'Checks that required information are present and consistent, and relay to next person in charge, through related Document Process.',
                'policies'      => ['can_mark_completed', 'has_no_duplicate'],
                'function'      => 'doMarkCompleted'
            ],
            'mark_validated' => [
                'description'   => 'Mark the (proforma) invoice as validated and ready to be posted (integrated).',
                'help'          => 'Invoice has been reviewed, and Employee with required role requests the invoice to be marked as validated.',
                'policies'      => ['can_mark_validated', 'has_no_duplicate'],
                'function'      => 'doMarkValidated'
            ],
            'mark_cancelled' => [
                'description'   => 'Mark the (proforma) invoice as cancelled (not to be imported).',
                'policies'      => ['can_mark_cancelled'],
                'function'      => 'doMarkCancelled'
            ],
            'reverse_completed' => [
                'description'   => 'Move the (proforma) invoice back to the `assigned` step.',
                'policies'      => [/*'can_reverse_completed'*/],
                'function'      => 'doReverseCompleted'
            ],
            'reverse_validated' => [
                'description'   => 'Move the (proforma) invoice back to the `completed` step.',
                'policies'      => [/*'can_reverse_validated'*/],
                'function'      => 'doReverseValidated'
            ],
            'remove' => [
                'description'   => 'Remove the invoice and the processing.',
                'help'          => 'This action is meant to be used when the import was a mistake or the invoice is a duplicate. This action cannot be undone.',
                'policies'      => ['can_remove'],
                'function'      => 'doRemove'
            ]

        ]);
    }

    protected static function onafterinstantiate($self, $orm, $values) {
        $self->do('sync_date_range');
    }

    protected static function doSyncDateRange($self) {
        $self->read([
            'has_date_range',
            'fiscal_period_id' => ['date_from', 'date_to']
        ]);

        foreach($self as $id => $purchaseInvoice) {
            if(!$purchaseInvoice['has_date_range'] || !$purchaseInvoice['fiscal_period_id']) {
                continue;
            }

            self::id($id)->update([
                'date_from' => $purchaseInvoice['fiscal_period_id']['date_from'],
                'date_to'   => $purchaseInvoice['fiscal_period_id']['date_to']
            ]);
        }
    }

    protected static function onbeforeCancel($self) {
        $self->do('cancel');
    }

    protected static function doCancel($self) {
        $self
            ->read(['status', 'document_process_id'])
            ->do('unlock');

        foreach($self as $id => $purchaseInvoice) {
            // cancel document workflow if any
            if($purchaseInvoice['document_process_id']) {
                DocumentProcess::id($purchaseInvoice['document_process_id'])
                    ->transition('cancel');
            }
        }

        $self->update([
                'status'                    => 'cancelled',
                'accounting_entry_id'       => null,
                'document_process_status'   => null,
                'alert'                     => null
            ]);
    }

    protected static function doUnlock($self) {
        $self->read(['condo_id', 'accounting_entry_id', 'document_process_id']);

        foreach($self as $id => $purchaseInvoice) {
            // retrieve accounting entry and cancel it
            // #memo - there can be several validated accounting entries in case of several periods affected by date_range
            // AccountingEntry::id($purchaseInvoice['accounting_entry_id'])->do('cancel');
            AccountingEntry::search([
                    ['purchase_invoice_id', '=', $id],
                    ['status', '=', 'validated']
                ])
                ->do('cancel');

            // remove related fundings (move payments to BankStatementLine Funding if any)
            $fundings = Funding::search([
                    ['condo_id', '=', $purchaseInvoice['condo_id']],
                    ['funding_type', '=', 'purchase_invoice'],
                    ['purchase_invoice_id', '=', $id]
                ])
                ->read(['is_sent']);

            $funding_ids = [];
            $map_funding_ids = [];
            $map_funding_allocation_ids = [];
            $has_sent_funding = false;

            foreach($fundings as $funding_id => $funding) {
                if($funding['is_sent']) {
                    $has_sent_funding = true;
                    continue;
                }

                $funding_ids[] = $funding_id;
                $map_funding_ids[$funding_id] = true;
            }

            if(count($funding_ids) > 0) {
                $fundingAllocations = FundingAllocation::search([
                        ['funding_id', 'in', $funding_ids],
                        ['payment_origin', '=', 'funding_allocation']
                    ])
                    ->read(['linked_payment_id']);

                $direct_funding_allocation_ids = [];
                foreach($fundingAllocations as $funding_allocation_id => $fundingAllocation) {
                    $direct_funding_allocation_ids[] = $funding_allocation_id;
                    $map_funding_allocation_ids[$funding_allocation_id] = true;

                    if($fundingAllocation['linked_payment_id']) {
                        $map_funding_allocation_ids[$fundingAllocation['linked_payment_id']] = true;
                    }
                }

                if(count($direct_funding_allocation_ids) > 0) {
                    $linked_funding_allocation_ids = FundingAllocation::search([
                            ['linked_payment_id', 'in', $direct_funding_allocation_ids],
                            ['payment_origin', '=', 'funding_allocation']
                        ])
                        ->ids();

                    foreach($linked_funding_allocation_ids as $funding_allocation_id) {
                        $map_funding_allocation_ids[$funding_allocation_id] = true;
                    }
                }
            }

            if(count($map_funding_allocation_ids) > 0) {
                $fundingAllocations = FundingAllocation::ids(array_keys($map_funding_allocation_ids))
                    ->read(['funding_id', 'payment_origin']);

                $map_funding_allocation_ids = [];
                foreach($fundingAllocations as $funding_allocation_id => $fundingAllocation) {
                    if($fundingAllocation['payment_origin'] !== 'funding_allocation') {
                        continue;
                    }

                    $map_funding_allocation_ids[$funding_allocation_id] = true;
                    if($fundingAllocation['funding_id']) {
                        $map_funding_ids[$fundingAllocation['funding_id']] = true;
                    }
                }

                if(count($map_funding_allocation_ids) > 0) {
                    FundingAllocation::ids(array_keys($map_funding_allocation_ids))->delete(true);
                }
            }

            if(count($funding_ids) > 0) {
                Funding::ids($funding_ids)->do('remove');

                foreach($funding_ids as $funding_id) {
                    unset($map_funding_ids[$funding_id]);
                }
            }

            if(count($map_funding_ids) > 0) {
                Funding::ids(array_keys($map_funding_ids))->do('refresh_status');
            }

            if($has_sent_funding) {
                self::id($id)->update(['has_payment_on_hold' => true]);
            }

            if($purchaseInvoice['document_process_id']) {
                DocumentProcess::id($purchaseInvoice['document_process_id'])->transition('revert');
            }
        }

        $self->update([
                'status'                    => 'proforma',
                'accounting_entry_id'       => null,
                'document_process_status'   => null,
                'alert'                     => null
            ]);
    }

    protected static function policyCanMarkCancelled($self) {
        $result = [];
        foreach($self as $id => $purchaseInvoice) {
        }
        return $result;
    }

    protected static function policyHasNoDuplicate($self, $dispatch): array {
        $result = [];
        $self->read([
            'document_process_id',
            'document_id' => ['id', 'hash_sha256']
        ]);

        foreach($self as $id => $purchaseInvoice) {
            $has_duplicate = false;

            if($purchaseInvoice['document_id'] && $purchaseInvoice['document_id']['hash_sha256']) {
                $existingDocuments = Document::search([
                        ['id', '<>', $purchaseInvoice['document_id']['id']],
                        ['hash_sha256', '=', $purchaseInvoice['document_id']['hash_sha256']]
                    ])
                    ->read(['document_process_id' => ['status']]);

                foreach($existingDocuments as $existingDocument) {
                    if(
                        isset($existingDocument['document_process_id']['status'])
                        && !in_array($existingDocument['document_process_id']['status'], ['cancelled', 'removed'], true)
                    ) {
                        $has_duplicate = true;
                        break;
                    }
                }
            }

            if($has_duplicate) {
                $dispatch->dispatch('documents.import.duplicate_document', static::class, $id, 'important');
                if($purchaseInvoice['document_process_id']) {
                    $dispatch->dispatch('documents.import.duplicate_document', DocumentProcess::getType(), $purchaseInvoice['document_process_id'], 'important');
                }

                $result[$id] = [
                    'duplicate_document' => 'A document with the same content has already been imported.'
                ];
            }
            else {
                $dispatch->cancel('documents.import.duplicate_document', static::class, $id);
                if($purchaseInvoice['document_process_id']) {
                    $dispatch->cancel('documents.import.duplicate_document', DocumentProcess::getType(), $purchaseInvoice['document_process_id']);
                }
            }
        }

        return $result;
    }

    protected static function policyCanMarkCompleted($self) {
        $result = [];
        $self->read(['document_process_status', 'document_process_id']);
        foreach($self as $id => $purchaseInvoice) {
            if($purchaseInvoice['document_process_status'] !== 'assigned') {
                $result[$id] = [
                        'wrong_document_status_assigned' => 'Only `assigned` documents can be marked as complete.'
                    ];
                continue;
            }

            // #memo - it is the invoice (and not the DocumentProcess) that is responsible for ensuring that all required information is complete
            // #todo - this should be called through a ValidationRule
            try {
                // #memo - `assert-valid` controller is called at `MarkValidated` step
                \eQual::run('do', 'realestate_purchase_accounting_invoice_PurchaseInvoice_assert-complete', ['id' => $id]);
            }
            catch(\Exception $e) {
                trigger_error("APP::PurchaseInvoice [{$id}] cannot be marked as completed: " . $e->getMessage(), EQ_REPORT_WARNING);

                // resulting JSON violates the purchase-invoice JSON Schema in a way that is not covered by ValidationRule (shouldn't occur)
                $errors = @unserialize($e->getMessage(), ['allowed_classes' => false]);
                if(!is_array($errors)) {
                    $errors = [];
                }

                // logs specific errors to ease debugging
                if(isset($errors['invalid_document'])) {
                    foreach($errors['invalid_document'] as $error_id => $error_message) {
                        if(is_array($error_message)) {
                            $error_message = json_encode($error_message);
                        }
                        trigger_error("APP::unexpected error on PurchaseInvoice [{$id}]: {$error_id} - {$error_message}", EQ_REPORT_ERROR);
                    }
                }
                elseif(isset($errors['missing_document'])) {
                }
                elseif(isset($errors['missing_document_type'])) {
                }
                elseif(isset($errors['invalid_document_type'])) {
                }
                elseif(isset($errors['missing_document_json'])) {
                }
                elseif(isset($errors['document_validation_error'])) {
                }

                $result[$id] = [
                        ($e->getCode()) => 'Some mandatory fields are missing or invalid.'
                    ];
            }
            finally {
                self::id($id)->update(['alert' => null]);
            }
        }
        return $result;
    }

    protected static function policyCanMarkValidated($self) {
        $result = [];
        $self->read([
                'document_process_status',
                'document_process_id',
                'has_fund_usage',
                'date_from',
                'date_to',
                'fiscal_period_id' => ['date_from', 'date_to']
            ]);

        foreach($self as $id => $purchaseInvoice) {
            if($purchaseInvoice['document_process_status'] !== 'completed') {
                $result[$id] = [
                        'wrong_document_status_completed' => 'Only `completed` documents can be marked as valid.'
                    ];
                continue;
            }

            if(
                $purchaseInvoice['has_fund_usage']
                && (
                    !$purchaseInvoice['fiscal_period_id']
                    || $purchaseInvoice['date_from'] < $purchaseInvoice['fiscal_period_id']['date_from']
                    || $purchaseInvoice['date_to'] > $purchaseInvoice['fiscal_period_id']['date_to']
                )
            ) {
                $result[$id] = [
                        'fund_usage_date_range_outside_fiscal_period' => 'An invoice using reserve funds must have its date range entirely within its fiscal period.'
                    ];
                continue;
            }

            try {
                \eQual::run('do', 'realestate_purchase_accounting_invoice_PurchaseInvoice_assert-valid', ['id' => $id]);
            }
            catch(\Exception $e) {
                trigger_error("APP::PurchaseInvoice [{$id}] cannot be marked as completed: " . $e->getMessage(), EQ_REPORT_WARNING);
                $result[$id] = [
                        ($e->getCode()) => 'Some mandatory fields are missing or invoice is a duplicate.'
                    ];
            }
            finally {
                self::id($id)->update(['alert' => null]);
            }

        }
        return $result;
    }

    protected static function policyCanPrepareFundings($self): array {
        $result = [];
        $self->read([
                'condo_id',
                'name',
                'price',
                'supplier_invoice_number',
                'emission_date',
                'due_date',
                'suppliership_id',
                'suppliership_bank_account_id' => [
                    'condo_id',
                    'suppliership_id',
                    'bank_account_id'
                ]
            ]);

        foreach($self as $id => $purchaseInvoice) {
            if(!$purchaseInvoice['condo_id']) {
                $result[$id]['missing_condo_id'] = 'The condominium is mandatory for creating fundings.';
            }
            if(!$purchaseInvoice['suppliership_id']) {
                $result[$id]['missing_suppliership_id'] = 'The suppliership is mandatory for creating fundings.';
            }
            if(!$purchaseInvoice['name']) {
                $result[$id]['missing_name'] = 'The invoice name is mandatory for creating fundings.';
            }
            if(!isset($purchaseInvoice['price']) || abs((float) $purchaseInvoice['price']) < 0.01) {
                $result[$id]['missing_invoice_price'] = 'The invoice price must be a non-zero amount.';
            }
            if(!$purchaseInvoice['supplier_invoice_number']) {
                $result[$id]['missing_supplier_invoice_number'] = 'The supplier invoice number is mandatory for creating fundings.';
            }
            if(!$purchaseInvoice['emission_date']) {
                $result[$id]['missing_emission_date'] = 'The invoice emission date is mandatory for creating fundings.';
            }
            if(!$purchaseInvoice['due_date']) {
                $result[$id]['missing_due_date'] = 'The invoice due date is mandatory for creating fundings.';
            }

            $suppliershipBankAccount = $purchaseInvoice['suppliership_bank_account_id'];
            if(!$suppliershipBankAccount || !$suppliershipBankAccount['bank_account_id']) {
                $result[$id]['missing_suppliership_bank_account'] = 'The supplier bank account is mandatory for creating fundings.';
            }
            elseif(
                $purchaseInvoice['condo_id']
                && $purchaseInvoice['suppliership_id']
                && (
                    $suppliershipBankAccount['condo_id'] !== $purchaseInvoice['condo_id']
                    || $suppliershipBankAccount['suppliership_id'] !== $purchaseInvoice['suppliership_id']
                )
            ) {
                $result[$id]['invalid_suppliership_bank_account'] = 'The supplier bank account must belong to the invoice condominium and suppliership.';
            }

            if(
                $purchaseInvoice['condo_id']
                && !CondominiumBankAccount::search([
                        ['condo_id', '=', $purchaseInvoice['condo_id']],
                        ['bank_account_type', '=', 'bank_current']
                    ])->first()
            ) {
                $result[$id]['missing_condominium_bank_account'] = 'A current condominium bank account is mandatory for creating fundings.';
            }

            $suppliershipAccount = null;
            if($purchaseInvoice['condo_id'] && $purchaseInvoice['suppliership_id']) {
                $suppliershipAccount = Account::search([
                        ['condo_id', '=', $purchaseInvoice['condo_id']],
                        ['suppliership_id', '=', $purchaseInvoice['suppliership_id']],
                        ['operation_assignment', '=', 'suppliers_supplier']
                    ])
                    ->first();

                if(!$suppliershipAccount) {
                    $result[$id]['missing_suppliership_accounting_account'] = 'The supplier accounting account is mandatory for creating fundings.';
                }
            }
        }

        return $result;
    }

    protected static function policyCanCreateFundings($self): array {
        $result = static::policyCanPrepareFundings($self);

        $self->read([
                'condo_id',
                'accounting_entry_id',
                'suppliership_id'
            ]);

        foreach($self as $id => $purchaseInvoice) {
            if(isset($result[$id])) {
                continue;
            }

            if(!$purchaseInvoice['accounting_entry_id']) {
                $result[$id]['missing_accounting_entry'] = 'The accounting entry is mandatory for creating fundings.';
                continue;
            }

            $suppliershipAccount = Account::search([
                    ['condo_id', '=', $purchaseInvoice['condo_id']],
                    ['suppliership_id', '=', $purchaseInvoice['suppliership_id']],
                    ['operation_assignment', '=', 'suppliers_supplier']
                ])
                ->first();

            if(!$suppliershipAccount) {
                $result[$id]['missing_suppliership_accounting_account'] = 'The supplier accounting account is mandatory for creating fundings.';
                continue;
            }

            $accountingEntryLine = AccountingEntryLine::search([
                    ['condo_id', '=', $purchaseInvoice['condo_id']],
                    ['account_id', '=', $suppliershipAccount['id']],
                    ['accounting_entry_id', '=', $purchaseInvoice['accounting_entry_id']]
                ])
                ->first();

            if(!$accountingEntryLine) {
                $result[$id]['missing_suppliership_accounting_entry_line'] = 'The supplier accounting entry line is mandatory for creating fundings.';
            }
        }

        return $result;
    }

    protected static function doMarkValidated($self) {
        $self->read(['document_process_id']);
        foreach($self as $id => $purchaseInvoice) {
            if(!$purchaseInvoice['document_process_id']) {
                continue;
            }
            DocumentProcess::id($purchaseInvoice['document_process_id'])->transition('validate');
            // reset computed relation fields
            self::id($id)->update([
                    'document_process_status' => null,
                    'alert' => null
                ]);
        }
    }

    protected static function doMarkCompleted($self) {
        $self->read(['document_process_id']);
        foreach($self as $id => $purchaseInvoice) {
            if(!$purchaseInvoice['document_process_id']) {
                continue;
            }
            try {
                DocumentProcess::id($purchaseInvoice['document_process_id'])->transition('complete');
            }
            catch(\Exception $e) {
                // this should not occur (if so, check policy can_mark_complete)
                trigger_error("APP::PurchaseInvoice [{$id}] cannot be marked as completed: " . $e->getMessage(), EQ_REPORT_WARNING);
                // throw $e;
            }
            // reset computed relation fields
            self::id($id)->update(['document_process_status' => null]);
        }
    }

    protected static function doMarkCancelled($self) {
        $self->read(['document_process_id']);
        foreach($self as $id => $purchaseInvoice) {
            if(!$purchaseInvoice['document_process_id']) {
                continue;
            }

            if($purchaseInvoice['document_process_id']) {
                DocumentProcess::id($purchaseInvoice['document_process_id'])->transition('cancel');
            }
        }
    }

    protected static function doReverseValidated($self) {
        $self->read(['document_process_id']);
        foreach($self as $id => $purchaseInvoice) {
            if(!$purchaseInvoice['document_process_id']) {
                continue;
            }
            DocumentProcess::id($purchaseInvoice['document_process_id'])->transition('revert');
            // reset computed relation fields
            self::id($id)->update(['document_process_status' => null]);
        }
    }

    protected static function doReverseCompleted($self) {
        $self->read(['document_process_id']);
        foreach($self as $id => $purchaseInvoice) {
            if(!$purchaseInvoice['document_process_id']) {
                continue;
            }
            DocumentProcess::id($purchaseInvoice['document_process_id'])->transition('revert');
            // reset computed relation fields
            self::id($id)->update(['document_process_status' => null]);
        }
    }

    protected static function doRemove($self) {
        // #memo - status is checked in can_remove, but also here for consistency security
        $self->read(['status', 'document_process_id']);
        foreach($self as $id => $purchaseInvoice) {
            if($purchaseInvoice['status'] !== 'proforma') {
                throw new \Exception('cannot_remove_non_proforma', EQ_ERROR_NOT_ALLOWED);
                continue;
            }

            self::id($id)->delete();

            if($purchaseInvoice['document_process_id']) {
                DocumentProcess::id($purchaseInvoice['document_process_id'])
                    // #memo - this sets the DocumentProcess has_target_object to false
                    ->update(['document_invoice_id' => null])
                    ->do('remove');
            }
        }
    }

    protected static function policyCanRemove($self) {
        $result = [];
        $self->read(['status']);
        foreach($self as $id => $purchaseInvoice) {
            if($purchaseInvoice['status'] === 'proforma') {
                $result[$id] = [
                        'cannot_remove_non_proforma' => 'Only non-posted invoice can be removed.'
                    ];
                continue;
            }
        }
        return [];
    }

    /**
     * Check whether purchase invoices can be cancelled.
     *
     * Rules:
     * - Invoice must be in "posted" status.
     * - At least one related accounting entry must be validated.
     * - No accounting entry may contain cleared lines.
     *
     * Returns an array of policy violations indexed by invoice id.
     */
    protected static function policyCanCancel($self) {
        $result = [];

        $self->read([
                'status',
                'posting_date',
                'accounting_entries_ids' => ['status', 'has_cleared_lines'],
                'fiscal_period_id' => ['status', 'fiscal_year_status']
            ]);

        foreach($self as $id => $purchaseInvoice) {
            if($purchaseInvoice['status'] !== 'posted') {
                $result[$id] = [
                        'non_posted_invoice' => 'Only posted invoice can be cancelled or unlocked.'
                    ];
                continue;
            }

            if(!in_array($purchaseInvoice['fiscal_period_id']['status'], ['open', 'preclosed'], true)) {
                $result[$id] = [
                    'invalid_fiscal_period' => 'Cannot cancel Purchase Invoice on a non-open fiscal period.'
                ];
                continue;
            }

            if(!in_array($purchaseInvoice['fiscal_period_id']['fiscal_year_status'], ['preopen', 'open', 'preclosed'], true)) {
                $result[$id] = [
                    'invalid_fiscal_year' => 'Cannot post Purchase Invoice on a non-open fiscal year.'
                ];
                continue;
            }

            $has_validated = false;
            $has_cleared_lines = false;
            foreach($purchaseInvoice['accounting_entries_ids'] as $accounting_entry_id => $accountingEntry) {
                if($accountingEntry['status'] === 'validated') {
                    $has_validated = true;
                }
                if($accountingEntry['has_cleared_lines']) {
                    $has_cleared_lines = true;
                    break;
                }
            }
            if(!$has_validated) {
                $result[$id] = [
                        'non_validated_entry' => 'Only invoice with validated entry can be cancelled or unlocked.'
                    ];
            }
            if($has_cleared_lines) {
                $result[$id] = [
                        'has_cleared_lines' => 'Accounting entry has already been cleared.'
                    ];
            }
        }
        return $result;
    }

    protected static function policyCanUnlock($self): array {
        $result = [];

        $self->read([
                'status',
                'posting_date',
                'accounting_entries_ids' => ['status', 'has_cleared_lines'],
                'fiscal_period_id' => ['status', 'fiscal_year_status']
            ]);

        foreach($self as $id => $purchaseInvoice) {
            if($purchaseInvoice['status'] != 'posted') {
                $result[$id] = [
                    'invalid_status' => 'Purchase Invoice status must be posted.'
                ];
                continue;
            }

            if(!in_array($purchaseInvoice['fiscal_period_id']['status'], ['open', 'preclosed'], true)) {
                $result[$id] = [
                    'invalid_fiscal_period' => 'Cannot cancel Purchase Invoice on a non-open fiscal period.'
                ];
                continue;
            }

            if(!in_array($purchaseInvoice['fiscal_period_id']['fiscal_year_status'], ['preopen', 'open', 'preclosed'], true)) {
                $result[$id] = [
                    'invalid_fiscal_year' => 'Cannot post Purchase Invoice on a non-open fiscal year.'
                ];
                continue;
            }

            $has_validated = false;
            $has_cleared_lines = false;
            foreach($purchaseInvoice['accounting_entries_ids'] as $accounting_entry_id => $accountingEntry) {
                if($accountingEntry['status'] === 'validated') {
                    $has_validated = true;
                }
                if($accountingEntry['has_cleared_lines']) {
                    $has_cleared_lines = true;
                    break;
                }
            }
            if(!$has_validated) {
                $result[$id] = [
                        'non_validated_entry' => 'Only invoice with validated entry can be cancelled or unlocked.'
                    ];
            }
            if($has_cleared_lines) {
                $result[$id] = [
                        'has_cleared_lines' => 'Accounting entry has already been cleared.'
                    ];
            }

        }
        return $result;
    }

    public static function getPolicies(): array {
        return array_merge(parent::getPolicies(), [
            'can_assign_invoice_number' => [
                'description' => 'Checks that all required values are available and consistent for assigning the invoice number.',
                'function'    => 'policyCanAssignInvoiceNumber'
            ],
            'can_be_allocated' => [
                'description' => 'Verifies that an invoice can be allocated over its invoice line date ranges.',
                'function'    => 'policyCanBeAllocated'
            ],
            'can_cancel' => [
                'description' => 'Checks if the invoice can be cancelled.',
                'help'        => 'Ensures the (posted) invoice can be permanently cancelled: none of its accounting entries may be cleared, the invoice must not already be cancelled, and the fiscal period must allow cancellation.',
                'function'    => 'policyCanCancel'
            ],
            'can_unlock' => [
                'description' => 'Checks if the invoice can be unlocked.',
                'help'        => 'Ensures the (posted) invoice can be unlocked: none of its accounting entries may be cleared, the invoice must not already be cancelled, and the fiscal period must allow cancellation.',
                'function'    => 'policyCanUnlock'
            ],
            'can_remove' => [
                'description' => 'Checks if the invoice can be removed.',
                'help'        => 'Ensures the invoice is still a draft (proforma).',
                'function'    => 'policyCanRemove'
            ],
            'has_no_duplicate' => [
                'description' => 'Checks that no active document process uses a document with the same content.',
                'function'    => 'policyHasNoDuplicate'
            ],
            // policies relating to Document Process
            'can_mark_cancelled' => [
                'description' => 'Checks if the invoice processing can be cancelled.',
                'function'    => 'policyCanMarkCancelled'
            ],
            'can_mark_completed' => [
                'description' => 'Checks if the invoice processing can be marked as completed.',
                'function'    => 'policyCanMarkCompleted'
            ],
            'can_mark_validated' => [
                'description' => 'Checks if the invoice processing can be marked as validated.',
                'function'    => 'policyCanMarkValidated'
            ],
            'can_prepare_fundings' => [
                'description' => 'Checks that all prerequisites are available for preparing fundings.',
                'function'    => 'policyCanPrepareFundings'
            ],
            'can_create_fundings' => [
                'description' => 'Checks that the fundings can be created.',
                'function'    => 'policyCanCreateFundings'
            ]
        ]);
    }

    protected static function doCreateFundings($self) {
        $self->read([
                'condo_id', 'name', 'price', 'supplier_invoice_number', 'payment_reference', 'emission_date', 'due_date', 'has_mandate', 'has_payment_on_hold',
                'funding_id',
                'accounting_entry_id',
                'suppliership_id',
                'suppliership_bank_account_id' => ['bank_account_id']
            ]);

        foreach($self as $id => $purchaseInvoice) {

            // pass-1 : retrieve AEL from execution line, create a funding for the suppliership, and assign it to the AEL
            $suppliership_id = $purchaseInvoice['suppliership_id'];

            $suppliershipAccount = Account::search([
                    ['condo_id', '=', $purchaseInvoice['condo_id']],
                    ['suppliership_id', '=', $suppliership_id],
                    ['operation_assignment', '=', 'suppliers_supplier']
                ])
                ->first();

            $accountingEntryLine = AccountingEntryLine::search([
                    ['condo_id', '=', $purchaseInvoice['condo_id']],
                    ['account_id', '=', $suppliershipAccount['id']],
                    ['accounting_entry_id', '=', $purchaseInvoice['accounting_entry_id']]
                ])
                ->read([
                    'id',
                    'debit',
                    'credit',
                    'account_id' => ['suppliership_id', 'operation_assignment']
                ])
                ->first();

            // retrieve the condo's current account
            $bankAccount = CondominiumBankAccount::search([
                    ['condo_id', '=', $purchaseInvoice['condo_id']],
                    ['bank_account_type', '=', 'bank_current']
                ])
                ->first();

            // #memo - when importing historical data, we must be able to issue a funding in the past
            $issue_date = $purchaseInvoice['emission_date'];
            $due_date = $purchaseInvoice['due_date'];
            $funding_due_amount = -$purchaseInvoice['price'];

            $has_free_payment_reference = true;
            $free_payment_reference = $purchaseInvoice['supplier_invoice_number'];

            if(strlen($purchaseInvoice['payment_reference']) > 0) {
                $has_free_payment_reference = false;
                $payment_reference = $purchaseInvoice['payment_reference'];
            }

            $fundings = Funding::search([
                    ['condo_id', '=', $purchaseInvoice['condo_id']],
                    ['funding_type', '=', 'purchase_invoice'],
                    ['purchase_invoice_id', '=', $id]
                ])
                ->read(['due_amount']);

            foreach($fundings as $funding_id => $funding) {
                $funding_due_amount -= $funding['due_amount'];
            }

            if(abs($funding_due_amount) < 0.01) {
                continue;
            }

            $suppliershipFunding = Funding::create([
                    'condo_id'                          => $purchaseInvoice['condo_id'],
                    'description'                       => $purchaseInvoice['name'],
                    'funding_type'                      => 'purchase_invoice',
                    'purchase_invoice_id'               => $id,
                    'bank_account_id'                   => $bankAccount['id'],
                    'suppliership_id'                   => $purchaseInvoice['suppliership_id'],
                    'counterpart_bank_account_id'       => $purchaseInvoice['suppliership_bank_account_id']['bank_account_id'],
                    'accounting_account_id'             => $suppliershipAccount['id'],
                    'accounting_entry_line_id'          => $accountingEntryLine['id'],
                    'due_amount'                        => $funding_due_amount,
                    'is_paid'                           => false,
                    'issue_date'                        => $issue_date,
                    'due_date'                          => $due_date,
                    'payment_reference'                 => $payment_reference ?? null,
                    'has_free_payment_reference'        => $has_free_payment_reference,
                    'free_payment_reference'            => $free_payment_reference,
                    // relay flags
                    'has_mandate'                       => $purchaseInvoice['has_mandate'],
                    'has_payment_on_hold'               => $purchaseInvoice['has_payment_on_hold']
                ])
                ->first();

            // pass-2 : attempt to balance created suppliership Funding with pending fundings of opposite sign
            $sign = ($funding_due_amount >= 0) ? 1.0 : -1.0;

            // retrieve non-empty fundings relating to the targeted suppliership with opposite sign
            $fundings = Funding::search(
                    [
                        ['condo_id', '=', $purchaseInvoice['condo_id']],
                        ['accounting_account_id', '=', $suppliershipAccount['id']],
                        ['status', '<>', 'balanced'],
                        ['is_cancelled', '=', false],
                        // #memo - called amounts for fund requests are always positive
                        ['remaining_amount', ($sign > 0) ? '<' : '>', 0]
                    ],
                    ['sort' => ['issue_date' => 'asc']]
                )
                ->read(['remaining_amount', 'accounting_entry_line_id']);

            foreach($fundings as $funding_id => $funding) {
                if($suppliershipFunding['id'] === $funding_id) {
                    continue;
                }

                $delta = min(
                    abs($funding_due_amount),
                    abs($funding['remaining_amount'])
                );

                $signed_delta = round($sign * $delta, 2);

                $fundingAllocationA = FundingAllocation::create([
                        'condo_id'                  => $purchaseInvoice['condo_id'],
                        'amount'                    => -$signed_delta,
                        'receipt_date'              => $purchaseInvoice['emission_date'],
                        'origin_object_class'       => 'realestate\purchase\accounting\invoice\PurchaseInvoice',
                        'origin_object_id'          => $id,
                        'purchase_invoice_id'       => $id,
                        'accounting_entry_line_id'  => $accountingEntryLine['id'],
                        'funding_id'                => $funding_id
                    ])
                    ->first();

                $fundingAllocationB = FundingAllocation::create([
                        'condo_id'                  => $purchaseInvoice['condo_id'],
                        'amount'                    => $signed_delta,
                        'receipt_date'              => $purchaseInvoice['emission_date'],
                        'origin_object_class'       => 'realestate\purchase\accounting\invoice\PurchaseInvoice',
                        'origin_object_id'          => $id,
                        'purchase_invoice_id'       => $id,
                        'accounting_entry_line_id'  => $accountingEntryLine['id'],
                        'funding_id'                => $suppliershipFunding['id'],
                        'linked_payment_id'         => $fundingAllocationA['id']
                    ])
                    ->first();

                FundingAllocation::id($fundingAllocationA['id'])->update(['linked_payment_id' => $fundingAllocationB['id']]);

                Funding::id($funding_id)->do('refresh_status');

                // merge Matching if applicable
                if($funding['accounting_entry_line_id']) {
                    AccountingEntryLine::id($accountingEntryLine['id'])
                        ->do('attempt_match_with_line', ['accounting_entry_line_id' => $funding['accounting_entry_line_id']]);
                }

                $funding_due_amount -= $signed_delta;
                if(abs($funding_due_amount) < 0.01) {
                    break;
                }
            }

            Funding::id($suppliershipFunding['id'])->do('refresh_status');
            self::id($id)->update(['funding_id' => $suppliershipFunding['id']]);
        }
    }

    /**
     *
     * #memo - posting re-runs the validation controller because the invoice can be modified after its initial validation
     *
     */
    protected static function policyCanPost($self, $dispatch): array {
        $result = [];

        $self->read([
                'has_fund_usage',
                'fund_usage_lines_ids' => ['amount', 'fund_account_id' => ['operation_assignment']],
                'fiscal_period_id' => ['date_to']
            ]);

        foreach($self as $id => $purchaseInvoice) {
            try {
                \eQual::run('do', 'realestate_purchase_accounting_invoice_PurchaseInvoice_assert-valid', ['id' => $id]);
            }
            catch(\Exception $e) {
                trigger_error("APP::PurchaseInvoice [{$id}] cannot be posted because validation failed.", EQ_REPORT_WARNING);
                $result[$id] = [
                    'invalid_invoice' => 'Purchase Invoice must be valid before posting.'
                ];
                continue;
            }
            finally {
                // force the computed alert field to refresh after the validation attempt
                self::id($id)->update(['alert' => null]);
            }

            // symmetrical removal of the alerts (if any)
            $dispatch->cancel('purchase.accounting.invoice.insufficient_funds', static::class, $id);
            if($purchaseInvoice['has_fund_usage']) {
                foreach($purchaseInvoice['fund_usage_lines_ids'] as $fund_usage_line_id => $fundUsageLine) {
                    if(in_array($fundUsageLine['fund_account_id']['operation_assignment'], ['reserve_fund', 'special_reserve_fund'], true)) {
                        $account = \eQual::run('get', 'finance_accounting_Account_balance', [
                                'id'    => $fundUsageLine['fund_account_id']['id'],
                                'date'  => $purchaseInvoice['fiscal_period_id']['date_to']
                            ]);

                        $balance = $account['balance'];
                        if($balance > 0 || abs($balance) < $fundUsageLine['amount']) {
                            trigger_error("APP::Attempting to post a line on a Reserve fund ({$fundUsageLine['fund_account_id']['id']}) with balance {$balance} at date " . date('Y-m-d', $purchaseInvoice['fiscal_period_id']['date_to']) . ".", EQ_REPORT_WARNING);
                            $dispatch->dispatch('purchase.accounting.invoice.insufficient_funds', static::class, $id, 'important');
                            $result[$id] = [
                                'insufficient_funds' => 'Reserve fund balance is insufficient.'
                            ];
                            break;
                        }
                    }
                }
            }
        }

        return $result;
    }

    protected static function policyCanAssignInvoiceNumber($self): array {
        $result = [];
        $self->read([
                'condo_id',
                'emission_date',
                'fiscal_year_id' => ['id', 'condo_id', 'date_from', 'date_to'],
                'fiscal_period_id' => ['id', 'condo_id', 'fiscal_year_id', 'date_from', 'date_to']
            ]);

        foreach($self as $id => $purchaseInvoice) {
            if(!$purchaseInvoice['condo_id']) {
                $result[$id]['missing_condo_id'] = 'Condominium is mandatory for assigning the invoice number.';
            }
            if(!$purchaseInvoice['emission_date']) {
                $result[$id]['missing_emission_date'] = 'Emission date is mandatory for assigning the invoice number.';
            }
            if(!$purchaseInvoice['fiscal_year_id']) {
                $result[$id]['missing_fiscal_year_id'] = 'Fiscal year is mandatory for assigning the invoice number.';
            }
            elseif(
                $purchaseInvoice['emission_date'] < $purchaseInvoice['fiscal_year_id']['date_from']
                || $purchaseInvoice['emission_date'] > $purchaseInvoice['fiscal_year_id']['date_to']
            ) {
                $result[$id]['invalid_fiscal_year_for_emission_date'] = 'Fiscal year must match the condominium and contain the emission date.';
            }
            if(!$purchaseInvoice['fiscal_period_id']) {
                $result[$id]['missing_fiscal_period_id'] = 'Fiscal period is mandatory for assigning the invoice number.';
            }
            elseif(
                $purchaseInvoice['fiscal_period_id']['fiscal_year_id'] !== $purchaseInvoice['fiscal_year_id']['id']
                || $purchaseInvoice['emission_date'] < $purchaseInvoice['fiscal_period_id']['date_from']
                || $purchaseInvoice['emission_date'] > $purchaseInvoice['fiscal_period_id']['date_to']
            ) {
                $result[$id]['invalid_fiscal_period_for_emission_date'] = 'Fiscal period must match the condominium and fiscal year, and contain the emission date.';
            }
        }

        return $result;
    }


    /**
     * Checks that allocation ranges are complete and that no part of the invoice is assigned to a non-open fiscal period (or fiscal year).
     */
    protected static function policyCanBeAllocated($self) {
        $result = [];
        $self->read([
                'emission_date',
                'posting_date',
                'has_date_range',
                'date_from',
                'date_to',
                'condo_id',
                'fiscal_period_id' => ['date_from', 'date_to'],
                'invoice_lines_ids' => ['has_date_range', 'date_from', 'date_to']
            ]);
        foreach($self as $id => $invoice) {

            $map_period_allocation_dates = [];

            foreach($invoice['invoice_lines_ids'] as $invoice_line_id => $invoiceLine) {
                if($invoiceLine['has_date_range']) {
                    if(!isset($invoiceLine['date_from']) || $invoiceLine['date_from'] <= 0) {
                        $result[$id] = [
                            'missing_invoice_line_date_from' => "Invoice line {$invoice_line_id} requires a start date."
                        ];
                        continue 2;
                    }

                    if(!isset($invoiceLine['date_to']) || $invoiceLine['date_to'] <= 0) {
                        $result[$id] = [
                            'missing_invoice_line_date_to' => "Invoice line {$invoice_line_id} requires an end date."
                        ];
                        continue 2;
                    }

                    if($invoiceLine['date_from'] > $invoiceLine['date_to']) {
                        $result[$id] = [
                            'invalid_invoice_line_date_range' => "Invoice line {$invoice_line_id} has an invalid date range."
                        ];
                        continue 2;
                    }

                    $date_from = $invoiceLine['date_from'];
                    $date_to = $invoiceLine['date_to'];
                }
                elseif($invoice['posting_date']) {
                    $date_from = $date_to = $invoice['posting_date'];
                }
                else {
                    $date_from = $date_to = $invoice['emission_date'];
                }

                $period_allocation_dates = self::computePeriodAllocationDates($date_from, $date_to, $invoice['condo_id']);
                if(empty($period_allocation_dates)) {
                    $result[$id] = [
                        'invalid_posting_dates' => "Unable to generate allocation dates for invoice line {$invoice_line_id}."
                    ];
                    continue 2;
                }

                foreach($period_allocation_dates as $date) {
                    $map_period_allocation_dates[$date] = true;
                }
            }

            // for each date, which should correspond to a fiscal period, check the status of the period and corresponding fiscal year
            foreach(array_keys($map_period_allocation_dates) as $date) {
                $fiscalPeriod = FiscalPeriod::search([['date_from', '=', $date], ['condo_id', '=', $invoice['condo_id']]])
                    ->read(['status', 'fiscal_year_id' => ['id', 'status']])
                    ->first();
                if(!$fiscalPeriod) {
                    $result[$id] = [
                        'invalid_allocation_fiscal_period' => 'Fiscal period targeted by the posting date(s) is missing.'
                    ];
                    trigger_error("APP::Attempting to assign (partly or full) a purchase invoice with no matching fiscal period for date " . date('Y-m-d', $date) . ".", EQ_REPORT_WARNING);
                    break;
                }
                if($fiscalPeriod['status'] === 'closed') {
                    $result[$id] = [
                        'invalid_allocation_fiscal_period' => 'At least one fiscal period targeted by the invoice allocation is closed.'
                    ];
                    trigger_error("APP::Attempting to assign (partly or full) a purchase invoice on closed fiscal period for date " . date('Y-m-d', $date) . ".", EQ_REPORT_WARNING);
                    break;
                }
                if(!$fiscalPeriod['fiscal_year_id'] || !in_array($fiscalPeriod['fiscal_year_id']['status'], ['preopen', 'open', 'preclosed'], true)) {
                    $result[$id] = [
                        'invalid_allocation_fiscal_year' => 'At least one fiscal year targeted by the invoice allocated is in a non-writable state.'
                    ];
                    trigger_error("APP::Attempting to assign (partly or full) a purchase invoice on non-open fiscal year {$fiscalPeriod['fiscal_year_id']['id']} for date " . date('Y-m-d', $date) . ".", EQ_REPORT_WARNING);
                    break;
                }
            }
        }
        return $result;
    }

    private static function computePeriodAllocationDates($date_from, $date_to, $condo_id) {
        $result = [];
        $fiscalPeriods = FiscalPeriod::search(
                [
                    ['condo_id', '=', $condo_id],
                    ['date_from', '<=', $date_to],
                    ['date_to', '>=', $date_from]
                ],
                ['sort' => ['date_from' => 'asc']]
            )
            ->read(['date_from', 'date_to', 'fiscal_year_id' => ['id', 'name', 'status']])
            ->get();

        if(empty($fiscalPeriods)) {
            trigger_error('APP::Missing required fiscal periods for assigning (partly or full) a purchase invoice.', EQ_REPORT_WARNING);
            return [];
        }

        $expected_date = $date_from;

        foreach($fiscalPeriods as $fiscalPeriod) {
            if($fiscalPeriod['date_to'] < $expected_date) {
                continue;
            }

            if($fiscalPeriod['date_from'] > $expected_date) {
                trigger_error('APP::Missing required period for assigning (partly or full) a purchase invoice.', EQ_REPORT_WARNING);
                return [];
            }

            $result[] = $fiscalPeriod['date_from'];

            if($fiscalPeriod['date_to'] >= $date_to) {
                return $result;
            }

            $expected_date = $fiscalPeriod['date_to'] + 86400;
        }

        trigger_error('APP::Missing required period for assigning (partly or full) a purchase invoice.', EQ_REPORT_WARNING);
        return [];
    }

    protected static function onbeforePost($self) {
        $self
            ->do('generate_accounting_entries')
            ->do('assign_invoice_number')
            ->do('validate_accounting_entries')
            ->do('create_fundings');
    }

    protected static function onafterPost($self) {
        $self->read(['document_process_id', 'has_payment_on_hold', 'has_mandate', 'fundings_ids' => ['is_sent', 'remaining_amount']]);

        foreach($self as $id => $invoice) {

            // sync document process
            try {
                if($invoice['document_process_id']) {
                    $dp = DocumentProcess::id($invoice['document_process_id']);

                    $documentProcess = $dp->read(['status'])->first();
                    $status = $documentProcess['status'];

                    if($status !== 'integrated') {

                        if($status !== 'validated') {
                            $dp->update(['status' => 'validated']);
                        }

                        $dp->transition('integrate');
                    }
                }
            }
            catch(\Exception $e) {
                trigger_error('APP::Unable to integrate document process for posted purchase invoice ' . $id . ': ' . $e->getMessage(), EQ_REPORT_WARNING);
            }

            // generate SEPA if required
            try {
                if(!$invoice['has_payment_on_hold'] && !$invoice['has_mandate']) {
                    foreach($invoice['fundings_ids'] as $funding_id => $funding) {
                        if($funding['is_sent']) {
                            continue;
                        }
                        if($funding['remaining_amount'] >= 0.0) {
                            continue;
                        }
                        \eQual::run('do', 'sale_pay_Funding_generate-sepa', ['id' => $funding_id]);
                    }
                }
            }
            catch(\Exception $e) {
                trigger_error('APP::Unable to generate SEPA for posted purchase invoice ' . $id . ': ' . $e->getMessage(), EQ_REPORT_WARNING);
            }

            // reset computed relation fields
            try {
                Funding::ids($invoice['fundings_ids']->ids())->update(['name' => null]);

                self::id($id)->update([
                        'document_process_status' => null,
                        'alert' => null,
                        'name'  => null
                    ]);
            }
            catch(\Exception $e) {
                trigger_error('APP::Unable to reset computed fields for posted purchase invoice ' . $id . ': ' . $e->getMessage(), EQ_REPORT_WARNING);
            }

            // update document name
            try {
                $postedInvoice = self::id($id)
                    ->read(['name', 'document_id', 'emission_date', 'suppliership_id' => ['code']])
                    ->first();

                if($postedInvoice['document_id']) {
                    Document::id($postedInvoice['document_id'])
                        ->update([
                            'name' => $postedInvoice['name']
                                . ' - ' . $postedInvoice['suppliership_id']['code']
                                . ' - ' . date('Y-m-d', $postedInvoice['emission_date'])
                        ]);
                }
            }
            catch(\Exception $e) {
                trigger_error('APP::Unable to update document name for posted purchase invoice ' . $id . ': ' . $e->getMessage(), EQ_REPORT_WARNING);
            }
        }
    }

    protected static function onrevertAlert($self) {
        $self->read(['document_process_id']);
        foreach($self as $id => $purchaseInvoice) {
            if(!$purchaseInvoice['document_process_id']) {
                continue;
            }
            DocumentProcess::id($purchaseInvoice['document_process_id'])
                ->update(['alert' => null]);
        }
    }

    protected static function onupdateHasDateRange($self, $values) {
        $self->read(['invoice_lines_ids']);
        foreach($self as $id => $purchaseInvoice) {
            PurchaseInvoiceLine::ids($purchaseInvoice['invoice_lines_ids'])
                ->update(['has_date_range' => $values['has_date_range']]);
        }
    }

    protected static function onupdateDateFrom($self, $values) {
        $self->read(['invoice_lines_ids']);
        foreach($self as $id => $purchaseInvoice) {
            PurchaseInvoiceLine::ids($purchaseInvoice['invoice_lines_ids'])
                ->update(['date_from' => $values['date_from']]);
        }
    }

    protected static function onupdateDateTo($self, $values) {
        $self->read(['invoice_lines_ids']);
        foreach($self as $id => $purchaseInvoice) {
            PurchaseInvoiceLine::ids($purchaseInvoice['invoice_lines_ids'])
                ->update(['date_to' => $values['date_to']]);
        }
    }

    /**
     * Cascade change to related DocumentProcess & Document
     */
    protected static function onupdateCondoId($self) {
        $self->read(['condo_id', 'document_process_id', 'document_id']);

        foreach($self as $id => $purchaseInvoice) {
            if($purchaseInvoice['document_process_id']) {
                DocumentProcess::id($purchaseInvoice['document_process_id'])
                    ->update(['condo_id' => $purchaseInvoice['condo_id']]);
            }
            if($purchaseInvoice['document_id']) {
                Document::id($purchaseInvoice['document_id'])
                    ->update(['condo_id' => $purchaseInvoice['condo_id']]);
            }

            // attempt to automatically assign the condominium's primary bank account
            $bankAccount = CondominiumBankAccount::search([
                    ['condo_id', '=', $purchaseInvoice['condo_id']],
                    ['bank_account_type', '=', 'bank_current'],
                    ['is_primary', '=', true]
                ])
                ->first();

            if($bankAccount) {
                self::id($id)->update(['condo_bank_account_id' => $bankAccount['id']]);
            }
        }

    }

    protected static function onupdateSuppliershipId($self) {
        $self->read(['condo_id', 'suppliership_id']);

        foreach($self as $id => $purchaseInvoice) {
            // attempt to automatically assign the supplier's primary bank account
            $bankAccount = SuppliershipBankAccount::search([
                    ['suppliership_id', '=', $purchaseInvoice['suppliership_id']],
                    ['is_primary', '=', true]
                ])
                ->first();

            if($bankAccount) {
                self::id($id)->update(['suppliership_bank_account_id' => $bankAccount['id']]);
            }
        }
    }

    protected static function onupdateSuppliershipBankAccountId($self) {
        /*
        $self->read(['condo_id', 'document_process_id', 'document_id', 'suppliership_bank_account_id']);

            if($purchaseInvoice['document_process_id']) {
                DocumentProcess::id($purchaseInvoice['document_process_id'])
                    ->update(['condo_id' => $purchaseInvoice['condo_id']]);
            }
            if($purchaseInvoice['document_id']) {
                Document::id($purchaseInvoice['document_id'])
                    ->update(['condo_id' => $purchaseInvoice['condo_id']]);
            }
        foreach($self as $id => $purchaseInvoice) {
            // attempt to automatically assign the supplier's primary bank account
            $bankAccount = SuppliershipBankAccount::search([
                    ['suppliership_id', '=', $purchaseInvoice['suppliership_id']],
                    ['is_primary', '=', true]
                ])
                ->first();

            if($bankAccount) {
                self::id($id)->update(['suppliership_bank_account_id' => $bankAccount['id']]);
            }
        }
        */
        // #todo - mettre à jour le document lié aussi
    }


    /**
     * Generates the initial accounting entry.
     *
     * The accounting entry created is meant to be instantly validated (with invoice validation action).
     *
     * This method is called within the `onbeforeInvoice` callback
     * which calls:
     * - generate_accounting_entries
     * - assign_invoice_number
     * - validate_accounting_entries
     */
    protected static function doGenerateAccountingEntries($self) {
        $self->read([
                'id', 'condo_id', 'price', 'description',
                'invoice_type',
                'emission_date', 'posting_date', 'has_date_range', 'date_from', 'date_to',
                'has_instant_reinvoice',
                'has_fund_usage',
                'fiscal_year_id',
                'fiscal_period_id' => ['date_from', 'date_to'],
                'accounting_entries_ids',
                'suppliership_id',
                'invoice_lines_ids' => [
                    'expense_account_id',
                    'description',
                    'price',
                    'has_date_range',
                    'date_from',
                    'date_to',
                    'is_private_expense',
                    'has_instant_reinvoice',
                    'owner_share',
                    'tenant_share',
                    'ownership_id',
                    'property_lot_id'
                ],
                'fund_usage_lines_ids' => [
                    'amount',
                    'fund_account_id',
                    'expense_account_id',
                    'description'
                ]
            ]);

        foreach($self as $id => $invoice) {
            // remove existing pending accounting entries, if any (there should be none)
            AccountingEntry::search([
                    ['status', '=', 'pending'],
                    ['purchase_invoice_id', '=', $id],
                    ['condo_id', '=', $invoice['condo_id']]
                ])
                ->delete(true);

            if($invoice['has_date_range']) {
                $date_from = $invoice['date_from'];
                $date_to = $invoice['date_to'];
            }
            elseif($invoice['posting_date']) {
                $date_from = $date_to = $invoice['posting_date'];
            }
            else {
                $date_from = $date_to = $invoice['emission_date'];
            }

            $allocation_date_from = $invoice['fiscal_period_id']['date_from'];
            $allocation_date_to = $invoice['fiscal_period_id']['date_to'];

            if($invoice['has_date_range']) {
                $intersect_from = max($allocation_date_from, $invoice['date_from']);
                $intersect_to = min($allocation_date_to, $invoice['date_to']);
                if($intersect_from <= $intersect_to) {
                    $allocation_date_from = $intersect_from;
                    $allocation_date_to = $intersect_to;
                }
            }

            // retrieve journal dedicated to purchases
            $journal = Journal::search([['condo_id', '=', $invoice['condo_id']], ['journal_type', '=', 'PURC']])->first();
            if(!$journal) {
                trigger_error("APP::unable to find a match for journal PUR for condominium {$invoice['condo_id']}", EQ_REPORT_ERROR);
                throw new \Exception("missing_mandatory_journal", EQ_ERROR_INVALID_CONFIG);
            }

            // retrieve accounts for private expenses
            $privateExpenseAccount = Account::search([['condo_id', '=', $invoice['condo_id']], ['operation_assignment', '=', 'private_expenses']])
                ->read(['id', 'name'])
                ->first();

            if(!$privateExpenseAccount) {
                trigger_error("APP::unable to find a match for private_expense account for condominium {$invoice['condo_id']}", EQ_REPORT_ERROR);
                throw new \Exception("missing_mandatory_journal", EQ_ERROR_INVALID_CONFIG);
            }

            // #memo - use of the `reinvoiced_private_expense_account` has been deprecated


            // #memo - a Misc Operation can be unlocked and therefore have several accounting entries (@see `accounting_entries_ids`)
            /*
            $accountingEntry = AccountingEntry::search([
                    ['status', '=', 'pending'],
                    ['origin_object_class', '=', 'realestate\purchase\accounting\invoice\PurchaseInvoice'],
                    ['origin_object_id', '=', $id]
                ])
                ->first();
            */

            // create the accounting entry for the purchase invoice
            $accountingEntry = AccountingEntry::create([
                    'condo_id'              => $invoice['condo_id'],
                    'journal_id'            => $journal['id'],
                    'fiscal_year_id'        => $invoice['fiscal_year_id'],
                    // #memo - if necessary, entry_date will be reassigned based on selected fiscal year and matching period (so that dates remain in ascending order)
                    'entry_date'            => $invoice['emission_date'],
                    'origin_object_class'   => self::getType(),
                    'origin_object_id'      => $id,
                    'purchase_invoice_id'   => $id
                ])
                ->first();

            self::id($id)->update(['accounting_entry_id' => $accountingEntry['id']]);

            // map for keeping track of deferred/scheduled accounting entries, with periods date_from as key
            $map_planned_accounting_entries = [];

            $suppliershipAccount = Account::search([
                    ['condo_id', '=', $invoice['condo_id']],
                    ['suppliership_id', '=', $invoice['suppliership_id']],
                    ['operation_assignment', '=', 'suppliers_supplier']
                ])
                ->first();

            if(!$suppliershipAccount) {
                throw new \Exception('missing_suppliership_accounting_account', EQ_ERROR_INVALID_PARAM);
            }

            // 1) create the credit line on the supplier account
            AccountingEntryLine::create([
                    'condo_id'              => $invoice['condo_id'],
                    'accounting_entry_id'   => $accountingEntry['id'],
                    'description'           => $invoice['description'],
                    'account_id'            => $suppliershipAccount['id'],
                    'debit'                 => ($invoice['price'] > 0.0) ? 0.0 : abs($invoice['price']),
                    'credit'                => ($invoice['price'] > 0.0) ? abs($invoice['price']) : 0.0
                ]);


            // 2) create entry lines for reserve funds use, if any
            // #memo - reserve fund use is always considered for a single date
            if($invoice['has_fund_usage']) {
                $fund_usage_allocation_date = $invoice['posting_date'] ?: $invoice['emission_date'];

                foreach($invoice['fund_usage_lines_ids'] as $usage_line_id => $fundUsageLine) {
                    // pay with reserve fund : create the debit line on the reserve fund
                    AccountingEntryLine::create([
                            'condo_id'              => $invoice['condo_id'],
                            'accounting_entry_id'   => $accountingEntry['id'],
                            'description'           => $fundUsageLine['description'] ?? $invoice['description'],
                            'account_id'            => $fundUsageLine['fund_account_id'],
                            'fund_usage_line_id'    => $usage_line_id,
                            'allocation_date_from'  => $fund_usage_allocation_date,
                            'allocation_date_to'    => $fund_usage_allocation_date,
                            'debit'                 => ($fundUsageLine['amount'] > 0.0) ? abs($fundUsageLine['amount']) : 0.0,
                            'credit'                => ($fundUsageLine['amount'] > 0.0) ? 0.0 : abs($fundUsageLine['amount'])
                        ]);

                    // cancel the expense : create the credit line on the expense account (use of reserve fund)
                    AccountingEntryLine::create([
                            'condo_id'              => $invoice['condo_id'],
                            'accounting_entry_id'   => $accountingEntry['id'],
                            'description'           => $fundUsageLine['description'] ?? $invoice['description'],
                            'account_id'            => $fundUsageLine['expense_account_id'],
                            'fund_usage_line_id'    => $usage_line_id,
                            'allocation_date_from'  => $fund_usage_allocation_date,
                            'allocation_date_to'    => $fund_usage_allocation_date,
                            'debit'                 => ($fundUsageLine['amount'] > 0.0) ? 0.0 : abs($fundUsageLine['amount']),
                            'credit'                => ($fundUsageLine['amount'] > 0.0) ? abs($fundUsageLine['amount']) : 0.0
                        ]);

                }
            }

            // 3) create entry lines for private expenses, if any, and keep track of what should be taken into account by the working capital

            // delete any previously created pending MiscOperation
            MiscOperation::search(['purchase_invoice_id', '=', $id])->delete(true);

            // #memo - in case of a private expense, only first date is used for accounting
            $private_expense_allocation_date = $invoice['posting_date'] ?: $invoice['emission_date'];

            foreach($invoice['invoice_lines_ids'] as $invoice_line_id => $invoiceLine) {
                if($invoiceLine['is_private_expense']) {
                    $ownershipAccount = Account::search([
                            ['condo_id', '=', $invoice['condo_id']],
                            ['ownership_id', '=', $invoiceLine['ownership_id']],
                            ['operation_assignment', '=', 'co_owners_owner_working_fund']
                        ])
                        ->first();

                    if(!$ownershipAccount) {
                        throw new \Exception('missing_ownership_accounting_account', EQ_ERROR_INVALID_PARAM);
                    }

                    // create the debit line on the private expense account
                    AccountingEntryLine::create([
                            'condo_id'                  => $invoice['condo_id'],
                            'accounting_entry_id'       => $accountingEntry['id'],
                            'description'               => $invoiceLine['description'],
                            'account_id'                => $privateExpenseAccount['id'],
                            'purchase_invoice_line_id'  => $invoice_line_id,
                            'allocation_date_from'      => $private_expense_allocation_date,
                            'allocation_date_to'        => $private_expense_allocation_date,
                            'debit'                     => ($invoiceLine['price'] > 0.0) ? abs($invoiceLine['price']) : 0.0,
                            'credit'                    => ($invoiceLine['price'] > 0.0) ? 0.0 : abs($invoiceLine['price'])
                        ]);

                    if($invoiceLine['has_instant_reinvoice']) {
                        // #todo - il faut émettre quelque chose ici (facture de vente ou autre)
                        // with immediate la valider directement pour que les écritures soient dans la compta
                        // sinon il n'y a rien qui demande au ownership le paiement

                        $saleJournal = Journal::search([
                                ['condo_id', '=', $invoice['condo_id']],
                                ['journal_type', '=', 'SALE']
                            ])
                            ->first();

                        $miscOperation = MiscOperation::create([
                                'condo_id'              => $invoice['condo_id'],
                                'description'           => 'Refacturation ' . $invoice['description'],
                                'purchase_invoice_id'   => $id,
                                'journal_id'            => $saleJournal['id'],
                                'posting_date'          => $invoice['posting_date']
                            ])
                            ->first();

                        // create the debit line on the ownership account
                        MiscOperationLine::create([
                                'condo_id'                  => $invoice['condo_id'],
                                'misc_operation_id'         => $miscOperation['id'],
                                'description'               => $invoice['description'],
                                'account_id'                => $ownershipAccount['id'],
                                'debit'                     => ($invoiceLine['price'] > 0.0) ? abs($invoiceLine['price']) : 0.0,
                                'credit'                    => ($invoiceLine['price'] > 0.0) ? 0.0 : abs($invoiceLine['price'])
                            ]);

                        // create the credit line on the private expense - we must force the ownership_id and property_lot_id
                        MiscOperationLine::create([
                                'condo_id'                  => $invoice['condo_id'],
                                'misc_operation_id'         => $miscOperation['id'],
                                'is_private_expense'        => true,
                                'description'               => $invoice['description'],
                                'account_id'                => $privateExpenseAccount['id'],
                                'debit'                     => ($invoiceLine['price'] > 0.0) ? 0.0 : abs($invoiceLine['price']),
                                'credit'                    => ($invoiceLine['price'] > 0.0) ? abs($invoiceLine['price']) : 0.0,
                                'ownership_id'              => $invoiceLine['ownership_id'],
                                'property_lot_id'           => $invoiceLine['property_lot_id'],
                                'owner_share'               => $invoiceLine['owner_share'],
                                'tenant_share'              => $invoiceLine['tenant_share']
                            ]);

                    }

                }
            }

            // Initial entry lines can include a gross expense line and correction lines on the same account/source.
            // Queue them, to be able to limit useless lines in expense summaries by creating only lines with net amount.
            $map_accounting_entry_lines = [];

            $add_accounting_entry_line = function($values) use (&$map_accounting_entry_lines) {
                $group_key = implode(':', [
                    $values['accounting_entry_id'],
                    $values['account_id'],
                    $values['purchase_invoice_line_id'] ?? 0
                ]);

                if(!isset($map_accounting_entry_lines[$group_key])) {
                    $map_accounting_entry_lines[$group_key] = $values;
                    $map_accounting_entry_lines[$group_key]['debit'] = 0.0;
                    $map_accounting_entry_lines[$group_key]['credit'] = 0.0;
                }

                $map_accounting_entry_lines[$group_key]['debit'] = round(
                    $map_accounting_entry_lines[$group_key]['debit'] + (float) $values['debit'],
                    4
                );
                $map_accounting_entry_lines[$group_key]['credit'] = round(
                    $map_accounting_entry_lines[$group_key]['credit'] + (float) $values['credit'],
                    4
                );
            };

            $deferredExpensesAccount = null;
            $accruedExpensesAccount = null;

            // 4) create common expense lines using each invoice line's allocation range
            foreach($invoice['invoice_lines_ids'] as $invoice_line_id => $invoiceLine) {
                if($invoiceLine['is_private_expense']) {
                    continue;
                }

                if($invoiceLine['has_date_range']) {
                    $date_from = $invoiceLine['date_from'];
                    $date_to = $invoiceLine['date_to'];
                }
                elseif($invoice['posting_date']) {
                    $date_from = $date_to = $invoice['posting_date'];
                }
                else {
                    $date_from = $date_to = $invoice['emission_date'];
                }

                $allocation_date_from = $invoice['fiscal_period_id']['date_from'];
                $allocation_date_to = $invoice['fiscal_period_id']['date_to'];

                $intersect_from = max($allocation_date_from, $date_from);
                $intersect_to = min($allocation_date_to, $date_to);
                if($intersect_from <= $intersect_to) {
                    $allocation_date_from = $intersect_from;
                    $allocation_date_to = $intersect_to;
                }

                // single date: create the debit line on the expense account
                if($date_from === $date_to) {
                    AccountingEntryLine::create([
                            'condo_id'                  => $invoice['condo_id'],
                            'accounting_entry_id'       => $accountingEntry['id'],
                            'description'               => $invoiceLine['description'],
                            'account_id'                => $invoiceLine['expense_account_id'],
                            'purchase_invoice_line_id'  => $invoice_line_id,
                            'allocation_date_from'      => $allocation_date_from,
                            'allocation_date_to'        => $allocation_date_to,
                            'debit'                     => ($invoiceLine['price'] > 0.0) ? abs($invoiceLine['price']) : 0.0,
                            'credit'                    => ($invoiceLine['price'] > 0.0) ? 0.0 : abs($invoiceLine['price'])
                        ]);
                    continue;
                }

                // date range within posting period: only add the debit line
                if($date_from >= $invoice['fiscal_period_id']['date_from'] && $date_to <= $invoice['fiscal_period_id']['date_to']) {
                    $description = $invoiceLine['description'];
                    $description .= ' (' . date('Y-m-d', $allocation_date_from) . ' - ' . date('Y-m-d', $allocation_date_to) . ')';

                    AccountingEntryLine::create([
                            'condo_id'                  => $invoice['condo_id'],
                            'accounting_entry_id'       => $accountingEntry['id'],
                            'description'               => $description,
                            'account_id'                => $invoiceLine['expense_account_id'],
                            'purchase_invoice_line_id'  => $invoice_line_id,
                            'allocation_date_from'      => $allocation_date_from,
                            'allocation_date_to'        => $allocation_date_to,
                            'debit'                     => ($invoiceLine['price'] > 0.0) ? abs($invoiceLine['price']) : 0.0,
                            'credit'                    => ($invoiceLine['price'] > 0.0) ? 0.0 : abs($invoiceLine['price'])
                        ]);
                    continue;
                }

                // date range across several periods: split the expense and lazily create planned entries
                $total_days = ( ($date_to - $date_from) / 86400 ) + 1;
                $period_allocation_dates = self::computePeriodAllocationDates($date_from, $date_to, $invoice['condo_id']);

                if(!$deferredExpensesAccount) {
                    $deferredExpensesAccount = Account::search([
                            ['condo_id', '=', $invoice['condo_id']],
                            ['operation_assignment', '=', 'deferred_expenses']
                        ])
                        ->first();

                    if(!$deferredExpensesAccount) {
                        throw new \Exception("missing_mandatory_deferred_expenses_account", EQ_ERROR_INVALID_CONFIG);
                    }
                }

                if(!$accruedExpensesAccount) {
                    $accruedExpensesAccount = Account::search([
                            ['condo_id', '=', $invoice['condo_id']],
                            ['operation_assignment', '=', 'accrued_expenses']
                        ])
                        ->first();

                    if(!$accruedExpensesAccount) {
                        throw new \Exception("missing_mandatory_accrued_expenses_account", EQ_ERROR_INVALID_CONFIG);
                    }
                }

                $total_amount = round($invoiceLine['price'], 2);
                $remaining_amount = $total_amount;

                for($i = 0, $n = count($period_allocation_dates); $i < $n; ++$i) {
                    $period_date_from = $period_allocation_dates[$i];
                    $period_date_to = ($i+1 < $n) ? ($period_allocation_dates[$i+1] - 86400) : $date_to;

                    $is_posting_period = (
                        $period_date_from <= $invoice['fiscal_period_id']['date_to']
                        && $period_date_from >= $invoice['fiscal_period_id']['date_from']
                    );

                    $description = $invoiceLine['description'];
                    $description .= ' (' . date('Y-m-d', $allocation_date_from) . ' - ' . date('Y-m-d', $allocation_date_to) . ')';

                    // first date of the allocation range
                    if($i == 0) {
                        $add_accounting_entry_line([
                                'condo_id'                  => $invoice['condo_id'],
                                'accounting_entry_id'       => $accountingEntry['id'],
                                'description'               => $description,
                                'account_id'                => $invoiceLine['expense_account_id'],
                                'purchase_invoice_line_id'  => $invoice_line_id,
                                'allocation_date_from'      => $allocation_date_from,
                                'allocation_date_to'        => $allocation_date_to,
                                'debit'                     => ($invoiceLine['price'] > 0.0) ? abs($invoiceLine['price']) : 0.0,
                                'credit'                    => ($invoiceLine['price'] > 0.0) ? 0.0 : abs($invoiceLine['price'])
                            ]);
                    }

                    if($i == $n-1) {
                        $amount = round($remaining_amount, 2);
                    }
                    else {
                        $intersect_from = max($date_from, $period_date_from);
                        $intersect_to = min($date_to, $period_date_to);

                        $intersect_days = ( ($intersect_to - $intersect_from) / 86400 ) + 1;
                        $ratio = $intersect_days / $total_days;
                        $amount = round($total_amount * $ratio, 2);
                        $remaining_amount = round($remaining_amount - $amount, 2);
                    }

                    // no accrual/deferral entry is required for the posting period
                    if($is_posting_period) {
                        continue;
                    }

                    $adjustmentAccount = ($period_date_from < $invoice['fiscal_period_id']['date_from'])
                        ? $accruedExpensesAccount
                        : $deferredExpensesAccount;

                    // create accrual/deferral lines on the initial entry
                    $add_accounting_entry_line([
                            'condo_id'                  => $invoice['condo_id'],
                            'accounting_entry_id'       => $accountingEntry['id'],
                            'description'               => $description,
                            'account_id'                => $adjustmentAccount['id'],
                            'purchase_invoice_line_id'  => $invoice_line_id,
                            'allocation_date_from'      => $allocation_date_from,
                            'allocation_date_to'        => $allocation_date_to,
                            'debit'                     => ($amount > 0.0) ? abs($amount) : 0.0,
                            'credit'                    => ($amount > 0.0) ? 0.0 : abs($amount)
                        ]);

                    $add_accounting_entry_line([
                            'condo_id'                  => $invoice['condo_id'],
                            'accounting_entry_id'       => $accountingEntry['id'],
                            'description'               => $description,
                            'account_id'                => $invoiceLine['expense_account_id'],
                            'purchase_invoice_line_id'  => $invoice_line_id,
                            'allocation_date_from'      => $allocation_date_from,
                            'allocation_date_to'        => $allocation_date_to,
                            'debit'                     => ($amount > 0.0) ? 0.0 : abs($amount),
                            'credit'                    => ($amount > 0.0) ? abs($amount) : 0.0
                        ]);

                    $plannedFiscalYear = FiscalYear::search([['condo_id', '=', $invoice['condo_id']], ['date_from', '<=', $period_date_from], ['date_to', '>=', $period_date_from]])->first();

                    if(!$plannedFiscalYear) {
                        throw new \Exception("missing_mandatory_matching_fiscal_year", EQ_ERROR_INVALID_CONFIG);
                    }

                    $planned_allocation_date_from = max($date_from, $period_date_from);
                    $planned_allocation_date_to = min($date_to, $period_date_to);

                    // Prior-period entries are posted on the first allocation date, while later entries
                    // are posted on the first date of their fiscal period.
                    $planned_entry_date = ($period_date_from < $invoice['fiscal_period_id']['date_from'])
                        ? $planned_allocation_date_from
                        : $period_date_from;

                    // Lines can start on different dates within the same prior fiscal period. Group them
                    // only when their resulting entry date is identical.
                    if(!isset($map_planned_accounting_entries[$planned_entry_date])) {
                        $map_planned_accounting_entries[$planned_entry_date] = AccountingEntry::create([
                                'condo_id'              => $invoice['condo_id'],
                                'journal_id'            => $journal['id'],
                                'fiscal_year_id'        => $plannedFiscalYear['id'],
                                'entry_date'            => $planned_entry_date,
                                'origin_object_class'   => self::getType(),
                                'origin_object_id'      => $id,
                                'purchase_invoice_id'   => $id
                            ])
                            ->first();
                    }

                    $plannedAccountingEntry = $map_planned_accounting_entries[$planned_entry_date];

                    $description = $invoiceLine['description'];
                    $description .= ' (' . date('Y-m-d', $planned_allocation_date_from) . ' - ' . date('Y-m-d', $planned_allocation_date_to) . ')';

                    AccountingEntryLine::create([
                            'condo_id'                  => $invoice['condo_id'],
                            'accounting_entry_id'       => $plannedAccountingEntry['id'],
                            'description'               => $description,
                            'account_id'                => $adjustmentAccount['id'],
                            'purchase_invoice_line_id'  => $invoice_line_id,
                            'allocation_date_from'      => $planned_allocation_date_from,
                            'allocation_date_to'        => $planned_allocation_date_to,
                            'debit'                     => ($amount > 0.0) ? 0.0 : abs($amount),
                            'credit'                    => ($amount > 0.0) ? abs($amount) : 0.0
                        ]);

                    AccountingEntryLine::create([
                            'condo_id'                  => $invoice['condo_id'],
                            'accounting_entry_id'       => $plannedAccountingEntry['id'],
                            'description'               => $description,
                            'account_id'                => $invoiceLine['expense_account_id'],
                            'purchase_invoice_line_id'  => $invoice_line_id,
                            'allocation_date_from'      => $planned_allocation_date_from,
                            'allocation_date_to'        => $planned_allocation_date_to,
                            'debit'                     => ($amount > 0.0) ? abs($amount) : 0.0,
                            'credit'                    => ($amount > 0.0) ? 0.0 : abs($amount)
                        ]);
                }
            }

            foreach($map_accounting_entry_lines as $values) {
                $net_amount = round($values['debit'] - $values['credit'], 2);

                if(abs($net_amount) < 0.01) {
                    continue;
                }

                $values['debit'] = ($net_amount > 0.0) ? $net_amount : 0.0;
                $values['credit'] = ($net_amount < 0.0) ? abs($net_amount) : 0.0;

                AccountingEntryLine::create($values);
            }

            // validate all scheduled accounting entries
            foreach($map_planned_accounting_entries as $plannedAccountingEntry) {
                AccountingEntry::id($plannedAccountingEntry['id'])->transition('validate');
            }

        }
    }

    protected static function doAssignInvoiceNumber($self) {
        $self->read(['condo_id', 'invoice_number', 'fiscal_year_id' => ['code'], 'fiscal_period_id' => ['code']]);
        foreach($self as $id => $invoice) {
            // #memo - unlocked invoices are set to status `proforma`
            // #memo - invoice number can be re-generated (might lead to a gap in numbering)
            /*
            if($invoice['invoice_number']) {
                continue;
            }
            */

            $format = Setting::get_value(
                    'purchase',
                    'accounting',
                    'invoice.sequence_format',
                    '%2d{year}-%05d{sequence}',
                    [
                        'condo_id'          => $invoice['condo_id']
                    ]
                );

            $sequence = Setting::fetch_and_add(
                    'finance',
                    'accounting',
                    "operation.sequence.{$invoice['fiscal_year_id']['code']}.{$invoice['fiscal_period_id']['code']}.PUR",
                    1,
                    [
                        'condo_id'          => $invoice['condo_id']
                    ]
                );

            if($sequence) {
                $invoice_number = Setting::parse_format($format, [
                        'year'      => substr($invoice['fiscal_year_id']['code'], -2),
                        'period'    => $invoice['fiscal_period_id']['code'] ?? 0,
                        'condo'     => $invoice['condo_id'],
                        'sequence'  => $sequence
                    ]);
                self::id($id)->update([
                        'invoice_number' => $invoice_number,
                        'name'           => null
                    ]);
            }
        }
    }

    protected static function doValidateAccountingEntries($self) {
        $self->read(['accounting_entries_ids' => ['status']]);
        foreach($self as $id => $invoice) {
            foreach($invoice['accounting_entries_ids'] as $accounting_entry_id => $accountingEntry) {
                if($accountingEntry['status'] == 'pending') {
                    AccountingEntry::id($accounting_entry_id)->transition('validate');
                }
            }
            // post related miscellaneous operations, if any
            MiscOperation::search(['purchase_invoice_id', '=', $id])
                ->transition('publish')
                ->transition('post');
        }
    }

    protected static function calcAlert($self, $orm) {
        $result = [];
        foreach($self as $id => $purchaseInvoice) {
            $messages_ids = $orm->search('core\alert\Message',[ ['object_class', '=', 'realestate\purchase\accounting\invoice\PurchaseInvoice'], ['object_id', '=', $id]]);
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

    protected static function calcFiscalYearId($self) {
        $result = [];
        $self->read(['condo_id', 'emission_date']);
        foreach($self as $id => $invoice) {
            if(!$invoice['emission_date']) {
                continue;
            }
            $fiscalYear = FiscalYear::search([
                    ['condo_id', '=', $invoice['condo_id']],
                    ['date_from', '<=', $invoice['emission_date']],
                    ['date_to', '>=', $invoice['emission_date']]
                ])
                ->first();
            if($fiscalYear) {
                $result[$id] = $fiscalYear['id'];
            }
        }
        return $result;
    }

    protected static function calcFiscalPeriodId($self) {
        $result = [];
        $self->read(['emission_date', 'fiscal_year_id' => ['fiscal_periods_ids' => ['date_from', 'date_to']]]);
        foreach($self as $id => $invoice) {
            if(!$invoice['emission_date']) {
                continue;
            }
            foreach($invoice['fiscal_year_id']['fiscal_periods_ids'] ?? [] as $period_id => $period) {
                if($invoice['emission_date'] >= $period['date_from'] && $invoice['emission_date'] <= $period['date_to']) {
                    $result[$id] = $period_id;
                    break;
                }
            }
        }
        return $result;
    }

    protected static function calcCondoBankAccountAvailableBalance($self): array {
        $result = [];
        $self->read(['condo_bank_account_id']);
        foreach($self as $id => $invoice) {
            if($invoice['condo_bank_account_id']) {
                $result[$id] = self::computeCondoBankAccountAvailableBalance($invoice['condo_bank_account_id']);
            }
        }
        return $result;
    }

    private static function computeCondoBankAccountAvailableBalance($condo_bank_account_id) {
        $condominiumBankAccount = CondominiumBankAccount::id($condo_bank_account_id)->read(['available_balance'])->first();
        return $condominiumBankAccount['available_balance'] ?? null;
    }

    private static function computeDocumentLink($document_id) {
        $document = Document::id($document_id)->read(['hash'])->first();
        return '/document/' . ($document['hash'] ?? '');
    }

    protected static function calcDocumentLink($self) {
        $result = [];
        $self->read(['document_id']);
        foreach($self as $id => $invoice) {
            if($invoice['document_id']) {
                $result[$id] = self::computeDocumentLink($invoice['document_id']);
            }
        }
        return $result;
    }

    /**
     * This method is used to create the document based on received data, and start the processing.
     * #memo - this differs slightly from Bank Statements since invoices can be imported in 1 step.
     */
    protected static function onupdateDocumentData($self, $auth) {
        $self->read(['document_process_id', 'document_name', 'document_data']);
        $documentType = DocumentType::search(['code', '=', 'supplier_invoice'])->first();
        $user = User::id($auth->userId())->read(['employee_id'])->first();

        foreach($self as $id => $invoice) {
            if(!$invoice['document_process_id']) {
                $collection = DocumentProcess::create([
                        'name'                  => $invoice['document_name'],
                        'document_type_id'      => $documentType['id'],
                        'assigned_employee_id'  => $user['employee_id']
                    ]);
            }
            else {
                $collection = DocumentProcess::id($invoice['document_process_id']);
            }

            $documentProcess = $collection
                ->update(['data' => $invoice['document_data']])
                ->read(['document_id'])
                ->first();

            self::id($id)
                ->update([
                    'document_process_id' => $documentProcess['id'],
                    'document_id'         => $documentProcess['document_id'],
                    'document_data'       => null
                ]);
        }
    }

    /**
     * #memo - posting_date is synched based on emission_date in parent::onchange($event, $values)
     */
    public static function onchange($event, $values) {
        $result = [];
        if(isset($values['condo_id'])) {
            if(isset($event['emission_date'])) {
                $result['date_from'] = $event['emission_date'];
                $result['date_to'] = $event['emission_date'];

                $has_date_range = $event['has_date_range'] ?? $values['has_date_range'] ?? false;

                if($has_date_range) {
                    // force updating date_from and date_to accordingly
                    $event['has_date_range'] = true;
                }

                $result['posting_date'] = $event['emission_date'];
            }
            if(isset($event['emission_date']) || isset($event['date_from'])) {
                if(isset($event['emission_date'])) {
                    $fiscalYear = FiscalYear::search([
                            ['condo_id', '=', $values['condo_id']],
                            ['date_from', '<=', $event['emission_date']],
                            ['date_to', '>=', $event['emission_date']]
                        ])
                        ->read(['id', 'name', 'fiscal_periods_ids' => ['name', 'date_from', 'date_to']])
                        ->first();
                    if($fiscalYear) {
                        $result['fiscal_year_id'] = [
                            'id'    => $fiscalYear['id'],
                            'name'  => $fiscalYear['name']
                        ];

                        foreach($fiscalYear['fiscal_periods_ids'] ?? [] as $period_id => $period) {
                            if($event['emission_date'] >= $period['date_from'] && $event['emission_date'] <= $period['date_to']) {
                                $result['fiscal_period_id'] = [
                                    'id'    => $period_id,
                                    'name'  => $period['name']
                                ];
                                // force updating date_from and date_to accordingly
                                $event['fiscal_period_id'] = $period_id;
                                break;
                            }
                        }

                    }
                }
            }
        }

        if(array_key_exists('condo_bank_account_id', $event) && isset($event['condo_bank_account_id'])) {
            $result['condo_bank_account_available_balance'] = self::computeCondoBankAccountAvailableBalance($event['condo_bank_account_id']);
        }

        if(array_key_exists('invoice_lines_ids', $event)) {
            $result['price'] = static::computePrice($values['id']);
        }
        if(isset($event['emission_date'])) {
            $result['due_date'] = strtotime('+30 days', strtotime('last day of this month', $event['emission_date']));
        }
        if(isset($event['document_data']['name'])) {
            $result['document_name'] = $event['document_data']['name'];
        }
        if(isset($event['document_id'])) {
            $result['document_link'] = self::computeDocumentLink($event['document_id']);
        }
        if(array_key_exists('suppliership_id', $event)) {
            if(isset($event['suppliership_id'])) {
                $suppliership = Suppliership::id($event['suppliership_id'])->read(['supplier_id' => ['identity_id']])->first();
                $result['supplier_identity_id'] = $suppliership['supplier_id']['identity_id'];
            }
            $result['suppliership_bank_account_id'] = null;
        }
        if(isset($event['payment_reference'])) {
            $result['payment_reference'] = str_replace(['+', '/', ' '], '', $event['payment_reference']);
        }

        if(isset($event['has_date_range']) && $event['has_date_range']) {
            // if given, assign date_from and date_to based on fiscal period
            $fiscal_period_id = $event['fiscal_period_id'] ?? $values['fiscal_period_id'] ?? null;
            if($fiscal_period_id) {
                $fiscalPeriod = FiscalPeriod::id($fiscal_period_id)
                    ->read(['date_from', 'date_to'])
                    ->first();
                if($fiscalPeriod) {
                    $result['date_from'] = $fiscalPeriod['date_from'];
                    $result['date_to'] = $fiscalPeriod['date_to'];
                }
            }
        }

        $has_fund_usage = $event['has_fund_usage'] ?? $values['has_fund_usage'] ?? false;
        if($has_fund_usage) {
            $result['has_date_range'] = false;
        }

        // do not apply parent onchange, to reduce complexity
        return $result;
    }

    public static function canupdate($self, $values) {
        $self->read(['status', 'document_process_id' => ['status']]);
        foreach($self as $id => $invoice) {
            $allowed_fields = [
                    'status', 'alert', 'name', 'price', 'total', 'document_process_status', 'assigned_employee_id', 'invoice_number', 'payment_status',
                    'has_payment_on_hold', 'has_mandate', 'customer_ref', 'funding_id', 'accounting_entry_id', 'reversed_invoice_id'
                ];
            if(count(array_diff(array_keys($values), $allowed_fields)) > 0) {
                if($invoice['status'] !== 'proforma') {
                    return ['status' => ['non_editable' => 'Purchase Invoice cannot be updated after recording.']];
                }
                if($invoice['document_process_id'] && $invoice['document_process_id']['status'] === 'integrated') {
                    return ['status' => ['non_editable' => 'Purchase Invoice cannot be updated after Document processing.']];
                }
            }
            if(isset($values['fiscal_period_id'])) {
                $fiscalPeriod = FiscalPeriod::id($values['fiscal_period_id'])->read(['status'])->first();
                if($fiscalPeriod && $fiscalPeriod['status'] !== 'open') {
                    return ['fiscal_period_id' => ['closed_fiscal_period' => 'Invoice cannot be allocated to a closed fiscal period.']];
                }
            }
            if(isset($values['payment_reference']) && strlen(trim($values['payment_reference'])) > 0) {
                $payment_reference = $values['payment_reference'];
                if(!preg_match('/^\d{12}$/', $payment_reference)) {
                    return ['payment_reference' => ['invalid_payment_reference_format' => 'Payment reference is not a valid VCS.']];
                }

                $base = substr($payment_reference, 0, 10);
                $check = (int) substr($payment_reference, 10, 2);

                $expected = ((int) $base) % 97 ?: 97;

                if( $check !== $expected) {
                    return ['payment_reference' => ['invalid_payment_reference' => 'Payment reference is not a valid VCS.']];
                }

            }

        }
    }

    /**
     * Sync back manually encoded values to the JSON structure of the linked document, if any.
     * Values are mapped according to the relevant schema : `urn:fmt:json-schema:finance:purchase-invoice`
     *
     */
    protected static function doUpdateDocumentJson($self) {
        $self->read([
                'condo_id',
                'document_process_id',
                'invoice_lines_ids',
                'suppliership_id',
                'suppliership_bank_account_id',
                'supplier_invoice_number',
                'invoice_type',
                'due_date',
                'emission_date',
                'payment_reference',
                'payable_amount',
                'has_date_range',
                'date_from',
                'date_to'
            ]);

        foreach($self as $id => $invoice) {
            if(!$invoice['document_process_id']) {
                continue;
            }

            $fields = [];

            if(isset($invoice['condo_id'])) {
                $condominium = Condominium::id($invoice['condo_id'])->read(['name', 'address_street', 'address_city', 'address_zip', 'address_country'])->first();
                $fields['customer']['name'] = $condominium['name'];
                $fields['customer']['address']['street'] = $condominium['address_street'];
                $fields['customer']['address']['city'] = $condominium['address_city'];
                $fields['customer']['address']['postal_code'] = $condominium['address_zip'];
                $fields['customer']['address']['country'] = $condominium['address_country'];
            }

            if(isset($invoice['suppliership_bank_account_id'])) {
                $bankAccount = SuppliershipBankAccount::id($invoice['suppliership_bank_account_id'])->read(['bank_account_iban', 'bank_account_bic'])->first();
                $fields['payment']['iban'] = $bankAccount['bank_account_iban'];
                $fields['payment']['bic'] = $bankAccount['bank_account_bic'];
            }

            if(isset($invoice['suppliership_id'])) {
                $suppliership = Suppliership::id($invoice['suppliership_id'])->read(['supplier_id' => ['name', 'vat_number', 'registration_number', 'address_street', 'address_city', 'address_zip', 'address_country']])->first();
                $fields['supplier']['name'] = $suppliership['supplier_id']['name'];
                $fields['supplier']['vat_id'] = $suppliership['supplier_id']['vat_number'];
                $fields['supplier']['company_id'] = $suppliership['supplier_id']['registration_number'];
                $fields['supplier']['address']['street'] = $suppliership['supplier_id']['address_street'];
                $fields['supplier']['address']['city'] = $suppliership['supplier_id']['address_city'];
                $fields['supplier']['address']['postal_code'] = $suppliership['supplier_id']['address_zip'];
                $fields['supplier']['address']['country'] = $suppliership['supplier_id']['address_country'];
            }

            if(isset($invoice['invoice_type'])) {
                $fields['invoice_type'] = $invoice['invoice_type'];
            }

            if(isset($invoice['supplier_invoice_number'])) {
                $fields['invoice_number'] = $invoice['supplier_invoice_number'];
            }

            if(isset($invoice['due_date'])) {
                $fields['due_date'] = date('c', $invoice['due_date']);
            }

            if(isset($invoice['emission_date'])) {
                $fields['issue_date'] = date('c', $invoice['emission_date']);
            }

            if(isset($invoice['payment_reference'])) {
                $fields['payment']['payment_id'] = $invoice['payment_reference'];
            }

            // #memo - 30 = Bank transfer (credit transfer); 48 = Direct debit (withdrawal)
            // #todo - handle SEPA based on active contract with supplier, if any
            // $fields['payment']['payment_means_code'] = 30;

            // #memo - this field never changes : it is computed through the lines
            if(isset($invoice['payable_amount'])) {
                $fields['totals']['total_incl_tax'] = $invoice['payable_amount'];
                $fields['totals']['payable_amount'] = $invoice['payable_amount'];
            }

            if($invoice['has_date_range'] && isset($invoice['date_from'], $invoice['date_to'])) {
                $fields['invoice_period']['start_date'] = date('c', $invoice['date_from']);
                $fields['invoice_period']['end_date'] = date('c', $invoice['date_to']);
            }

            if(count($invoice['invoice_lines_ids'])) {
                // re-sync all lines
                $invoiceLines = PurchaseInvoiceLine::ids($invoice['invoice_lines_ids'])->read(['description', 'qty', 'unit_price', 'vat_rate', 'total']);
                $line_index = 1;
                $fields['lines'] = [];
                foreach($invoiceLines as $invoiceLine) {
                    $line = [
                        'id'            => (string) ($line_index++),
                        'description'   => $invoiceLine['description'],
                        'quantity'      => $invoiceLine['qty'],
                        'unit_price'    => $invoiceLine['unit_price'],
                        'unit_code'     => 'C62',
                        'amount'        => $invoiceLine['total'],
                        'tax'           => [
                            'category_id'   => 'S',
                            'percent'       => intval(round($invoiceLine['vat_rate'], 2) * 100),
                            'scheme_id'     => 'VAT'
                        ]
                    ];

                    $fields['lines'][] = $line;
                }
            }

            DocumentProcess::id($invoice['document_process_id'])->do('update_document_json', $fields);
        }
    }

    protected static function onafterupdate($self, $auth) {
        $self->read(['state', 'document_id', 'condo_id', 'fiscal_year_id']);
        $user = User::id($auth->userId())->read(['employee_id'])->first();

        foreach($self as $id => $purchaseInvoice) {
            if($purchaseInvoice['state'] === 'instance' && !$purchaseInvoice['document_id']) {
                $documentType = DocumentType::search(['code', '=', 'supplier_invoice'])->first();
                $data = \eQual::run('get', 'documents_processing_PurchaseInvoice_empty');

                $document = Document::create([
                        'condo_id'              => $purchaseInvoice['condo_id'],
                        'name'                  => sprintf("%s %06d", 'facture d\'achat', $id),
                        'purchase_invoice_id'   => $id,
                        'fiscal_year_id'        => $purchaseInvoice['fiscal_year_id'],
                        'document_json'         => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT),
                        'is_origin'             => true,
                        'is_source'             => false,
                        'document_visibility'   => 'agency'
                    ])
                    ->update(['document_type_id' => $documentType['id']])
                    ->first();

                $documentProcess = DocumentProcess::create([
                        'condo_id'              => $purchaseInvoice['condo_id'],
                        'name'                  => sprintf("%s %06d", 'facture d\'achat', $id),
                        'description'           => 'facture d\'achat - encodage manuel',
                        'document_id'           => $document['id'],
                        'document_invoice_id'   => $id,
                        'document_type_id'      => $documentType['id'],
                        'document_origin'       => 'manual',
                        'has_target_object'     => true,
                        'assigned_employee_id'  => $user['employee_id']
                    ])
                    ->first();

                self::id($id)->update([
                        'document_id'           => $document['id'],
                        'document_process_id'   => $documentProcess['id']
                    ]);
            }
        }
        $self->do('update_document_json');
    }

}
