<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

namespace realestate\funding;

use communication\email\Email;
use documents\Document;
use documents\export\ExportingTask;
use documents\export\ExportingTaskLine;
use documents\export\ExportingTaskLog;
use finance\accounting\Journal;
use finance\accounting\Account;
use finance\accounting\FiscalYear;
use realestate\finance\accounting\AccountingEntry;
use realestate\finance\accounting\AccountingEntryLine;
use fmt\setting\Setting;
use realestate\ownership\OwnershipCommunicationPreference;
use finance\bank\BankStatementLine;
use realestate\sale\pay\Funding;
use realestate\sale\pay\FundingAllocation;
use sale\pay\Payment;

#memo - Fund requests executions are handled as sales invoices
class FundRequestExecution extends \realestate\sale\accounting\invoice\SaleInvoice {

    protected const MAP_DEBIT_OPERATION_ASSIGNMENTS = [
        'reserve_fund'         => 'co_owners_owner_reserve_fund',
        'special_reserve_fund' => 'co_owners_owner_reserve_fund',
        'working_fund'         => 'co_owners_owner_working_fund',
        'expense_provisions'   => 'co_owners_owner_working_fund',
        'work_provisions'      => 'co_owners_owner_working_fund',
    ];

    public static function getModelScope(): ?string {
        return self::class;
    }

    /**
     * Return the owner account assignment used to debit a fund request.
     */
    public static function getDebitOperationAssignment(string $request_type): string {
        if(!isset(static::MAP_DEBIT_OPERATION_ASSIGNMENTS[$request_type])) {
            throw new \Exception('invalid_fund_request_type', EQ_ERROR_INVALID_CONFIG);
        }

        return static::MAP_DEBIT_OPERATION_ASSIGNMENTS[$request_type];
    }

    public static function getName() {
        return 'Fund Request Execution';
    }

    public static function getDescription() {
        return "A Fund Request Execution represents the actual execution of a fund request. It is handled as a sale invoice, generating accounting entries based on the predefined allocation plan.";
    }

    public static function getColumns() {
        return [

            /* from finance\accounting\invoice\Invoice: */
            // 'condo_id'
            // 'fiscal_year_id'
            // 'fiscal_period_id'
            // 'accounting_entry_id'
            // 'emission_date'
            // 'due_date'

            'description' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'Short description of the invoice.',
                'multilang'         => true,
                'store'             => true,
                'function'          => 'calcDescription'
            ],

            'fiscal_year_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'finance\accounting\FiscalYear',
                'description'       => "Fiscal year the fund request relates to.",
                'function'          => 'calcFiscalYearId',
                'store'             => true,
                'instant'           => true
            ],

            'posting_date' => [
                'type'              => 'date',
                'description'       => 'The date on which the invoice is recorded in the accounting system.',
                'default'           => function () { return time(); },
                'dependents'        => ['fiscal_year_id', 'fiscal_period_id']
            ],

            'invoice_type' => [
                'type'              => 'string',
                'description'       => 'Document type (fund requests are handled as sale invoices).',
                'default'           => 'fund_request',
                'readonly'          => true
            ],

