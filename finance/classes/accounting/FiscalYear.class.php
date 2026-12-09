<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace finance\accounting;

use documents\Document;
use documents\export\ExportingTask;
use documents\export\ExportingTaskLine;
use equal\orm\Model;
use finance\bank\BankStatementLine;
use fmt\setting\Setting;
use fmt\setting\SettingSequence;
use realestate\funding\ExpenseStatement;
use realestate\funding\FundRequestExecution;
use realestate\purchase\accounting\invoice\PurchaseInvoice;
use realestate\property\Condominium;

class FiscalYear extends Model {

    public static function getName() {
        return "Fiscal Year";
    }

    public static function getLink() {
        return "/app/#/condo/:condo_id/accounting/fiscal-year/object.id";
    }

    public static function getColumns() {
        return [

            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the fiscal year refers to.",
                'help'              => "When a fiscal year is not linked to a condominium, it relates to the organisation itself.",
                'foreign_object'    => 'realestate\property\Condominium',
                'readonly'          => true
            ],

            'organisation_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'identity\Organisation',
                'description'       => "The organisation the chart belongs to.",
                'default'           => 1
            ],

            'fiscal_period_frequency' => [
                'type'              => 'string',
                'selection'         => [
                    'A' => 'Annually',
                    'S' => 'Semi-Annually',
                    'T' => 'Tertially' ,
                    'Q' => 'Quarterly'
                ],
                'description'       => 'List of employees assigned to the management of the condominium.',
                'help'              => 'This value is provided at creation and can originate either from condominium settings or entered manually.',
                'default'           => 'Q'
                /*
                1 Annually (12 months)	    A (A1)
                2 Semi-Annually (6 months)  S (S1, S2)
                3 Tertially (4 months)	    T (T1, T2, T3)
                4 Quarterly (3 months)	    Q (Q1, Q2, Q3, Q4)
                ['A' => 1, 'S' => 2, 'T' => 3, 'Q' => 4]
                */
            ],

