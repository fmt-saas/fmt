<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace realestate\sale\accounting\invoice;

use fmt\setting\Setting;
use realestate\finance\accounting\AccountingEntry;
use finance\accounting\Journal;

class SaleInvoice extends \sale\accounting\invoice\SaleInvoice {

    /** @deprecated */
    public function getTable() {
        return self::getModelTable();
    }

    public static function getModelTable() {
        return 'sale_accounting_invoice_invoice';
    }

    public static function getModelScope(): ?string {
        return null;
    }

    public static function getName() {
        return 'Sale invoice';
    }

    public static function getDescription() {
        return 'A sale invoice is a legal document issued after some goods have been sold to a customer.';
    }

    public static function getColumns() {

        return [
            'fundings_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\sale\pay\Funding',
                'foreign_field'     => 'sale_invoice_id',
                'description'       => 'The fundings relating to the invoice.'
            ],
        ];
    }

    public static function getActions() {
        return array_merge(parent::getActions(), [
            'cancel' => [
                'description'   => 'Cancel the sale invoice. No further change will be possible.',
                'help'          => 'Void the accounting entry and set status to `cancelled`. By default (optional), a credit note can be create.',
                'policies'      => [],
                'function'      => 'doCancel'
            ],
            'unlock' => [
                'description'   => 'Unlock the sale invoice, to allow re-posting after modifications.',
                'help'          => 'Self voiding accounting entries will be left as `reversed`, and invoice will be set back to `proforma`.',
                'policies'      => [],
                'function'      => 'doUnlock'
            ]
        ]);
    }

    public static function getWorkflow() {
        return [
            'proforma' => [
                'description' => 'Draft invoice, still waiting to be completed and for customer approval.',
                'icon' => 'edit',
                'transitions' => [
                    'invoice' => [
                        'description' => 'Update the invoice status to `invoice`.',
                        'policies'    => [
                            'can_post',
                        ],
                        'onbefore'  => 'onbeforeInvoice',
                        'onafter'   => 'onafterInvoice',
                        'status'    => 'posted',
                    ],
                    'cancel' => [
                        'description' => 'Delete the proforma and set receivables statuses back to pending.',
                        'onafter' => 'onafterCancelProforma',
                        // #memo - we leave the status to proforma to allow subsequent deletion
                        'status'  => 'proforma',
                    ]
                ],
            ],
            'posted' => [
                'description' => 'Invoice can no longer be modified and can be sent to the customer.',
                'icon' => 'receipt_long',
                'transitions' => [
                    'cancel' => [
                        'description' => 'Set the invoice and receivables statuses as cancelled.',
                        'onafter' => 'onafterCancel',
                        'status' => 'cancelled',
                    ],
                ],
            ],
            'cancelled' => [
                'description' => 'The invoice was cancelled.',
                'icon' => 'cancel',
                'transitions' => []
            ],
        ];
    }

    protected static function onbeforeInvoice($self) {
        $self
            ->do('generate_accounting_entries')
            ->do('assign_invoice_number')
            ->do('validate_accounting_entries');
    }

    /**
     * Generate the fundings for a collection of invoices that just transitioned to "invoiced".
     * Fundings must be created here because due_date is set at invoice emission.
    */
    protected static function onafterInvoice($self) {
        try {
            // #memo - failing in emitting the fundings cannot interrupt the transition
            $self->do('create_funding');
        }
        catch(\Exception $e) {
            trigger_error("APP::error while creating invoices funding: {$e->getMessage()}", EQ_REPORT_ERROR);
        }
    }

    public static function onafterCancelProforma($self) {
        $self->read(['id']);
        foreach($self as $invoice) {
            self::id($invoice['id'])->delete();
        }
    }

    public static function onafterCancel($self) {
        // $self->do('reverse');
    }

    protected static function doCancel($self) {
        $self->read(['status', 'accounting_entry_id']);
        foreach($self as $id => $saleInvoice) {
            if($saleInvoice['status'] !== 'posted') {
                continue;
            }
            AccountingEntry::id($saleInvoice['accounting_entry_id'])->do('cancel');
            self::id($id)->update(['status' => 'cancelled']);
        }
    }

    protected static function doUnlock($self, $cron) {
        $self->read(['status', 'accounting_entry_id']);
        foreach($self as $id => $saleInvoice) {
            if($saleInvoice['status'] !== 'posted') {
                continue;
            }
            AccountingEntry::id($saleInvoice['accounting_entry_id'])->do('cancel');
            self::id($id)
                ->update(['status' => 'proforma'])
                ->update(['accounting_entry_id' => null]);
        }
    }

    /**
     * Create the accounting entries according tp invoices lines.
     */
    protected static function doGenerateAccountingEntries($self) {
        $self->read(['id', 'condo_id']);
        foreach($self as $id => $invoice) {
            try {
                // remove previously created entries, if any (there should be none)
                AccountingEntry::search([['sale_invoice_id', '=', $id]])->delete(true);
                // generate accounting entries
                $accounting_entries = self::computeAccountingEntries($id);

                if(empty($accounting_entries)) {
                    throw new \Exception('invalid_invoice', EQ_ERROR_UNKNOWN);
                }

                $journal = Journal::search([['condo_id', '=', $invoice['condo_id']], ['journal_type', '=', 'SALE']])->read(['id'])->first();

                if(!$journal) {
                    throw new \Exception('missing_mandatory_journal', EQ_ERROR_INVALID_CONFIG);
                }

                // create new entries objects and assign to the sale journal
                foreach($accounting_entries as $entry) {
                    $entry['journal_id'] = $journal['id'];
                    AccountingEntry::create($entry);
                }
            }
            catch(\Exception $e) {
                trigger_error($e->getMessage(), EQ_REPORT_ERROR);
            }
        }
    }

    protected static function doAssignInvoiceNumber($self) {
        $self->read(['condo_id', 'fiscal_year_id' => ['code'], 'fiscal_period_id' => ['code']]);
        foreach($self as $id => $invoice) {
            $format = Setting::get_value(
                    'sale',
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
                    "operation.sequence.{$invoice['fiscal_year_id']['code']}.{$invoice['fiscal_period_id']['code']}.SAL",
                    1,
                    [
                        'condo_id'          => $invoice['condo_id']
                    ]
                );

            if($sequence) {
                $invoice_number = Setting::parse_format($format, [
                        'year'      => substr($invoice['fiscal_year_id']['code'], -2),
                        'period'    => $invoice['fiscal_period_id']['code'],
                        'condo'     => $invoice['condo_id'],
                        'sequence'  => $sequence
                    ]);
                self::id($id)->update([
                    'invoice_number' => $invoice_number,
                    'emission_date'  => time()
                ]);
            }
        }
    }

    private static function computeAccountingEntries($invoice_id) {
        $result = [];
        // #todo (defined on inherited classes)
        return $result;
    }


}