            /* from sale\accounting\invoice\Invoice: */
            // 'funding_id'
            'customer_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'sale\customer\Customer',
                'description'       => 'There is no customer for fund requests.',
            ],

            /* additional fields*/

            'fund_request_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\funding\FundRequest',
                'description'       => "Fund request the line relates to.",
                'ondelete'          => 'cascade',
                'required'          => true
            ],

            'called_amount' => [
                'type'              => 'alias',
                'alias'             => 'price',
                'usage'             => 'amount/money:2'
            ],

            'execution_lines_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\funding\FundRequestExecutionLine',
                'foreign_field'     => 'invoice_id',
                'description'       => "Lines of the Fund request execution."
            ],

            'execution_line_entries_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\funding\FundRequestExecutionLineEntry',
                'foreign_field'     => 'request_execution_id',
                'description'       => "Lines of the Fund request execution."
            ],

            'fundings_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\sale\pay\Funding',
                'foreign_field'     => 'fund_request_execution_id',
                'domain'            => ['funding_type', '=', 'fund_request'],
                'description'       => 'The fundings that relate to the execution (sale invoice).'
            ],

            'fund_request_execution_correspondences_ids' => [
                'type'              => 'one2many',
                'description'       => "Funding request correspondences.",
                'foreign_object'    => 'realestate\funding\FundRequestExecutionCorrespondence',
                'foreign_field'     => 'fund_request_execution_id'
            ],

            'exporting_tasks_ids' => [
                'type'              => 'one2many',
                'description'       => "Reference to the tasks for exporting paper mails for expense statement, if any.",
                'help'              => "This is a helper relation to allow generic handling in views.",
                'foreign_object'    => 'documents\export\ExportingTask',
                'foreign_field'     => 'object_id',
                'domain'            => [
                    ['object_class', '=', 'realestate\funding\FundRequestExecution']
                ]
            ],

            'fundings_exporting_task_id' => [
                'type'              => 'many2one',
                'description'       => "Reference to the task for exporting paper mails for funding request, if any.",
                'foreign_object'    => 'documents\export\ExportingTask'
            ],

            'with_due_balance' =>  [
                'type'              => 'boolean',
                'description'       => 'Take into account the balance status of the co-owners.',
                'help'              => "If set to true, the payment request will be base on Ownership due balance instead of theoretical Funding due amount.",
                'default'           => true
            ],

            'is_sending_disabled' => [
                'type'              => 'boolean',
                'description'       => 'If enabled, generated fund request executions will not be sent automatically.',
                'default'           => false
            ],

            'logs' => [
                'type'              => 'string',
                'usage'             => 'text/plain',
                'description'       => 'Logs of the accounting entry generation.'
            ]

        ];
    }

    public static function getWorkflow() {
        return [
            'proforma' => [
                'description' => 'Draft fund request execution, waiting to reach execution date.',
                'icon'        => 'draw',
                'transitions' => [
                    'call' => [
                        'description' => 'Update the fund request execution to `invoice`.',
                        'help'        => 'This is a substitute to the parent sale invoice workflow (there is a single accounting entry for a fund request execution).',
                        'policies'    => ['is_proforma', 'can_post'],
                        'onbefore'    => 'onbeforeCall',
                        'onafter'     => 'onafterCall',
                        'status'      => 'posted'
                    ],
                    'cancel' => [
                        'description' => 'Delete the proforma and set receivables statuses back to pending.',
                        'onafter'     => 'onafterCancelProforma',
                        // #memo - we leave the status to proforma to allow subsequent deletion
                        'status'      => 'proforma',
                    ]
                ]
            ],
            'posted' => [
                'description' => 'Draft fund request execution, waiting to reach execution date.',
                'icon'        => 'done',
                'transitions' => [
                    'cancel' => [
                        'description' => 'Update the fund request execution to `cancelled`.',
                        'policies'    => [],
                        'onafter'     => 'onafterCancelled',
                        'status'      => 'cancelled'
                    ]
                ]
            ],
            'cancelled' => [
                'description' => 'The expense statement is cancelled. There are no transitions available.',
                'icon' => 'cancel',
                'transitions' => []
            ]
        ];
    }

    public static function getActions() {
        return array_merge(parent::getActions(), [
            'perform_execution' => [
                'description'   => 'Perform the fund request execution by creating and validating resulting Accounting entries and Fundings.',
                'help'          => 'This action is for emitting the invoice, and can be either called by `onbeforeCall` or through UI.',
                'policies'      => ['can_post'],
                'function'      => 'doPerformExecution'
            ],
            'generate_accounting_entry' => [
                'description'   => 'Generate a draft of the resulting accounting entry and entry lines.',
                'policies'      => ['can_generate_accounting_entry'],
                'function'      => 'doGenerateAccountingEntry'
            ],
            'create_fundings' => [
                'description'   => 'Generate fundings for each involved ownership.',
                'policies'      => [],
                'function'      => 'doCreateFundings'
            ],
            'cancel' => [
                'description'   => 'Void the execution, and cancel subsequent accounting entry.',
                'help'          => 'This is called after a transition to `cancel`.',
                'policies'      => ['can_unlock', 'can_cancel'],
                'function'      => 'doCancel'
            ],
            'unlock' => [
                'description'   => 'Unlock the sale invoice, to allow re-posting after modifications.',
                'help'          => 'Self voiding accounting entries will be left as `reversed`, and invoice will be set back to `proforma`.',
                'policies'      => ['can_unlock'],
                'function'      => 'doUnlock'
            ],
            'assign_invoice_number' => [
                'help'          => 'For FundRequestExecution, invoice number is assigned during `perform_execution`.',
                'policies'      => ['is_proforma'],
                'function'      => 'doAssignInvoiceNumber'
            ],
            'reassign_invoice_number' => [
                'description'   => 'Reassign the invoice number without enforcing assignment policies.',
                'policies'      => [],
                'function'      => 'doAssignInvoiceNumber'
            ],
            'generate_fund_request_execution_correspondences' => [
                'description'   => 'Generate individual correspondences for requesting the fundings.',
                'policies'      => [],
                'function'      => 'doGenerateFundRequestExecutionCorrespondences'
            ],
            'schedule_fund_request_execution_documents_generation' => [
                'description'   => 'Schedule generation of the fund request execution correspondence documents.',
                'policies'      => [],
                'function'      => 'doScheduleFundRequestExecutionDocumentsGeneration'
            ],
            'send_fund_request_execution_correspondences' => [
                'description'   => 'Generate individual correspondences for requesting the fundings.',
                'policies'      => [],
                'function'      => 'doSendFundRequests'
            ]
        ]);
    }


    public static function getPolicies(): array {
        return [
            'can_post' => [
                'description' => 'Verifies that a fiscal year can be opened according its configuration.',
                'function'    => 'policyCanPost'
            ],
            'can_generate_accounting_entry' => [
                'description' => 'Verifies that the existing accounting entry, if any, is not validated.',
                'help'        => 'This policy is duplicated to overwrite parent.',
                'function'    => 'policyCanGenerateAccountingEntry'
            ],
            'is_proforma' => [
                'description' => 'Verifies that an FundRequest execution invoice is still a draft (proforma).',
                'function'    => 'policyIsProforma'
            ],
            'can_cancel' => [
                'description' => 'Verifies that execution is not already invoiced.',
                'function'    => 'policyCanCancel'
            ],
            'can_unlock' => [
                'description' => 'Verifies that the execution is posted and no more recent posted execution exists.',
                'function'    => 'policyCanUnlock'
            ]
        ];
    }

    protected static function policyCanCancel($self): array {
        $result = [];
        $self->read(['condo_id', 'status', 'posting_date']);
        foreach($self as $id => $fundRequestExecution) {
            if($fundRequestExecution['status'] !== 'posted') {
                $result[$id] = [
                    'invalid_status' => "Already cancelled."
                ];
                continue;
            }
        }
        return $result;
    }

    protected static function policyCanUnlock($self): array {
        $result = [];
        $self->read(['condo_id', 'status', 'posting_date']);
        foreach($self as $id => $fundRequestExecution) {
            if($fundRequestExecution['status'] !== 'posted') {
                $result[$id] = [
                    'invalid_status' => "Non posted."
                ];
                continue;
            }

            $nextFundRequestExecution = self::search([
                    ['condo_id', '=', $fundRequestExecution['condo_id']],
                    ['invoice_type', '=', 'fund_request'],
                    ['status', '=', 'posted'],
                    ['posting_date', '>', $fundRequestExecution['posting_date']]
                ], ['limit' => 1])
                ->first();

            if($nextFundRequestExecution) {
                $result[$id] = [
                    'non_latest_execution' => 'A more recent posted FundRequest Execution exists.'
                ];
                continue;
            }

        }
        return $result;
    }

    protected static function policyIsProforma($self): array {
        $result = [];
        $self->read(['status']);
        foreach($self as $id => $requestExecution) {
            if($requestExecution['status'] !== 'proforma') {
                $result[$id] = [
                    'invalid_status' => 'Request Execution status must be proforma.'
                ];
                continue;
            }
        }
        return $result;
    }

    /**
     * Allow a draft accounting entry to be regenerated, while preserving a validated accounting entry.
     */
    protected static function policyCanGenerateAccountingEntry($self): array {
        $result = [];
        $self->read(['accounting_entry_id' => ['status']]);
        foreach($self as $id => $requestExecution) {
            if(
                $requestExecution['accounting_entry_id']
                && $requestExecution['accounting_entry_id']['status'] === 'validated'
            ) {
                $result[$id] = [
                    'invalid_status' => 'Request Execution already has a validated accounting entry.'
                ];
                continue;
            }
        }
        return $result;
    }

    protected static function policyCanPost($self): array {
        $result = [];
        $self->read([
                'status', 'emission_date', 'posting_date',
                'fiscal_period_id' => ['status', 'fiscal_year_status']
            ]);

        foreach($self as $id => $requestExecution) {
            if($requestExecution['status'] != 'proforma') {
                $result[$id] = [
                    'invalid_status' => 'Request Execution status must be proforma.'
                ];
                continue;
            }
            if($requestExecution['emission_date'] < $requestExecution['posting_date']) {
                $result[$id] = [
                    'dates_mismatch' => 'Emission date cannot precede Posting date.'
                ];
                continue;
            }
            if($requestExecution['emission_date'] > time()) {
                $result[$id] = [
                    'dates_mismatch' => 'Emission date cannot be in the future.'
                ];
                continue;
            }

            if(!$requestExecution['fiscal_period_id']) {
                $result[$id] = [
                    'missing_fiscal_period' => 'Fiscal period is mandatory (could not resolve).'
                ];
                continue;
            }

            if(!in_array($requestExecution['fiscal_period_id']['status'], ['open', 'preclosed'], true)) {
                $result[$id] = [
                    'invalid_fiscal_period' => 'Cannot perform fund request on a non-open fiscal period.'
                ];
                continue;
            }

            if(!in_array($requestExecution['fiscal_period_id']['fiscal_year_status'], ['preopen', 'open', 'preclosed'], true)) {
                $result[$id] = [
                    'invalid_fiscal_year' => 'Cannot perform fund request on a non-open fiscal year.'
                ];
                continue;
            }

        }
        return $result;
    }

    public static function onbeforeCall($self) {
        $self->do('perform_execution');
    }

    protected static function onafterCall($self) {
        $self->update(['name' => null]);
        try {
            $self->do('schedule_fund_request_execution_documents_generation');
        }
        catch(\Exception $e) {
            trigger_error("APP::Error while scheduling fund request execution documents generation: {$e->getMessage()}", EQ_REPORT_ERROR);
            // #memo - do not relay exception here (non critical)
        }
    }

    protected static function doAssignInvoiceNumber($self) {
        $self->read(['organisation_id', 'condo_id', 'fiscal_year_id' => ['code'], 'fiscal_period_id' => ['code']]);
        foreach($self as $id => $requestExecution) {
            $format = Setting::get_value(
                    'sale',
                    'accounting',
                    'invoice.sequence_format',
                    '%2d{year}_%05d{sequence}',
                    [
                        'condo_id' => $requestExecution['condo_id']
                    ]
                );

            $fiscal_year_code = $requestExecution['fiscal_year_id']['code'];
            $fiscal_period_code = $requestExecution['fiscal_period_id']['code'];

            $sequence = Setting::fetch_and_add(
                    'finance',
                    'accounting',
                    "operation.sequence.{$fiscal_year_code}.{$fiscal_period_code}.SAL",
                    1,
                    [
                        'condo_id' => $requestExecution['condo_id']
                    ]
                );

            if(!$sequence) {
                trigger_error("APP::missing mandatory finance.accounting.operation.sequence.{$fiscal_year_code}.{$fiscal_period_code}.SAL for condominium {$requestExecution['condo_id']}.", EQ_REPORT_ERROR);
                throw new \Exception('missing_mandatory_sequence', EQ_ERROR_INVALID_CONFIG);
            }

            $invoice_number = Setting::parse_format($format, [
                    'year'      => substr($fiscal_year_code, -2),
                    'period'    => $fiscal_period_code,
                    'org'       => $requestExecution['organisation_id'],
                    'condo'     => $requestExecution['condo_id'],
                    'sequence'  => $sequence
                ]);

            self::id($id)->update(['invoice_number' => $invoice_number]);
        }
    }

    public static function onafterCancelled($self) {
        // $self->do('cancel_execution');
    }

    protected static function calcDescription($self) {
        $result = [];
        $self->read(['condo_id', 'fund_request_id' => ['name', 'description'], 'posting_date']);
        foreach($self as $id => $invoice) {
            if(!$invoice['fund_request_id']) {
                continue;
            }
            $result[$id] = $invoice['fund_request_id']['name'] . ' - ' . date('d/m/Y', $invoice['posting_date']);
        }
        return $result;
    }

    protected static function calcFiscalYearId($self) {
        $result = [];
        $self->read(['condo_id', 'posting_date', 'fiscal_year_id' => ['fiscal_periods_ids' => ['date_from', 'date_to']]]);
        foreach($self as $id => $invoice) {
            if(!$invoice['posting_date']) {
                continue;
            }
            $fiscalYear = FiscalYear::search([
                    ['condo_id', '=', $invoice['condo_id']],
                    ['date_from', '<=', $invoice['posting_date']],
                    ['date_to', '>=', $invoice['posting_date']]
                ])
                ->first();

            if($fiscalYear) {
                $result[$id] = $fiscalYear['id'];
            }
        }
        return $result;
    }

    protected static function doPerformExecution($self) {
        $self
            ->do('assign_invoice_number')
            ->do('generate_accounting_entry')
            ->do('create_fundings')
            ->do('generate_fund_request_execution_correspondences')
            // automatically validate accounting entry
            ->read(['accounting_entry_id'])
            ->each(function($id, $requestExecution) {
                AccountingEntry::id($requestExecution['accounting_entry_id'])->transition('validate');
            });
    }

    /**
     * Generate fund request correspondences for each ownership.
     */
    protected static function doGenerateFundRequestExecutionCorrespondences($self) {
        $self->read(['condo_id', 'execution_lines_ids' => ['ownership_id']]);
        foreach($self as $id => $fundRequestExecution) {
            // remove any previously created correspondence
            FundRequestExecutionCorrespondence::search(['fund_request_execution_id', '=', $id])->delete(true);

            $ownerships_ids = array_column($fundRequestExecution['execution_lines_ids']->toArray(), 'ownership_id');

            foreach($ownerships_ids as $ownership_id) {
                // fetch Ownership communication preferences
                $communicationPreferences = OwnershipCommunicationPreference::search([
                        ['condo_id', '=', $fundRequestExecution['condo_id']],
                        ['ownership_id', '=', $ownership_id],
                        ['communication_reason', '=', 'fund_request']
                    ])
                    ->read([
                        'owner_id',
                        'has_channel_email',
                        'has_channel_postal',
                        'has_channel_postal_registered',
                        'has_channel_postal_registered_receipt'
                    ]);

                if($communicationPreferences->count() === 0) {
                    $communicationPreferences = [[
                        'owner_id'                              => null,
                        'has_channel_email'                     => false,
                        'has_channel_postal'                    => false,
                        'has_channel_postal_registered'         => false,
                        'has_channel_postal_registered_receipt' => false
                    ]];
                }

                foreach($communicationPreferences as $communicationPreference) {
                    $owner_id = $communicationPreference['owner_id'];
                    $communication_methods = [
                            'email'                     => $communicationPreference['has_channel_email'],
                            'postal'                    => $communicationPreference['has_channel_postal'],
                            'postal_registered'         => $communicationPreference['has_channel_postal_registered'],
                            'postal_registered_receipt' => $communicationPreference['has_channel_postal_registered_receipt']
                        ];

                    // if not requested otherwise, fund requests must be sent through registered postal mail
                    if(!in_array(true, $communication_methods, true)) {
                        $communication_methods['postal_registered'] = true;
                    }

                    foreach($communication_methods as $communication_method => $communication_method_flag) {
                        if(!$communication_method_flag) {
                            continue;
                        }

                        FundRequestExecutionCorrespondence::create([
                            'condo_id'                  => $fundRequestExecution['condo_id'],
                            'fund_request_execution_id' => $id,
                            'ownership_id'              => $ownership_id,
                            'owner_id'                  => $owner_id,
                            'communication_method'      => $communication_method
                        ]);
                    }
                }
            }
        }
    }

    /**
     * Schedule the asynchronous generation of correspondence documents.
     */
    protected static function doScheduleFundRequestExecutionDocumentsGeneration($self, $cron) {
        foreach($self->ids() as $id) {
            $task_name = "realestate_funding_FundRequestExecution_generate-documents.{$id}";

            $cron->cancel($task_name);
            $cron->schedule(
                $task_name,
                time() + 1,
                'realestate_funding_FundRequestExecution_generate-documents',
                ['id' => $id]
            );
        }
    }

    protected static function doSendFundRequests($self, $cron, $values) {

        $self->read([
            'name',
            'condo_id',
            'fundings_exporting_task_id',
            'is_sending_disabled',
            'fund_request_execution_correspondences_ids' => ['communication_method']
        ]);

        foreach($self as $id => $fundRequestExecution) {
            $is_sending_disabled = false;
            // if given, `perform_sending` prevails over `is_sending_disabled`
            if(isset($values['perform_sending'])) {
                if(!$values['perform_sending']) {
                    $is_sending_disabled = true;
                }
            }
            // do not generate documents, export task & email if sending is disabled
            elseif($fundRequestExecution['is_sending_disabled']) {
                $is_sending_disabled = true;
            }

            // remove previously created exporting task (and lines), if any
            if($fundRequestExecution['fundings_exporting_task_id']) {
                ExportingTask::id($fundRequestExecution['fundings_exporting_task_id'])->delete(true);
            }

            $map_communication_methods = [];

            foreach($fundRequestExecution['fund_request_execution_correspondences_ids'] as $fund_request_execution_correspondence_id => $fundRequestExecutionCorrespondence) {
                // update global map to acknowledge that at least one correspondence uses that communication method
                $map_communication_methods[$fundRequestExecutionCorrespondence['communication_method']] = true;
            }

            if(!$is_sending_disabled) {
                if(isset($map_communication_methods['email'])) {
                    // schedule queuing of fund request emails
                    $task_name = "realestate.fundrequest.send-fundings.{$id}";
                    $cron->cancel($task_name);
                    $cron->schedule(
                        $task_name,
                        time() + (5 * 60),
                        'realestate_funding_FundRequestExecution_send-fundings-emails',
                        [
                            'id'  => $id
                        ]
                    );
                }

                // handle non-digital communication methods
                if(count(array_diff(array_keys($map_communication_methods), ['email'])) > 0) {

                    // schedule generation of a zip archive containing printable documents
                    $exportingTask = ExportingTask::create([
                            'name'          => "{$fundRequestExecution['name']} - Export des courriers de l'appel de fonds",
                            'condo_id'      => $fundRequestExecution['condo_id'],
                            'object_class'  => static::class,
                            'object_id'     => $id
                        ])
                        ->first();

                    foreach($map_communication_methods as $communication_method => $flag) {
                        if($communication_method === 'email') {
                            // #memo - exporting tasks are meant for documents
                            continue;
                        }
                        ExportingTaskLine::create([
                                'exporting_task_id' => $exportingTask['id'],
                                'name'              => "{$fundRequestExecution['name']} - Export de l'appel de fonds - {$communication_method}",
                                'controller'        => 'realestate_funding_FundRequestExecution_export-fundings-letters',
                                'params'            => json_encode([
                                        'id'                    => $id,
                                        'communication_method'  => $communication_method
                                    ])
                            ]);
                    }

                    self::id($id)->update([
                            'fundings_exporting_task_id' => $exportingTask['id']
                        ]);
                }
            }
            self::id($id)->update(['is_sending_disabled' => $is_sending_disabled]);
        }

    }

    protected static function doUnlock($self, $cron) {
        $self->read(['status', 'condo_id', 'accounting_entry_id']);

        foreach($self as $id => $fundRequestExecution) {
            if($fundRequestExecution['status'] !== 'posted') {
                continue;
            }

            $cron->cancel("realestate_funding_FundRequestExecution_generate-documents.{$id}");
            $cron->cancel("realestate.fundrequest.send-fundings.{$id}");

            if($fundRequestExecution['accounting_entry_id']) {
                AccountingEntry::id($fundRequestExecution['accounting_entry_id'])->do('cancel');
            }

            $map_document_ids = [];

            // remove emails and correspondences, if any
            $fundRequestExecutionCorrespondences = FundRequestExecutionCorrespondence::search([
                    ['condo_id', '=', $fundRequestExecution['condo_id']],
                    ['fund_request_execution_id', '=', $id]
                ])
                ->read(['document_id']);

            $correspondence_ids = $fundRequestExecutionCorrespondences->ids();
            foreach($fundRequestExecutionCorrespondences as $correspondence_id => $fundRequestExecutionCorrespondence) {
                $cron->cancel("realestate_funding_FundRequestExecutionCorrespondence_generate-document.{$correspondence_id}");
                if($fundRequestExecutionCorrespondence['document_id']) {
                    $map_document_ids[$fundRequestExecutionCorrespondence['document_id']] = true;
                }
            }

            if(count($correspondence_ids) > 0) {
                $emails = Email::search([
                        ['object_class', '=', FundRequestExecutionCorrespondence::class],
                        ['object_id', 'in', $correspondence_ids]
                    ]);

                foreach($emails->ids() as $email_id) {
                    $cron->cancel("monitoring.check_email.{$email_id}");
                }

                $emails->delete(true);
                FundRequestExecutionCorrespondence::ids($correspondence_ids)->delete(true);
            }

            // remove exporting tasks and generated export documents, if any
            $exportingTasks = ExportingTask::search([
                    ['object_class', '=', static::class],
                    ['object_id', '=', $id]
                ])
                ->read(['exporting_task_lines_ids' => ['document_id']]);

            foreach($exportingTasks as $exportingTask) {
                foreach($exportingTask['exporting_task_lines_ids'] as $exportingTaskLine) {
                    if($exportingTaskLine['document_id']) {
                        $map_document_ids[$exportingTaskLine['document_id']] = true;
                    }
                }
            }

            $exporting_task_ids = $exportingTasks->ids();
            if(count($exporting_task_ids) > 0) {
                ExportingTaskLog::search(['task_id', 'in', $exporting_task_ids])->delete(true);
                ExportingTask::ids($exporting_task_ids)->delete(true);
            }

            // remove correspondence documents, if any
            $document_ids = Document::search([
                    ['condo_id', '=', $fundRequestExecution['condo_id']],
                    ['fund_request_execution_id', '=', $id]
                ])
                ->ids();

            foreach($document_ids as $document_id) {
                $map_document_ids[$document_id] = true;
            }

            if(count($map_document_ids) > 0) {
                Document::ids(array_keys($map_document_ids))->delete(true);
            }

            $funding_ids = Funding::search([
                    ['fund_request_execution_id', '=', $id],
                    ['funding_type', '=', 'fund_request']
                ])
                ->ids();

            $map_funding_ids = [];
            $map_funding_allocation_ids = [];

            foreach($funding_ids as $funding_id) {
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

            self::id($id)->update([
                'status'                      => 'proforma',
                'accounting_entry_id'         => null,
                'fundings_exporting_task_id'  => null
            ]);
        }
    }

    protected static function doCancel($self) {
        $self->do('unlock');

        $self->update([
                'status'                => 'cancelled',
                'accounting_entry_id'   => null
            ]);
    }

    /**
     * Generate accounting entries related to the fund request execution.
     * When an execution has been called, an accounting entry has been generated, and it can no longer be modified.
     * However, it is possible to cancel it by passing a cancellation entry (reversal).
     */
    protected static function doGenerateAccountingEntry($self) {

        $self->read([
                'condo_id',
                'name',
                'fiscal_year_id',
                'accounting_entry_id',
                'posting_date',
                'emission_date',
                'called_amount',
                'description',
                'fund_request_id' => ['request_type', 'request_account_id'],
                'execution_lines_ids' => ['ownership_id', 'called_amount']
            ]);

        foreach($self as $id => $requestExecution) {
            $logs = [];

            if($requestExecution['accounting_entry_id'] !== null) {
                AccountingEntry::id($requestExecution['accounting_entry_id'])->delete(true);
            }

            $journal = Journal::search([['condo_id', '=', $requestExecution['condo_id']], ['journal_type', '=', 'SALE']])->first();

            $logs[] = "Retrieved SALE journal id {$journal['id']}";

            // create an accounting entry
            $accountingEntry = AccountingEntry::create([
                    'condo_id'                  => $requestExecution['condo_id'],
                    'journal_id'                => $journal['id'],
                    'invoice_id'                => $id,
                    'fiscal_year_id'            => $requestExecution['fiscal_year_id'],
                    'entry_date'                => $requestExecution['posting_date'],
                    'origin_object_class'       => self::getType(),
                    'origin_object_id'          => $id,
                    'sale_invoice_id'           => $id,
                    'fund_request_execution_id' => $id
                ])
                ->first();

            $logs[] = "Created accounting entry id {$accountingEntry['id']}";

            // create the credit line
            AccountingEntryLine::create([
                    'condo_id'              => $requestExecution['condo_id'],
                    'accounting_entry_id'   => $accountingEntry['id'],
                    'description'           => $requestExecution['description'],
                    'account_id'            => $requestExecution['fund_request_id']['request_account_id'],
                    'debit'                 => $requestExecution['called_amount'] < 0.0 ? abs($requestExecution['called_amount']) : 0.0,
                    'credit'                => $requestExecution['called_amount'] > 0.0 ? abs($requestExecution['called_amount']) : 0.0
                ]);

            //create the debit lines
            $debit_operation_assignment = static::getDebitOperationAssignment($requestExecution['fund_request_id']['request_type']);
            $logs[] = "Retrieved debit operation assignment {$debit_operation_assignment}";

            foreach($requestExecution['execution_lines_ids'] as $execution_line_id => $executionLine) {

                $ownership_id = $executionLine['ownership_id'];
                // find the account based on operation_assignment
                $logs[] = "Fetching account for ownership {$ownership_id}";
                $ownershipAccount = Account::search([
                        ['condo_id', '=', $requestExecution['condo_id']],
                        ['ownership_id', '=', $ownership_id],
                        ['operation_assignment', '=', $debit_operation_assignment]
                    ])
                    ->first();

                if(!$ownershipAccount) {
                    throw new \Exception('missing_ownership_accounting_account', EQ_ERROR_INVALID_PARAM);
                }

                $logs[] = "Retrieved owner account {$ownershipAccount['id']}";

                AccountingEntryLine::create([
                        'condo_id'              => $requestExecution['condo_id'],
                        'accounting_entry_id'   => $accountingEntry['id'],
                        // #memo - in realestate package, 'sale_invoice_line_id' targets `ExpenseStatementOwnerLine` and `FundRequestExecutionLine`
                        'sale_invoice_line_id'  => $execution_line_id,
                        'description'           => $requestExecution['description'],
                        'account_id'            => $ownershipAccount['id'],
                        'debit'                 => $executionLine['called_amount'] > 0.0 ? abs($executionLine['called_amount']) : 0.0,
                        'credit'                => $executionLine['called_amount'] < 0.0 ? abs($executionLine['called_amount']) : 0.0
                    ]);
            }
            self::id($id)->update([
                    'accounting_entry_id' => $accountingEntry['id'],
                    'logs'  => implode("\n", $logs)
                ]);
        }

    }

    protected static function doCreateFundings($self) {

        $self->read([
                'condo_id',
                'posting_date',
                'due_date',
                'fiscal_year_id' => ['date_from'],
                'fiscal_period_id' => ['date_from', 'date_to'],
                'accounting_entry_id',
                'fund_request_id' => [
                    'id', 'name', 'request_type', 'request_account_id', 'request_bank_account_id'
                ],
                'execution_lines_ids' => ['ownership_id', 'called_amount', 'funding_id']
            ]);

        foreach($self as $id => $requestExecution) {

            // remove any fundings created by a previous execution attempt
            Funding::search([
                    ['fund_request_execution_id', '=', $id],
                    ['condo_id', '=', $requestExecution['condo_id']]
                ])
                ->do('remove');

            $debit_operation_assignment = static::getDebitOperationAssignment($requestExecution['fund_request_id']['request_type']);

            foreach($requestExecution['execution_lines_ids'] as $execution_line_id => $executionLine) {

                // pass-1 : retrieve AEL from execution line, create a funding for the ownership, and assign it to the AEL
                $ownership_id = $executionLine['ownership_id'];

                // find the account based on operation_assignment
                $logs[] = "Fetching account for ownership {$ownership_id}";

                // #memo - there is a distinction between Ownership accounting account to use:
                //  co_owners_owner_xxx for AEL & control_account for Fundings
                $ownershipAccount = Account::search([
                        ['condo_id', '=', $requestExecution['condo_id']],
                        ['ownership_id', '=', $ownership_id],
                        ['operation_assignment', '=', $debit_operation_assignment]
                    ])
                    ->first();

                if(!$ownershipAccount) {
                    throw new \Exception('missing_ownership_accounting_account', EQ_ERROR_INVALID_PARAM);
                }

                $logs[] = "Retrieved owner account {$ownershipAccount['id']}";

                $accountingEntryLine = AccountingEntryLine::search([
                        ['condo_id', '=', $requestExecution['condo_id']],
                        ['account_id', '=', $ownershipAccount['id']],
                        ['accounting_entry_id', '=', $requestExecution['accounting_entry_id']]
                    ])
                    ->read(['description'])
                    ->first();

                if(!$accountingEntryLine) {
                    throw new \Exception('missing_accounting_entry_line', EQ_ERROR_INVALID_PARAM);
                }

                // #memo - Fundings always use Ownership control_account
                $fundingOwnershipAccount = Account::search([
                        ['condo_id', '=', $requestExecution['condo_id']],
                        ['ownership_id', '=', $ownership_id],
                        ['is_control_account', '=', true]
                    ])
                    ->first();

                if(!$fundingOwnershipAccount) {
                    throw new \Exception('missing_ownership_accounting_account', EQ_ERROR_INVALID_PARAM);
                }

                // #memo - when importing historical data, we must be able to issue a funding in the past
                $issue_date = $requestExecution['posting_date'];
                $due_date = $requestExecution['due_date'];

                $remaining_due_amount = $executionLine['called_amount'];

                $ownershipFunding = Funding::create([
                        'condo_id'                  => $requestExecution['condo_id'],
                        // 'description'               => $requestExecution['fund_request_id']['name'],
                        'description'               => $accountingEntryLine['description'],
                        'fund_request_id'           => $requestExecution['fund_request_id']['id'],
                        'fund_request_execution_id' => $id,
                        'ownership_id'              => $ownership_id,
                        'accounting_account_id'     => $fundingOwnershipAccount['id'],
                        'accounting_entry_line_id'  => $accountingEntryLine['id'],
                        'bank_account_id'           => $requestExecution['fund_request_id']['request_bank_account_id'],
                        'issue_date'                => $issue_date,
                        'due_date'                  => $due_date,
                        'due_amount'                => $remaining_due_amount,
                        'funding_type'              => 'fund_request'
                    ])
                    ->first();

                // pass-2 : attempt to balance created ownership Funding with pending fundings of opposite sign

                if(abs($remaining_due_amount) >= 0.01) {
                    $sign = ($remaining_due_amount >= 0) ? 1.0 : -1.0;

                    // retrieve non-empty fundings relating to the targeted ownership with opposite sign
                    $fundings = Funding::search(
                            [
                                ['condo_id', '=', $requestExecution['condo_id']],
                                ['accounting_account_id', '=', $fundingOwnershipAccount['id']],
                                ['status', '<>', 'balanced'],
                                ['is_cancelled', '=', false],
                                // #memo - called amounts for fund requests are always positive
                                ['remaining_amount', ($sign > 0) ? '<' : '>', 0]
                            ],
                            ['sort' => ['issue_date' => 'asc']]
                        )
                        ->read(['remaining_amount', 'accounting_entry_line_id']);

                    foreach($fundings as $funding_id => $funding) {
                        if($ownershipFunding['id'] === $funding_id) {
                            continue;
                        }

                        $delta = min(
                            abs($remaining_due_amount),
                            abs($funding['remaining_amount'])
                        );

                        $signed_delta = round($sign * $delta, 2);

                        $fundingAllocationA = FundingAllocation::create([
                                'condo_id'                  => $requestExecution['condo_id'],
                                'amount'                    => -$signed_delta,
                                'receipt_date'              => $requestExecution['posting_date'],
                                'origin_object_class'       => 'realestate\funding\FundRequestExecution',
                                'origin_object_id'          => $id,
                                'fund_request_execution_id' => $id,
                                'accounting_entry_line_id'  => $accountingEntryLine['id'],
                                'funding_id'                => $funding_id
                            ])
                            ->first();

                        $fundingAllocationB = FundingAllocation::create([
                                'condo_id'                  => $requestExecution['condo_id'],
                                'amount'                    => $signed_delta,
                                'receipt_date'              => $requestExecution['posting_date'],
                                'origin_object_class'       => 'realestate\funding\FundRequestExecution',
                                'origin_object_id'          => $id,
                                'fund_request_execution_id' => $id,
                                'accounting_entry_line_id'  => $accountingEntryLine['id'],
                                'funding_id'                => $ownershipFunding['id'],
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

                        $remaining_due_amount -= $signed_delta;
                        if(abs($remaining_due_amount) < 0.01) {
                            break;
                        }
                    }
                }

                Funding::id($ownershipFunding['id'])->do('refresh_status');

            }
        }
    }

}