            'fiscal_periods_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'finance\accounting\FiscalPeriod',
                'foreign_field'     => 'fiscal_year_id',
                'description'       => "The fiscal periods related to the fiscal year.",
                'order'             => 'code',
                'domain'            => [['condo_id', '=', 'object.condo_id'], ['condo_id', '<>', null]],
                'ondetach'          => 'delete'
            ],

            'opening_balance_id' => [
                'type'              => 'many2one',
                'description'       => "The opening balance of the fiscal year.",
                'foreign_object'    => 'finance\accounting\OpeningBalance',
                'ondelete'          => 'null'
            ],

            'closing_balance_id' => [
                'type'              => 'many2one',
                'description'       => "The closing (final) balance of the whole fiscal year.",
                'help'              => "The closing balance is generated once, when the fiscal year reaches the 'closed' status. Distinct closing balances can be generated for the periods of the fiscal year.",
                'foreign_object'    => 'finance\accounting\ClosingBalance',
                'ondelete'          => 'null'
            ],

            'closing_balances_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'finance\accounting\ClosingBalance',
                'foreign_field'     => 'fiscal_year_id',
                'description'       => "The closing balance that refer to the fiscal year."
            ],

            'name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'function'          => 'calcName',
                'store'             => true,
                'description'       => 'Label for identifying the fiscal year.'
            ],

            'code' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'function'          => 'calcCode',
                'store'             => true,
                'description'       => 'Code for identifying the fiscal year, based on start and nd dates.'
            ],

            'is_first' => [
                'type'              => 'boolean',
                'description'       => 'Flag marking the Fiscal Year as the very first for the condominium..',
                'help'              => "If set, no previous fiscal year can be created. Opening MiscOp can only be made on first Fiscal Year.",
                'default'           => false
            ],

            'date_from' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'First day of the fiscal year (included).',
                'dependents'        => ['name', 'code', 'previous_fiscal_year_id']
            ],

            'date_to' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Last day of the fiscal year (included).',
                'dependents'        => ['name', 'code', 'previous_fiscal_year_id']
            ],

            'previous_fiscal_year_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'finance\accounting\FiscalYear',
                'function'          => 'calcPreviousFiscalYearId',
                'store'             => true,
                'description'       => "The directly previous fiscal year, if any.",
                'help'              => "This field set automatically and is dedicated to checks prior to performing some operations."
            ],

            'fund_requests_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\funding\FundRequest',
                'foreign_field'     => 'fiscal_year_id',
                'description'       => "Fund requests relating to the fiscal year."
            ],

            'fund_request_executions_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\funding\FundRequestExecution',
                'foreign_field'     => 'fiscal_year_id',
                'description'       => "Fund requests relating to the fiscal year."
            ],

            'status' => [
                'type'              => 'string',
                'selection'         => [
                    'draft',
                    'preopen',
                    'open',
                    'preclosed',
                    'closed'
                ],
                'default'           => 'draft',
                'description'       => 'Status of the fiscal year.',
                'dependents'        => ['name']
            ]

        ];
    }

    /**
     * This method is just for display and can be adapted if necessary
     */
    protected static function calcName($self) {
        $result = [];
        $self->read(['condo_id' => ['name'], 'status', 'date_from', 'date_to']);
        foreach($self as $id => $year) {
            if(!$year['date_from'] || !$year['date_to']) {
                continue;
            }

            $year_from = date('Y', $year['date_from']);
            $year_to = date('Y', $year['date_to']);

            $name = $year_from;

            if(strcmp($year_from, $year_to) !== 0) {
                $name .= '-' . $year_to;
            }
            $result[$id] = $name . ' (' . $year['status'] . ')';
        }
        return $result;
    }

    /**
     * This method cannot be changed: code is used as reference and its format must be kept as is.
     */
    protected static function calcCode($self) {
        $result = [];
        $self->read(['date_from', 'date_to']);
        foreach($self as $id => $fiscalYear) {
            $fiscal_year_from = date('Y', $fiscalYear['date_from']);
            $fiscal_year_to = date('Y', $fiscalYear['date_to']);
            $result[$id] = substr($fiscal_year_from, -2) . ( ($fiscal_year_from === $fiscal_year_to) ? '' : '-' . substr($fiscal_year_to, -2));
        }
        return $result;
    }

    /**
     * Retrieve previous fiscal year, if any, based on given date_from.
     */
    protected static function calcPreviousFiscalYearId($self) {
        $result = [];
        $self->read(['condo_id', 'date_from']);
        foreach($self as $id => $fiscalYear) {
            $fiscalYear = self::search([
                    ['condo_id', '=', $fiscalYear['condo_id']],
                    ['date_to', '=', strtotime('-1 day', $fiscalYear['date_from'])]
                ])
                ->read(['id'])
                ->first();

            if($fiscalYear) {
                $result[$id] = $fiscalYear['id'];
            }
        }
        return $result;
    }

    public static function getActions() {
        return [
            'generate_periods' => [
                'description'   => 'Generate the periods according to the fiscal year definition.',
                'policies'      => [],
                'function'      => 'doGeneratePeriods'
            ],
            'refresh_fiscal_assignments' => [
                'description'   => 'Refresh fiscal year and fiscal period assignments on related accounting objects.',
                'policies'      => [],
                'function'      => 'doRefreshFiscalAssignments'
            ],
            'generate_sequences' => [
                'description'   => 'Generate the mandatory sequences for the fiscal year.',
                'policies'      => ['can_generate_sequences'],
                'function'      => 'doGenerateSequences'
            ],
            'reschedule_sequences' => [
                'description'   => 'Reset sequences associated with previous fiscal year codes and generate the mandatory current sequences.',
                'help'          => 'This action resets sequence counters before related accounting documents are renumbered.',
                'policies'      => ['can_generate_sequences', 'can_reschedule_sequences'],
                'function'      => 'doRescheduleSequences'
            ],
            'reschedule' => [
                'description'   => 'Update the fiscal year dates.',
                'policies'      => ['can_reschedule'],
                'function'      => 'doReschedule'
            ],
            'attempt_transition' => [
                'description'   => 'Attempt to apply a transition on the FiscalYear.',
                'policies'      => [],
                'function'      => 'doAttemptTransition'
            ],
            'generate_closing_documents' => [
                'description'   => 'Schedule the creation of necessary documents when the fiscal year is closed.',
                'policies'      => ['can_generate_closing_documents'],
                'function'      => 'doGenerateClosingDocuments'
            ],
            'export_documents' => [
                'description'   => 'Create an exporting task to export documents related to the fiscal year.',
                'policies'      => ['can_export_documents'],
                'function'      => 'doExportDocuments'
            ],
            'export_documents_as_consolidated_pdf' => [
                'description'   => 'Create an exporting task to export documents related to the fiscal year as a consolidated PDF.',
                'policies'      => ['can_export_documents'],
                'function'      => 'doExportDocumentsAsConsolidatedPdf'
            ]
        ];
    }

    public static function getWorkflow() {
        return [
            'draft' => [
                'description' => 'Draft fiscal year, still waiting to be completed for validation.',
                'icon' => 'draw',
                'transitions' => [
                    'preopen' => [
                        'description' => 'Prepare the fiscal year for opening.',
                        'help' => 'The fiscal year must be a consistent draft and must not precede an already open fiscal year. Missing periods are generated, period codes and names are refreshed, mandatory sequences are generated, and a following draft fiscal year is created when needed.',
                        'policies' => [
                            'can_preopen'
                        ],
                        'onbefore' => 'onbeforePreopen',
                        'onafter' => 'onafterPreopen',
                        'status' => 'preopen'
                    ],
                    'open' => [
                        'description' => 'Open the fiscal year for accounting entries.',
                        'help' => 'The fiscal year must be pre-opened and consistent, and a following fiscal year must be ready for pre-opening. Opening also pre-opens the following fiscal year and makes this one the current fiscal year.',
                        'onafter' => 'onafterOpen',
                        'policies' => [
                            'can_open'
                        ],
                        'status' => 'open'
                    ],
                ],
            ],
            'preopen' => [
                'description' => 'Draft fiscal year, still waiting to be completed for validation.',
                'icon' => 'drive_file_rename_outline',
                'transitions' => [
                    'open' => [
                        'description' => 'Open the fiscal year for accounting entries.',
                        'help' => 'The fiscal year must be pre-opened and consistent, and a following fiscal year must be ready for pre-opening. Opening also pre-opens the following fiscal year and makes this one the current fiscal year.',
                        'onafter' => 'onafterOpen',
                        'policies' => [
                            'can_open',
                        ],
                        'status' => 'open',
                    ],
                ],
            ],
            'open' => [
                'description' => 'Currently open fiscal year, keeping on receiving new accounting entries.',
                'icon' => 'pending',
                'transitions' => [
                    'preclose' => [
                        'description' => 'Pre-close the fiscal year and generate a provisional closing balance.',
                        'help' => 'This transition is normally triggered when the last fiscal period is pre-closed. The previous fiscal year, if any, must be closed, and all periods must be pre-closed or closed.',
                        'onafter' => 'onafterPreclose',
                        'policies' => [
                            'can_preclose',
                        ],
                        'status' => 'preclosed',
                    ],
                    'close' => [
                        'description' => 'Close the fiscal year and generate its final closing balance.',
                        'help' => "This transition is normally triggered when the last period's expense statement is posted. A following fiscal year must be pre-opened or open; its opening balance is generated and it is opened automatically when needed.",
                        'onbefore' => 'onbeforeClose',
                        'onafter' => 'onafterClose',
                        'policies' => [
                            'can_close',
                        ],
                        'status' => 'closed',
                    ],
                ],
            ],
            'preclosed' => [
                'description' => 'Preclosed fiscal year, still waiting to be completed for validation.',
                'icon' => 'lock_open',
                'transitions' => [
                    'close' => [
                        'description' => 'Close the fiscal year and generate its final closing balance.',
                        'help' => "This transition is normally triggered when the last period's expense statement is posted. A following fiscal year must be pre-opened or open; its opening balance is generated and it is opened automatically when needed.",
                        'onbefore' => 'onbeforeClose',
                        'onafter' => 'onafterClose',
                        'policies' => [
                            'can_close',
                        ],
                        'status' => 'closed',
                    ],
                ],
            ],
            'closed' => [
                'description' => 'Draft fiscal year, still waiting to be completed for validation.',
                'icon' => 'lock',
                'transitions' => [
                    'repreclose' => [
                        'description' => 'Return the fiscal year to pre-closed status and reverse its closing effects.',
                        'help' => 'Only the latest closed fiscal year can be reopened. A following fiscal year must exist and the previous one, if any, must be closed. The last period is returned to pre-closed, its posted expense statement is unlocked, and the closing and following opening balances are removed.',
                        'policies' => [
                            'can_repreclose',
                        ],
                        'onafter' => 'onafterRePreclose',
                        'status' => 'preclosed',
                    ],
                ],
            ],
        ];
    }

    public static function getPolicies(): array {
        return [
            'can_preopen' => [
                'description' => 'Verifies that a fiscal year can be opened according its configuration.',
                'function'    => 'policyCanPreopen'
            ],
            'can_open' => [
                'description' => 'Verifies that a fiscal year can be opened according its configuration.',
                'function'    => 'policyCanOpen'
            ],
            'can_preclose' => [
                'description' => 'Verifies that a fiscal year can be set (or set back) to preclosed status.',
                'function'    => 'policyCanPreclose'
            ],
            'can_close' => [
                'description' => 'Verifies that a fiscal year can be closed according its configuration.',
                'function'    => 'policyCanClose'
            ],
            'can_repreclose' => [
                'description' => 'Verifies that a fiscal year can be set back to preclosed status.',
                'function'    => 'policyCanRePreclose'
            ],
            'can_open_fiscal_year' => [
                'description' => 'Verifies that a fiscal year can be opened according to user roles.',
                'function'    => 'policyCanOpenFiscalYear'
            ],
            'can_generate_sequences' => [
                'description' => 'Verifies that a sequences can be generated.',
                'function'    => 'policyCanGenerateSequence'
            ],
            'can_reschedule_sequences' => [
                'description' => 'Verifies that fiscal year sequences can be rescheduled.',
                'function'    => 'policyCanRescheduleSequences'
            ],
            'can_reschedule' => [
                'description' => 'Verifies that the fiscal year dates can be updated.',
                'function'    => 'policyCanReschedule'
            ],
            'can_export_documents' => [
                'description' => 'Verifies that the documents can be exported.',
                'function'    => 'policyCanExportDocuments'
            ],
            'can_generate_closing_documents' => [
                'description' => 'Verifies that the closing documents can be generated.',
                'function'    => 'policyCanGenerateClosingDocuments'
            ]
        ];
    }

    protected static function policyCanReschedule($self, $values): array {
        $result = [];
        $date_values = array_intersect_key($values, array_flip(['date_from', 'date_to']));
        $fiscal_period_frequency = $values['fiscal_period_frequency'] ?? null;
        $force_single_period = (bool) ($values['force_single_period'] ?? false);

        $self->read(['status', 'condo_id', 'is_first', 'opening_balance_id', 'date_from', 'date_to', 'fiscal_period_frequency']);
        foreach($self as $id => $fiscalYear) {
            if(!count($date_values) && $fiscal_period_frequency === null) {
                $result[$id] = [
                    'missing_reschedule_values' => 'At least one fiscal year date or the fiscal period frequency must be provided.'
                ];
                continue;
            }

            if(in_array($fiscalYear['status'], ['preclosed', 'closed'], true)) {
                $result[$id] = [
                    'fiscal_year_not_reschedulable' => 'Preclosed or closed fiscal year dates cannot be modified.'
                ];
                continue;
            }

            if(
                $fiscal_period_frequency !== null
                && !in_array($fiscal_period_frequency, ['A', 'S', 'T', 'Q'], true)
            ) {
                $result[$id] = [
                    'invalid_fiscal_period_frequency' => 'Invalid fiscal period frequency.'
                ];
                continue;
            }

            if(
                $force_single_period
                && ($fiscal_period_frequency ?? $fiscalYear['fiscal_period_frequency']) !== 'A'
            ) {
                $result[$id] = [
                    'force_single_period_requires_annual_frequency' => 'A single fiscal period can only be forced for an annual frequency.'
                ];
                continue;
            }

            $date_from = $date_values['date_from'] ?? $fiscalYear['date_from'];
            $date_to = $date_values['date_to'] ?? $fiscalYear['date_to'];

            if(
                (!$fiscalYear['is_first'] || $fiscalYear['opening_balance_id'])
                && $date_from !== $fiscalYear['date_from']
            ) {
                $result[$id] = [
                    'date_from_not_editable' => 'Only the start date of a first fiscal year without an opening balance can be modified.'
                ];
                continue;
            }

            if(!$date_from || !$date_to || $date_from >= $date_to) {
                $result[$id] = [
                    'invalid_date_range' => 'Fiscal year start date must precede its end date.'
                ];
                continue;
            }

            $frequency_changed = $fiscal_period_frequency !== null
                && $fiscal_period_frequency !== $fiscalYear['fiscal_period_frequency'];

            if(
                $date_from === $fiscalYear['date_from']
                && $date_to === $fiscalYear['date_to']
                && !$frequency_changed
                && !$force_single_period
            ) {
                continue;
            }

            /*
            if(!in_array(self::computeFiscalYearDuration($date_from, $date_to), [365, 366], true)) {
                $result[$id] = [
                    'invalid_fiscal_year_duration' => 'Fiscal year duration must be 365 or 366 days.'
                ];
                continue;
            }
            */

            if(!$fiscalYear['is_first']) {
                $previousFiscalYear = self::search([
                        ['condo_id', '=', $fiscalYear['condo_id']],
                        ['id', '<>', $id],
                        ['date_from', '<', $fiscalYear['date_from']]
                    ],
                    ['limit' => 1, 'sort' => ['date_from' => 'desc']]
                )
                ->read(['date_to'])
                ->first();

                if(!$previousFiscalYear) {
                    $result[$id] = [
                        'missing_previous_fiscal_year' => 'Previous fiscal year is required.'
                    ];
                    continue;
                }

                $expected_date_from = strtotime(date('Y-m-d 00:00:00', $previousFiscalYear['date_to']) . ' +1 day');
                if($date_from !== $expected_date_from) {
                    $result[$id] = [
                        'non_contiguous_previous_fiscal_year' => 'Fiscal year must start on the day following the previous fiscal year.'
                    ];
                    continue;
                }
            }

            $affected_fiscal_years = self::computeRescheduledFiscalYears(
                $id,
                $fiscalYear['condo_id'],
                $fiscalYear['date_from'],
                $fiscalYear['date_to'],
                $date_from,
                $date_to
            );
            $affected_fiscal_years_ids = array_keys($affected_fiscal_years);

            /*
            $has_invalid_fiscal_year_duration = false;
            foreach($affected_fiscal_years as $dates) {
                if(!in_array($dates['duration'], [365, 366], true)) {
                    $has_invalid_fiscal_year_duration = true;
                    break;
                }
            }

            if($has_invalid_fiscal_year_duration) {
                $result[$id] = [
                    'invalid_fiscal_year_duration' => 'Every affected fiscal year must last 365 or 366 days.'
                ];
                continue;
            }
            */

            if(FiscalPeriod::search([
                    ['fiscal_year_id', 'in', $affected_fiscal_years_ids],
                    ['status', 'in', ['closed']]
                ])
                ->count() > 0
            ) {
                $result[$id] = [
                    'closed_fiscal_period_exists' => 'A closed fiscal period exists in an affected fiscal year.'
                ];
                continue;
            }

            $has_accounting_entry_changing_fiscal_year = false;
            foreach($affected_fiscal_years as $fiscal_year_id => $dates) {
                if(AccountingEntry::search([
                        [
                            ['fiscal_year_id', '=', $fiscal_year_id],
                            ['entry_date', '<', $dates['date_from']]
                        ],
                        [
                            ['fiscal_year_id', '=', $fiscal_year_id],
                            ['entry_date', '>', $dates['date_to']]
                        ]
                    ])
                    ->count() > 0
                ) {
                    $has_accounting_entry_changing_fiscal_year = true;
                    break;
                }
            }

            if($has_accounting_entry_changing_fiscal_year) {
                $result[$id] = [
                    'accounting_entry_changes_fiscal_year' => 'An accounting entry would be assigned to another fiscal year.'
                ];
                continue;
            }

            $projected_fiscal_year_ranges = self::computeProjectedFiscalYearRanges(
                $fiscalYear['condo_id'],
                $affected_fiscal_years
            );

            $dated_objects = [
                [
                    'collection' => MiscOperation::search([
                        'fiscal_year_id', 'in', $affected_fiscal_years_ids
                    ]),
                    'date_field' => 'posting_date'
                ],
                [
                    'collection' => PurchaseInvoice::search([
                        'fiscal_year_id', 'in', $affected_fiscal_years_ids
                    ]),
                    'date_field' => 'posting_date'
                ],
                [
                    'collection' => FundRequestExecution::search([
                        'fiscal_year_id', 'in', $affected_fiscal_years_ids
                    ]),
                    'date_field' => 'posting_date'
                ],
                [
                    'collection' => BankStatementLine::search([
                        'fiscal_year_id', 'in', $affected_fiscal_years_ids
                    ]),
                    'date_field' => 'date'
                ]
            ];

            foreach($dated_objects as $dated_object) {
                if(self::hasUnassignableDate(
                    $dated_object['collection'],
                    $dated_object['date_field'],
                    $projected_fiscal_year_ranges
                )) {
                    $result[$id] = [
                        'missing_projected_fiscal_assignment' => 'An accounting object would no longer belong to a fiscal year.'
                    ];
                    continue 2;
                }
            }

            if(ExpenseStatement::search([
                    ['fiscal_year_id', 'in', $affected_fiscal_years_ids],
                    ['status', '<>', 'proforma']
                ])
                ->count() > 0
            ) {
                $result[$id] = [
                    'non_proforma_expense_statement_exists' => 'A non-proforma expense statement exists in an affected fiscal year.'
                ];
                continue;
            }

            if(ClosingBalance::search([
                    ['fiscal_year_id', 'in', $affected_fiscal_years_ids]
                ])
                ->count() > 0
            ) {
                $result[$id] = [
                    'closing_balance_exists' => 'A closing balance exists in an affected fiscal year.'
                ];
            }
        }

        return $result;
    }

    private static function computeRescheduledFiscalYears(
        $id,
        $condo_id,
        $current_date_from,
        $current_date_to,
        $date_from,
        $date_to
    ): array {
        $result = [
            $id => [
                'date_from' => $date_from,
                'date_to'   => $date_to,
                'duration'  => self::computeFiscalYearDuration($date_from, $date_to)
            ]
        ];

        if($date_to === $current_date_to) {
            return $result;
        }

        $next_date_from = strtotime(date('Y-m-d 00:00:00', $date_to) . ' +1 day');
        $futureFiscalYears = self::search([
                ['condo_id', '=', $condo_id],
                ['id', '<>', $id],
                ['date_from', '>', $current_date_from]
            ],
            ['sort' => ['date_from' => 'asc']]
        )
        ->read(['date_from', 'date_to']);

        foreach($futureFiscalYears as $future_id => $futureFiscalYear) {
            $next_date_to = strtotime(
                date('Y-m-d 00:00:00', $next_date_from) . ' +1 year -1 day'
            );
            $duration = self::computeFiscalYearDuration($next_date_from, $next_date_to);

            if(
                $next_date_from === $futureFiscalYear['date_from']
                && $next_date_to === $futureFiscalYear['date_to']
            ) {
                break;
            }

            $result[$future_id] = [
                'date_from' => $next_date_from,
                'date_to'   => $next_date_to,
                'duration'  => $duration
            ];
            $next_date_from = strtotime(date('Y-m-d 00:00:00', $next_date_to) . ' +1 day');
        }

        return $result;
    }

    private static function computeFiscalYearDuration($date_from, $date_to): int {
        $start = new \DateTimeImmutable(date('Y-m-d', $date_from));
        $end = new \DateTimeImmutable(date('Y-m-d', $date_to));

        return (int) $start->diff($end)->format('%r%a') + 1;
    }

    private static function computeProjectedFiscalYearRanges($condo_id, array $reschedule_plan): array {
        $ranges = [];

        $fiscalYears = self::search([
                ['condo_id', '=', $condo_id]
            ])
            ->read(['date_from', 'date_to']);

        foreach($fiscalYears as $id => $fiscalYear) {
            $ranges[$id] = $reschedule_plan[$id] ?? [
                'date_from' => $fiscalYear['date_from'],
                'date_to'   => $fiscalYear['date_to']
            ];
        }

        return $ranges;
    }

    private static function hasUnassignableDate($objects, $date_field, array $fiscal_year_ranges): bool {
        $objects->read([$date_field]);

        foreach($objects as $object) {
            $date = $object[$date_field] ?? null;
            if(!$date) {
                return true;
            }

            $has_fiscal_year = false;
            foreach($fiscal_year_ranges as $range) {
                if($date >= $range['date_from'] && $date <= $range['date_to']) {
                    $has_fiscal_year = true;
                    break;
                }
            }

            if(!$has_fiscal_year) {
                return true;
            }
        }

        return false;
    }

    protected static function policyCanGenerateSequence($self) {
        $result = [];
        $self->read(['condo_id', 'code', 'fiscal_periods_ids' => ['code']]);
        foreach($self as $id => $fiscalYear) {

            if(!isset($fiscalYear['code'])) {
                $result[$id] = [
                    'missing_fiscal_year_code' => 'Fiscal year without code.'
                ];
            }

            // init mandatory sequences
            foreach($fiscalYear['fiscal_periods_ids'] as $period_id => $fiscalPeriod) {
                if(!isset($fiscalPeriod['code'])) {
                    $result[$id] = [
                        'missing_fiscal_period_code' => 'Fiscal period without code.'
                    ];
                }
            }
        }
        return $result;
    }

    protected static function policyCanRescheduleSequences($self, $values): array {
        $result = [];
        $previous_fiscal_year_codes = $values['previous_fiscal_year_codes'] ?? [];
        if(!is_array($previous_fiscal_year_codes)) {
            $previous_fiscal_year_codes = [];
        }

        foreach($self->ids() as $id) {
            if(
                !isset($previous_fiscal_year_codes[$id])
                || !is_string($previous_fiscal_year_codes[$id])
                || trim($previous_fiscal_year_codes[$id]) === ''
            ) {
                $result[$id] = [
                    'missing_previous_fiscal_year_code' => 'Previous fiscal year code is required to reschedule its sequences.'
                ];
            }
        }

        return $result;
    }

    /**
     * @param \equal\orm\Collection             $self
     * @param \equal\auth\AuthenticationManager $auth
     * @param \fmt\access\AccessController      $access
     */
    protected static function policyCanOpenFiscalYear($self, $auth, $access) {
        $user_id = $auth->userId();

        $result = [];

        $self->read(['condo_id' => ['id', 'creator']]);

        foreach($self as $id => $fiscalYear) {
            if($fiscalYear['condo_id']['creator'] === $user_id) {
                // #memo - this is necessary to allow auto opening at Condo import from an XLS file
                continue;
            }
            if(!$access->userHasCondoRole($user_id, ['manager', 'accountant'], $fiscalYear['condo_id']['id'])) {
                $result[$id] = [
                    'not_allowed' => 'User missing mandatory role.'
                ];
            }
        }

        return $result;
    }

    protected static function policyCanClose($self): array {
        $result = [];
        $self->read(['status', 'condo_id', 'date_to']);
        foreach($self as $id => $fiscalYear) {
            if(!in_array($fiscalYear['status'], ['open', 'preclosed'])) {
                $result[$id] = [
                    'invalid_status' => 'Fiscal year status must be open or preclosed.'
                ];
                continue;
            }
            // take the year that immediately succeeds the current one, whatever its status
            $nextFiscalYear = self::search([
                        ['condo_id', '=', $fiscalYear['condo_id']],
                        ['date_from', '>', $fiscalYear['date_to']]
                    ],
                    ['sort' => ['date_from' => 'asc']]
                )
                ->read(['status'])
                ->first();

            if(!$nextFiscalYear) {
                $result[$id] = [
                    'missing_mandatory_next_fiscal_year' => 'Next fiscal year must exist.'
                ];
                continue;
            }

            if(!in_array($nextFiscalYear['status'], ['open', 'preopen'], true)) {
                $result[$id] = [
                    'invalid_status_for_next_fiscal_year' => 'Next fiscal year status must be open or preopen.'
                ];
                continue;
            }

        }

        return $result;
    }

    protected static function policyCanPreopen($self): array {
        $result = [];
        $self->read(['status', 'condo_id', 'date_to']);

        foreach($self as $id => $fiscalYear) {
            // status of fiscal year must be 'draft'
            if($fiscalYear['status'] !== 'draft') {
                $result[$id] = [
                    'invalid_status' => 'Fiscal year status must be draft.'
                ];
                continue;
            }

            // a preopen year cannot preceed an open year
            $fiscalYears = FiscalYear::search([
                    ['condo_id', '=', $fiscalYear['condo_id']],
                    ['date_from', '>', $fiscalYear['date_to']],
                    ['id', '<>', $id],
                    ['status', '=', 'open']
                ]);

            if($fiscalYears->count() > 0) {
                $result[$id] = [
                    'invalid_status' => 'Fiscal year cannot preceed a fiscal year already open.'
                ];
                continue;
            }

            $inconsistency = self::computeIsValid($id, false);
            if(count($inconsistency)) {
                $result[$id] = $inconsistency;
            }
        }
        return $result;
    }

    protected static function policyCanOpen($self): array {
        $result = [];
        $self->read(['status', 'previous_fiscal_year_id', 'date_from', 'date_to', 'condo_id']);

        foreach($self as $id => $fiscalYear) {

            $nextFiscalYears = self::search([
                        ['id', '<>', $id],
                        ['date_from', '>', $fiscalYear['date_to']],
                        ['condo_id', '=', $fiscalYear['condo_id']]
                    ],
                    ['limit' => 1, 'sort'  => ['date_from' => 'asc']]
                )
                ->read(['status']);

            $nextFiscalYear = $nextFiscalYears->first();

            if(!$nextFiscalYear) {
                $result[$id] = [
                    'missing_next_fiscal_year' => 'Next fiscal year must exist.'
                ];
                continue;
            }

            if($nextFiscalYear['status'] !== 'preopen') {
                if(!empty(self::policyCanPreopen($nextFiscalYears))) {
                    $result[$id] = [
                        'invalid_next_fiscal_year' => 'Next fiscal year cannot be pre opened.'
                    ];
                    continue;
                }
            }

            // status of fiscal year must be 'preopen'
            if($fiscalYear['status'] != 'preopen') {
                $result[$id] = [
                    'invalid_fiscal_year' => 'Fiscal year is not in preopen status.'
                ];
                continue;
            }

            /*
            if($fiscalYear['previous_fiscal_year_id']) {
                if(!empty(self::policyCanPreclose(self::id($fiscalYear['previous_fiscal_year_id'])))) {
                    $result[$id] = [
                        'invalid_previous_fiscal_year' => 'Previous fiscal year cannot be pre closed.'
                    ];
                    continue;
                }
            }
            */

            // fiscal year and periods must be consistent (each year and period must immediately follow the previous one)
            $inconsistency = self::computeIsValid($id);
            if(count($inconsistency)) {
                $result[$id] = $inconsistency;
            }
        }
        return $result;
    }

    protected static function policyCanPreclose($self): array {
        $result = [];
        $self->read([
            'status', 'condo_id', 'date_to',
            'fiscal_periods_ids' => ['status'],
            'previous_fiscal_year_id' => ['status']
        ]);

        foreach($self as $id => $fiscalYear) {
            if($fiscalYear['status'] !== 'open') {
                $result[$id] = [
                    'invalid_status' => 'Fiscal year status must be open or closed.'
                ];
                continue;
            }
            if($fiscalYear['previous_fiscal_year_id']) {
                // status of previous fiscal year, if any, must be 'closed'
                if($fiscalYear['previous_fiscal_year_id']['status'] !== 'closed') {
                    $result[$id] = [
                        'invalid_previous_year_status' => 'Fiscal year status must be closed or preclosed.'
                    ];
                    continue;
                }
            }
            // all periods of the fiscal year must be closed
            foreach($fiscalYear['fiscal_periods_ids'] as $fiscalPeriod) {
                if(!in_array($fiscalPeriod['status'], ['preclosed', 'closed'])) {
                    $result[$id] = [
                        'invalid_period_status' => 'All fiscal periods of the fiscal year must be closed.'
                    ];
                    continue 2;
                }
            }
        }
        return $result;
    }

    /**
     * Check for reverting from Closed to Preclosed status.
     * This is useful when the fiscal year is closed by mistake or when we need to reopen it for a short period of time (e.g. to make some adjustments after closing).
     */
    protected static function policyCanRePreclose($self): array {
        $result = [];
        $self->read(['status', 'condo_id', 'date_to', 'previous_fiscal_year_id' => ['status']]);

        foreach($self as $id => $fiscalYear) {
            // if we go back from 'closed' to 'preclosed', the fiscal year must be the latest closed one
            if($fiscalYear['status'] == 'closed') {
                $closedFiscalYears = self::search([
                    ['status', '=', 'closed'],
                    ['date_from', '>', $fiscalYear['date_to']],
                    ['condo_id', '=', $fiscalYear['condo_id']]
                ]);
                if(count($closedFiscalYears) > 0) {
                    $result[$id] = [
                        'cannot_be_reopen' => 'Fiscal year cannot be reopen while a more recent fiscal year is still closed.'
                    ];
                    continue;
                }
            }
            if($fiscalYear['status'] !== 'closed') {
                $result[$id] = [
                    'invalid_status' => 'Fiscal year status must be open or closed.'
                ];
                continue;
            }
            if($fiscalYear['previous_fiscal_year_id']) {
                // status of previous fiscal year, if any, must be 'closed'
                if($fiscalYear['previous_fiscal_year_id']['status'] !== 'closed') {
                    $result[$id] = [
                        'invalid_previous_year_status' => 'Fiscal year status must be closed or preclosed.'
                    ];
                    continue;
                }
            }
            // find the year that immediately succeeds the current one, whatever its status
            $nextFiscalYear = self::search([
                        ['condo_id', '=', $fiscalYear['condo_id']],
                        ['date_from', '>', $fiscalYear['date_to']]
                    ],
                    ['sort' => ['date_from' => 'asc']]
                )
                ->read(['status'])
                ->first();

            if(!$nextFiscalYear) {
                $result[$id] = [
                    'missing_next_year' => 'A next fiscal year must exist.'
                ];
                continue;
            }
        }
        return $result;
    }

    protected static function policyCanExportDocuments($self): array {
        $result = [];
        $self->read(['status']);
        foreach($self as $id => $fiscalYear) {
            if($fiscalYear['status'] !== 'closed') {
                $result[$id] = [
                    'fiscal_year_not_closed' => 'Fiscal year status must be closed.'
                ];
            }
        }

        return $result;
    }

    protected static function policyCanGenerateClosingDocuments($self): array {
        $result = [];
        $self->read(['status']);
        foreach($self as $id => $fiscalYear) {
            if($fiscalYear['status'] !== 'closed') {
                $result[$id] = [
                    'fiscal_year_not_closed' => 'Fiscal year status must be closed.'
                ];
            }
        }

        return $result;
    }

    protected static function doReschedule($self, $values) {
        $date_values = array_intersect_key($values, array_flip(['date_from', 'date_to']));
        $fiscal_period_frequency = $values['fiscal_period_frequency'] ?? null;
        $force_single_period = (bool) ($values['force_single_period'] ?? false);
        $reschedule_plan = [];
        $frequency_updates = [];

        // 1. Update the frequency and compute the complete propagation plan.
        $self->read(['condo_id', 'date_from', 'date_to', 'fiscal_period_frequency']);
        foreach($self as $id => $fiscalYear) {
            $date_from = $date_values['date_from'] ?? $fiscalYear['date_from'];
            $date_to = $date_values['date_to'] ?? $fiscalYear['date_to'];

            $frequency_changed = $fiscal_period_frequency !== null
                && $fiscal_period_frequency !== $fiscalYear['fiscal_period_frequency'];

            if($frequency_changed) {
                $frequency_updates[$id] = $fiscal_period_frequency;
            }

            if(
                $date_from === $fiscalYear['date_from']
                && $date_to === $fiscalYear['date_to']
                && !$frequency_changed
                && !$force_single_period
            ) {
                continue;
            }

            $reschedule_plan = array_replace(
                $reschedule_plan,
                self::computeRescheduledFiscalYears(
                    $id,
                    $fiscalYear['condo_id'],
                    $fiscalYear['date_from'],
                    $fiscalYear['date_to'],
                    $date_from,
                    $date_to
                )
            );
        }

        if(!count($reschedule_plan)) {
            return;
        }

        // 2. Capture previous fiscal year codes.
        $affected_fiscal_years_ids = array_keys($reschedule_plan);
        $affectedFiscalYears = self::ids($affected_fiscal_years_ids)
            ->read(['status', 'code']);

        $previous_fiscal_year_codes = [];
        foreach($affectedFiscalYears as $id => $fiscalYear) {
            $previous_fiscal_year_codes[$id] = $fiscalYear['code'];
        }

        // 3. Remove provisional expense statements before periods are updated.
        ExpenseStatement::search([
                ['fiscal_year_id', 'in', $affected_fiscal_years_ids],
                ['status', '=', 'proforma']
            ])
            ->delete(true);

        // 4. Apply the new dates to every fiscal year in the propagation plan.
        foreach($reschedule_plan as $id => $dates) {
            $updated_values = [
                'date_from' => $dates['date_from'],
                'date_to'   => $dates['date_to']
            ];

            if(isset($frequency_updates[$id])) {
                $updated_values['fiscal_period_frequency'] = $frequency_updates[$id];
            }

            self::id($id)->update($updated_values);
        }

        // 5. Regenerate periods.
        self::ids($affected_fiscal_years_ids)->do('generate_periods', [
            'force_single_period_ids' => $force_single_period ? $self->ids() : []
        ]);

        $affectedFiscalYears = self::ids($affected_fiscal_years_ids);

        // 6. Reassign every related object from its own accounting date.
        $affectedFiscalYears->do('refresh_fiscal_assignments');

        // 7. Reset counters for previous codes and create counters for current codes.
        $affectedFiscalYears->do('reschedule_sequences', [
            'previous_fiscal_year_codes' => $previous_fiscal_year_codes
        ]);

        $affectedFiscalYears->read(['code', 'name', 'fiscal_periods_ids']);

        // 8. Renumber affected accounting objects in their new periods.
        foreach($affectedFiscalYears as $affectedFiscalYear) {
            foreach($affectedFiscalYear['fiscal_periods_ids'] as $fiscal_period_id) {
                FiscalPeriod::id($fiscal_period_id)
                    ->do('renumber_purchase_invoices')
                    ->do('renumber_fund_request_executions')
                    ->do('renumber_misc_operations')
                    ->do('renumber_bank_statement_lines')
                    ->do('renumber_accounting_entries');
            }
        }

        $affectedFiscalYears = self::ids($affected_fiscal_years_ids)
            ->read(['condo_id', 'date_from', 'date_to', 'fiscal_period_frequency']);

        foreach($affectedFiscalYears as $id => $affectedFiscalYear) {
            if(!$affectedFiscalYear['condo_id']) {
                continue;
            }

            $condominium = Condominium::id($affectedFiscalYear['condo_id'])
                ->read(['current_fiscal_year_id'])
                ->first();

            if(
                !$condominium
                || $condominium['current_fiscal_year_id'] !== $id
            ) {
                continue;
            }

            Condominium::id($affectedFiscalYear['condo_id'])->update([
                'fiscal_year_start'       => $affectedFiscalYear['date_from'],
                'fiscal_year_end'         => $affectedFiscalYear['date_to'],
                'fiscal_period_frequency' => $affectedFiscalYear['fiscal_period_frequency']
            ]);
        }

    }

    protected static function doRefreshFiscalAssignments($self) {
        $self->read(['condo_id']);
        $fiscal_years_ids = $self->ids();
        $condos_ids = [];

        foreach($self as $fiscalYear) {
            if($fiscalYear['condo_id']) {
                $condos_ids[$fiscalYear['condo_id']] = true;
            }
        }

        AccountingEntry::search(['fiscal_year_id', 'in', $fiscal_years_ids])
            ->do('refresh_fiscal_assignment');

        MiscOperation::search(['fiscal_year_id', 'in', $fiscal_years_ids])
            ->do('refresh_fiscal_assignment');

        PurchaseInvoice::search(['fiscal_year_id', 'in', $fiscal_years_ids])
            ->do('refresh_fiscal_assignment');

        FundRequestExecution::search(['fiscal_year_id', 'in', $fiscal_years_ids])
            ->do('refresh_fiscal_assignment');

        if(count($condos_ids)) {
            BankStatementLine::search(['condo_id', 'in', array_keys($condos_ids)])
                ->do('refresh_fiscal_assignment');
        }
    }

    /**
    * Attempts to perform a transition to the specified state ($values['status']).
    * Does nothing if the fiscal year is already in the target state.
     */
    protected static function doAttemptTransition($self, $values) {
        $self->read(['condo_id', 'status']);
        $map_status_transition = [
                'open'          => 'open',
                'preopen'       => 'preopen',
                'preclosed'     => 'preclose',
                'closed'        => 'close',
            ];
        foreach($self as $id => $fiscalYear) {
            if(!isset($values['status'])) {
                continue;
            }
            // #memo - $values['status'] is the target status
            if($values['status'] === $fiscalYear['status']) {
                continue;
            }
            if(!isset($map_status_transition[$values['status']])) {
                continue;
            }
            self::id($id)->transition($map_status_transition[$values['status']]);
        }
    }

    protected static function doExportDocuments($self, $dispatch) {
        $self->read(['name', 'condo_id']);
        foreach($self as $id => $fiscalYear) {
            $exportingTask = ExportingTask::create([
                    'name'          => "{$fiscalYear['name']} - Export des documents comptable",
                    'condo_id'      => $fiscalYear['condo_id'],
                    'object_class'  => static::class,
                    'object_id'     => $id
                ])
                ->first();

            ExportingTaskLine::create([
                'exporting_task_id' => $exportingTask['id'],
                'name'              => "{$fiscalYear['name']} - Export des documents comptable - Tous",
                'controller'        => 'finance_accounting_FiscalYear_export',
                'params'            => json_encode(['id' => $id])
            ]);

            $dispatch->dispatch(
                'finance.accounting.fiscal_year.export_task_created',
                static::class,
                $id,
                'notice'
            );
        }
    }

    protected static function doExportDocumentsAsConsolidatedPdf($self) {
        $self->read(['name', 'condo_id']);
        foreach($self as $id => $fiscalYear) {
            $exportingTask = ExportingTask::create([
                    'name'          => "{$fiscalYear['name']} - Export des documents comptable",
                    'condo_id'      => $fiscalYear['condo_id'],
                    'object_class'  => static::class,
                    'object_id'     => $id
                ])
                ->first();

            ExportingTaskLine::create([
                'exporting_task_id' => $exportingTask['id'],
                'name'              => "{$fiscalYear['name']} - Export des documents comptable - PDF consolidé",
                'controller'        => 'finance_accounting_FiscalYear_export',
                'params'            => json_encode(['id' => $id, 'export_type' => 'consolidated_pdf'])
            ]);
        }
    }

    protected static function doGenerateClosingDocuments($self, $cron) {
        foreach($self->ids() as $id) {
            $cron->schedule(
                "finance.accounting.fiscal-year.generate-closing-documents.{$id}",
                time(),
                'finance_accounting_FiscalYear_generate-closing-documents',
                ['id' => $id]
            );
        }
    }

    protected static function onbeforePreopen($self) {
        $self->do('generate_periods');
    }

    /**
     * Perform tasks related to fiscal year pre-opening.
     * This method assigns a current balance to it (which will not change, whatever the final duration of the fiscal year).
     * A preopened fiscal year cannot be removed anymore.
     *
     */
    protected static function onafterPreopen($self) {
        $self->read(['condo_id', 'date_to', 'fiscal_period_frequency', 'fiscal_periods_ids' => ['date_from']]);
        foreach($self as $id => $fiscalYear) {

            // #todo - use Condo::do('create_draft_fiscal_year')

            // retrieve next fiscal year (take the year that immediately succeeds the current one, whatever its status)
            $nextFiscalYear = self::search([
                    ['condo_id', '=', $fiscalYear['condo_id']],
                    ['date_from', '>', $fiscalYear['date_to']]
                ],
                ['sort' => ['date_from' => 'asc']])
                ->first();

            if(!$nextFiscalYear) {
                $date_from = strtotime(date('Y-m-d 00:00:00', $fiscalYear['date_to']) . ' +1 day');
                FiscalYear::create([
                        'date_from'                 => $date_from,
                        'date_to'                   => strtotime('-1 day', strtotime(date('Y-m-d 00:00:00', $date_from) . ' +1 year')),
                        'condo_id'                  => $fiscalYear['condo_id'],
                        'fiscal_period_frequency'   => $fiscalYear['fiscal_period_frequency'],
                        'status'                    => 'draft',
                    ]);
            }

            // finalize periods order
            FiscalPeriod::ids($fiscalYear['fiscal_periods_ids'])
                ->update(['code' => null, 'name' => null])
                ->read(['code']);

            self::id($id)->update(['name' => null]);
        }

        // generate sequences for the fiscal year
        $self->do('generate_sequences');
    }

    protected static function onafterRePreclose($self) {
        $self->read(['condo_id', 'date_to', 'fiscal_periods_ids' => ['id', 'name', '@sort' => ['date_to' => 'desc'], '@limit' => 1]]);
        foreach($self as $id => $fiscalYear) {
            // set back last period to preclosed status : will unlock related ExpenseStatement
            $fiscalYear['fiscal_periods_ids']->transition('repreclose');
            // take the year that immediately succeeds the current one, whatever its status
            $nextFiscalYear = self::search([
                        ['condo_id', '=', $fiscalYear['condo_id']],
                        ['date_from', '>', $fiscalYear['date_to']]
                    ],
                    ['sort' => ['date_from' => 'asc']]
                )
                ->read(['status'])
                ->first();

            // remove OpeningBalance of Year+1
            OpeningBalance::search(['fiscal_year_id', '=', $nextFiscalYear['id']])->delete(true);
            // remove ClosingBalance
            ClosingBalance::search(['fiscal_year_id', '=', $id])->delete(true);
            // remove closing documents
            Document::search([
                    ['fiscal_year_id', '=', $id],
                    ['document_type_code', 'in', ['general_ledger', 'general_balance']]
                ])
                ->delete(true);

            self::id($id)->update(['name' => null]);
        }
    }

    /*
    public static function onbeforeOpen($self) {
        $self->read(['status', 'condo_id']);

        foreach($self as $id => $fiscalYear) {
            // if there is no draft for next fiscal year, create one
            $nextFiscalYear = self::search([['status', '=', 'draft'], ['condo_id', '=', $fiscalYear['condo_id']]]);
            if(count($nextFiscalYear) <= 0) {
                Condominium::id($fiscalYear['condo_id'])->do('create_draft_fiscal_year');
                $nextFiscalYear = self::search([['status', '=', 'draft'], ['condo_id', '=', $fiscalYear['condo_id']]])->do('generate_periods');
            }
        }

    }
    */

    /**
     * Perform tasks related to fiscal year opening.
     * This callback is called when Fiscal year status just switched to 'open'.
     * All tasks relating to fiscal year opening are performed here.
     *
     */
    public static function onafterOpen($self) {
        $self->read(['condo_id', 'date_from', 'date_to', 'previous_fiscal_year_id' => ['status'], 'fiscal_periods_ids' => ['id', 'date_from', 'date_to']]);

        foreach($self as $id => $fiscalYear) {

            // 1 - transition previous fiscal year to 'preclosed' (transition has been checked in `policyCanOpen()`)
            /*
            NO
            if($fiscalYear['previous_fiscal_year_id'] && $fiscalYear['previous_fiscal_year_id']['status'] === 'open') {
                self::id($fiscalYear['previous_fiscal_year_id'])->transition('preclose');
            }
            */

            // 2 - transition next fiscal year to 'preopen' (existence and transition have been checked in `policyCanOpen()`)

            // retrieve next fiscal year (take the year that immediately succeeds the current one, whatever its status)
            $nextFiscalYear = self::search([
                        ['condo_id', '=', $fiscalYear['condo_id']],
                        ['date_from', '>', $fiscalYear['date_to']]
                    ],
                    ['sort' => ['date_from' => 'asc']]
                )
                ->read(['status'])
                ->first();

            if(!$nextFiscalYear) {
                throw new \Exception('missing_mandatory_next_fiscal_year', EQ_ERROR_UNKNOWN);
            }

            if($nextFiscalYear['status'] !== 'preopen') {
                self::id($nextFiscalYear['id'])->transition('preopen');
            }


            // 3 - finalize periods order
            // #memo - moved to preopen

            // 4 - create temporary carry-forward / opening-balance accounting entries in next fiscal year OPB journal
            // #memo - this is done exclusively in FiscalYear (pre)closing

            /*
            $carryForwardJournal = Journal::search([['condo_id', '=', $fiscalYear['condo_id']], ['journal_type', '=', 'OPEN']])->first();
            if(!$carryForwardJournal) {
                throw new \Exception('missing_opb_journal', EQ_ERROR_INVALID_CONFIG);
            }

            $entry_lines = self::computeCarryForwardEntryLines($id);

            if(count($entry_lines)) {

                $accountingEntry = AccountingEntry::create([
                        'condo_id'          => $fiscalYear['condo_id'],
                        'journal_id'        => $carryForwardJournal['id'],
                        'is_temp'           => true,
                        'fiscal_year_id'    => $nextFiscalYear['id'],
                        'entry_date'        => time()
                    ])
                    ->first();

                foreach($entry_lines as $line) {

                    $newLine = AccountingEntryLine::create([
                            'condo_id'              => $fiscalYear['condo_id'],
                            'accounting_entry_id'   => $accountingEntry['id'],
                            'account_id'            => $line['account_id'],
                            'debit'                 => $line['debit'],
                            'credit'                => $line['credit']
                        ])
                        ->first();

                    Matching::create([
                            'condo_id'              => $fiscalYear['condo_id'],
                            'accounting_account_id' => $line['account_id']
                        ])
                        ->update(['accounting_entry_lines_ids' => [$line['id'], $newLine['id']]]);

                }

                AccountingEntry::id($accountingEntry['id'])->transition('validate');

            }
            */

            // 5 - update current fiscal year for targeted Condominium
            Condominium::id($fiscalYear['condo_id'])
                ->update([
                    'current_fiscal_year_id' => $id
                ]);

            self::id($id)->update(['name' => null]);
        }

    }

    /**
     * Generate the mandatory sequences for a fiscal year:
     * - sale operations:      finance.accounting.operation.sequence.{fiscal_year_code}.{fiscal_period_code}.SAL                    [condo_id]
     * - purchase operations:  finance.accounting.operation.sequence.{fiscal_year_code}.{fiscal_period_code}.PUR                    [condo_id]
     * - misc/opening operations: finance.accounting.operation.sequence.{fiscal_year_code}.{fiscal_period_code}.{journal_code}      [condo_id]
     * - accounting entries:   finance.accounting.accounting_entry.sequence.{fiscal_year_code}.{fiscal_period_code}.{journal_code}  [condo_id]
     */
    protected static function doGenerateSequences($self) {
        $self->read(['condo_id', 'code', 'fiscal_periods_ids' => ['code']]);
        foreach($self as $fiscalYear) {
            $fiscal_year_code = $fiscalYear['code'];

            $journals = Journal::search([['journal_type', '<>', 'LEDG'], ['condo_id', '=', $fiscalYear['condo_id']]])
                ->read(['code', 'journal_type', 'sub_journals_ids' => ['code'] ]);

            // init mandatory sequences
            foreach($fiscalYear['fiscal_periods_ids'] as $period_id => $fiscalPeriod) {
                $fiscal_period_code = $fiscalPeriod['code'] ?? '1';

                // sale operations
                Setting::assert_sequence('finance', 'accounting', "operation.sequence.{$fiscal_year_code}.{$fiscal_period_code}.SAL", 1, ['condo_id' => $fiscalYear['condo_id']]);

                // purchase operations
                Setting::assert_sequence('finance', 'accounting', "operation.sequence.{$fiscal_year_code}.{$fiscal_period_code}.PUR", 1, ['condo_id' => $fiscalYear['condo_id']]);

                // create sequences depending on journals
                foreach($journals as $journal) {
                    $journal_code = $journal['code'];

                    // misc and opening operations
                    if(in_array($journal['journal_type'], ['MISC', 'OPEN'], true)) {
                        Setting::assert_sequence('finance', 'accounting', "operation.sequence.{$fiscal_year_code}.{$fiscal_period_code}.{$journal_code}", 1, ['condo_id' => $fiscalYear['condo_id']]);
                    }

                    // accounting entries
                    Setting::assert_sequence('finance', 'accounting', "accounting_entry.sequence.{$fiscal_year_code}.{$fiscal_period_code}.{$journal_code}", 1, ['condo_id' => $fiscalYear['condo_id']]);

                    // create sequences for sub-journals, if any
                    if($journal['sub_journals_ids'] && count($journal['sub_journals_ids'])) {
                        foreach($journal['sub_journals_ids'] as $sub_journal) {
                            $sub_journal_code = $sub_journal['code'];
                            Setting::assert_sequence('finance', 'accounting', "accounting_entry.sequence.{$fiscal_year_code}.{$fiscal_period_code}.{$sub_journal_code}", 1, ['condo_id' => $fiscalYear['condo_id']]);
                        }
                    }
                }

            }

        }
    }

    /**
     * Reset sequence counters that use previous fiscal year codes and assert the sequences for current codes.
     * Related accounting documents must be renumbered after invoking this action.
     */
    protected static function doRescheduleSequences($self, $values, $orm) {
        $previous_fiscal_year_codes = $values['previous_fiscal_year_codes'];

        $self->read(['condo_id']);
        foreach($self as $id => $fiscalYear) {
            $previous_fiscal_year_code = $previous_fiscal_year_codes[$id];
            $settings_ids = [];

            foreach(['operation.sequence', 'accounting_entry.sequence'] as $sequence_prefix) {
                $settings_ids = array_merge(
                    $settings_ids,
                    $orm->search(Setting::getType(), [
                        ['package', '=', 'finance'],
                        ['section', '=', 'accounting'],
                        ['code', 'like', "{$sequence_prefix}.{$previous_fiscal_year_code}.%"]
                    ])
                );
            }

            $settings_ids = array_values(array_unique($settings_ids));
            if(!count($settings_ids)) {
                continue;
            }

            $setting_sequences_ids = $orm->search(SettingSequence::getType(), [
                ['setting_id', 'in', $settings_ids],
                ['user_id', 'is', null],
                ['organisation_id', 'is', null],
                ['condo_id', '=', $fiscalYear['condo_id']],
                ['ownership_id', 'is', null]
            ]);

            if(count($setting_sequences_ids)) {
                $orm->delete(SettingSequence::getType(), $setting_sequences_ids, true);
            }
        }

        $self->do('generate_sequences');
    }

    protected static function onbeforeClose($self) {

        $self->read(['condo_id', 'closing_balance_id', 'date_from', 'date_to']);

        foreach($self as $id => $fiscalYear) {

            // generate closing balance for the fiscal year

            // remove any previously created closing balance
            if($fiscalYear['closing_balance_id']) {
                ClosingBalance::id($fiscalYear['closing_balance_id'])->delete(true);
            }

            // generate a closing balance
            $closingBalance = ClosingBalance::create([
                    'condo_id'       => $fiscalYear['condo_id'],
                    'fiscal_year_id' => $id
                ])
                ->transition('validate')
                ->first();

            self::id($id)->update(['closing_balance_id' => $closingBalance['id']]);

            // #memo - OpeningBalance for next fiscal year is created in `onafterClose`
        }
    }

    /**
     * #memo - closing balance accounting entries are generated in onbeforeClose
     */
    protected static function onafterClose($self) {
        $self->read(['condo_id', 'date_from', 'date_to']);

        foreach($self as $id => $fiscalYear) {

            // retrieve next fiscal year and attempt to open it
            try {
                // take the year that immediately succeeds the current one, whatever its status
                $nextFiscalYear = self::search([
                            ['condo_id', '=', $fiscalYear['condo_id']],
                            ['date_from', '>', $fiscalYear['date_to']]
                        ],
                        ['sort' => ['date_from' => 'asc']]
                    )
                    ->read(['status'])
                    ->first();

                if(!$nextFiscalYear) {
                    throw new \Exception('missing_mandatory_next_fiscal_year', EQ_ERROR_UNKNOWN);
                }

                if(!in_array($nextFiscalYear['status'], ['open', 'preopen'], true)) {
                    throw new \Exception('invalid_status_for_next_fiscal_year', EQ_ERROR_UNKNOWN);
                }

                // remove any previously created opening balance
                OpeningBalance::search([
                        ['condo_id', '=', $fiscalYear['condo_id']],
                        ['fiscal_year_id', '=', $nextFiscalYear['id']]
                    ])
                    ->delete(true);

                $openingBalance = OpeningBalance::create([
                        'condo_id'       => $fiscalYear['condo_id'],
                        'fiscal_year_id' => $nextFiscalYear['id']
                    ])
                    ->transition('validate')
                    ->first();

                self::id($nextFiscalYear['id'])->update(['opening_balance_id' => $openingBalance['id']]);

                // transition following year according to logic
                // this will cascade on all future fiscal years (next to 'open' and post next to 'preopen')
                if($nextFiscalYear['status'] === 'preopen') {
                    self::id($nextFiscalYear['id'])->transition('open');
                }

            }
            catch(\Exception $e) {
                trigger_error("APP::unexpected inconsistency with next fiscal years" . $e->getMessage(), EQ_REPORT_ERROR);
            }

            // generate immutable annual documents
            self::id($id)
                ->do('generate_closing_documents')
                ->update(['name' => null]);
        }
    }

    /**
     * Generate a temporary Closing Balance.
     *
     */
    protected static function onafterPreclose($self) {
        $self->read(['condo_id', 'closing_balance_id', 'date_from', 'date_to']);

        foreach($self as $id => $fiscalYear) {

            // remove any previously created closing balance
            if($fiscalYear['closing_balance_id']) {
                ClosingBalance::id($fiscalYear['closing_balance_id'])->delete(true);
            }

            // generate a draft/preview (pending) closing balance
            $closingBalance = ClosingBalance::create([
                    'condo_id'       => $fiscalYear['condo_id'],
                    'fiscal_year_id' => $id
                ])
                ->do('generate_balance_lines')
                ->first();

            self::id($id)->update([
                    'name' => null,
                    'closing_balance_id' => $closingBalance['id']
                ]);
        }
    }

    protected static function doGeneratePeriods($self, $values = []) {
        $force_single_period_ids = array_flip($values['force_single_period_ids'] ?? []);

        $self->read(['date_from', 'date_to', 'fiscal_period_frequency', 'condo_id' => ['id']]);
        foreach($self as $id => $fiscalYear) {
            if(!$fiscalYear['date_from']) {
                throw new \Exception('missing_date_from', EQ_ERROR_INVALID_PARAM);
            }
            if(!$fiscalYear['date_to']) {
                throw new \Exception('missing_date_to', EQ_ERROR_INVALID_PARAM);
            }
            FiscalPeriod::search(['fiscal_year_id', '=', $id])->delete(true);
            $periods = self::computeFiscalPeriodRanges($fiscalYear);

            if(
                isset($force_single_period_ids[$id])
                && $fiscalYear['fiscal_period_frequency'] === 'A'
                && count($periods) > 1
            ) {
                $periods = [$periods[0]];
                $periods[0]['date_to'] = $fiscalYear['date_to'];
            }

            $i = 0;

            foreach($periods as $period) {
                FiscalPeriod::create([
                        'condo_id'          => $fiscalYear['condo_id']['id'],
                        'fiscal_year_id'    => $id,
                        'date_from'         => $period['date_from'],
                        'date_to'           => $period['date_to']
                    ]);
                ++$i;
            }
            if(!$i) {
                trigger_error("APP::Failed creating periods from {$fiscalYear['date_from']} to {$fiscalYear['date_to']} for condo {$fiscalYear['condo_id']['id']}", EQ_REPORT_ERROR);
                throw new \Exception('failed_creating_fiscal_periods', EQ_ERROR_UNKNOWN);
            }
        }
    }

    private static function computeFiscalPeriodRanges($fiscalYear): array {
        return self::computeFiscalPeriods(
            $fiscalYear['date_from'],
            $fiscalYear['date_to'],
            $fiscalYear['fiscal_period_frequency']
        );
    }

    private static function computeFiscalPeriods($fiscal_year_start, $fiscal_year_end, $fiscal_period_frequency) {
        $periods = [];

        $frequencies = [
            'Q' => 3,  // Quarterly
            'T' => 4,  // Tertially
            'S' => 6,  // Semi-Annually
            'A' => 12  // Annually
        ];

        if (!isset($frequencies[$fiscal_period_frequency])) {
            trigger_error("APP::invalid frequency: ".$fiscal_period_frequency, EQ_REPORT_ERROR);
            return $periods;
        }

        $months_per_period = $frequencies[$fiscal_period_frequency];

        $start_date = $fiscal_year_start;

        while($start_date < $fiscal_year_end) {
            $end_date = strtotime("+$months_per_period months", $start_date);
            $end_date = strtotime("-1 day", $end_date);

            if($end_date > $fiscal_year_end) {
                $end_date = $fiscal_year_end;
            }

            $periods[] = [
                'date_from' => $start_date,
                'date_to'   => $end_date
            ];

            $start_date = strtotime("+1 day", $end_date);
        }

        return $periods;
    }

    /**
     * Build an array with carry forward entries.
     *
     */
    /*
    private static function computeCarryForwardEntryLines($id): array {
        $result = [];

        $closingBalance = ClosingBalance::search([
                ['fiscal_year_id', '=', $id]
            ])
            ->read([
                'balance_lines_ids' => [
                    'account_id',
                    'debit_balance',
                    'credit_balance'
                ]
            ])
            ->first();

        if(!$closingBalance) {
            return [];
        }

        $map_accounts_ids = [];

        foreach($closingBalance['balance_lines_ids'] as $line) {
            $map_accounts_ids[$line['account_id']] = true;
        }

        $accounts = Account::ids(array_keys($map_accounts_ids))->read(['account_type']);

        $map_account_types = [];
        foreach($accounts as $id => $account) {
            $map_account_types[$id] = $account['account_type'];
        }

        foreach($closingBalance['balance_lines_ids'] as $line) {

            if($map_account_types[$line['account_id']] !== 'B') {
                continue;
            }

            $result[] = [
                'account_id' => $line['account_id'],
                'debit'      => $line['credit_balance'],
                'credit'     => $line['debit_balance']
            ];
        }

        return $result;
    }
    */

    /**
     * Check fiscal year and periods dates consistency.
     *
     */
    private static function computeIsValid($id, $check_fiscal_periods = true): array {
        $fiscalYear = self::id($id)->read(['condo_id', 'date_from', 'date_to', 'previous_fiscal_year_id' => ['date_to'], 'fiscal_periods_ids' => ['date_from', 'date_to']])->first();


        if(!$fiscalYear['date_from'] || !$fiscalYear['date_to']) {
            return [
                'missing_date' => 'Invalid or missing date_from or date_to.'
            ];
        }

        if($fiscalYear['date_from'] >= $fiscalYear['date_to']) {
            return [
                'invalid_date' => 'Reverse order for date_from and date_to.'
            ];
        }

        if($fiscalYear['previous_fiscal_year_id'] && strtotime('-1 day', $fiscalYear['date_from']) != $fiscalYear['previous_fiscal_year_id']['date_to']) {
            return [
                'non_contiguous_years' => 'Fiscal year does not immediately follow the previous one.'
            ];
        }

        $condoFiscalYears = FiscalYear::search([['condo_id', '=', $fiscalYear['condo_id']], ['status', '<>', 'draft'], ['id', '<>', $id]])
            ->read(['date_from', 'date_to']);

        foreach($condoFiscalYears as $fiscal_year_id => $condoFiscalYear) {
            $overlap = ($fiscalYear['date_from'] <= $condoFiscalYear['date_to']) && ($fiscalYear['date_to'] >= $condoFiscalYear['date_from']);

            if($overlap) {
                return [
                    'overlapping_years' => 'At least one other fiscal year overlaps with this one.'
                ];
            }
        }


        if($check_fiscal_periods && count($fiscalYear['fiscal_periods_ids']) > 0) {
            // #memo - number of periods is not taken into account here, but dates must be contiguous
            $periods = $fiscalYear['fiscal_periods_ids']->get(true);
            // #memo - at this stage 'code' might not have been set
            usort($periods, fn($a, $b) => $a['date_from'] <=> $b['date_from']);
            $n = count($periods);

            if($periods[$n-1]['date_to'] != $fiscalYear['date_to']) {
                return [
                    'out_of_range_date_to' => 'Last fiscal period is outside the fiscal year.'
                ];
            }

            for($i = 0; $i <  $n - 1; $i++) {
                if($periods[$i]['date_from'] < $fiscalYear['date_from']) {
                    return [
                        'out_of_range_date_from' => 'A fiscal period is outside the fiscal year.'
                    ];
                }
                if($periods[$i]['date_to'] > $fiscalYear['date_to']) {
                    return [
                        'out_of_range_date_to' => 'A fiscal period is outside the fiscal year.'
                    ];
                }
                if(strtotime('+1 day', $periods[$i]['date_to']) !== $periods[$i + 1]['date_from']) {
                    return [
                        'non_contiguous_periods' => 'A fiscal period year does not immediately follow the previous one.'
                    ];
                }
            }
        }

        return [];
    }

    public static function candelete($self) {
        $self->read(['status']);
        foreach($self as $fiscalYear) {
            if($fiscalYear['status'] != 'draft') {
                return ['status' => ['non_removable' => 'Non-draft fiscal years cannot be deleted.']];
            }
        }
        return parent::candelete($self);
    }

    /*
    public static function canupdate($self, $values) {
        $self->read(['status']);
        foreach($self as $id => $fiscalYear) {
            $allowed_fields = ['name'];
            $updated_fields = array_diff(array_keys($values), $allowed_fields);
            if(count($updated_fields) > 0) {
                $date_fields = array_intersect($updated_fields, ['date_from', 'date_to']);
                $other_fields = array_diff($updated_fields, ['date_from', 'date_to']);

                if(count($other_fields) && in_array($fiscalYear['status'], ['closed', 'archived'])) {
                    return ['status' => ['not_allowed_closed' => 'Closed fiscal year cannot be modified.']];
                }
                if($fiscalYear['status'] <> 'draft') {
                    if(count($date_fields)) {
                        $accounting_entries_ids = AccountingEntry::search([
                                ['fiscal_year_id', '=', $id]
                            ])
                            ->ids();
                        if(count($accounting_entries_ids) > 0) {
                            return ['status' => ['not_allowed_entries' => 'Fiscal year dates cannot be modified when accounting entries exist.']];
                        }
                    }

                    if(count(array_intersect($other_fields, ['fiscal_periods_ids', 'condo_id', 'organisation_id']))) {
                        return ['status' => ['not_allowed' => 'Fiscal year configuration cannot be modified once published.']];
                    }
                }
            }
        }
        return parent::canupdate($self);
    }
    */

}
