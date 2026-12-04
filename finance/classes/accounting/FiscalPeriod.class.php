<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace finance\accounting;
use equal\orm\Model;
use finance\bank\BankStatementLine;
use fmt\setting\Setting;
use realestate\funding\ExpenseStatement;
use realestate\funding\FundRequestExecution;
use realestate\purchase\accounting\invoice\PurchaseInvoice;

class FiscalPeriod extends Model {

    public static function getName() {
        return "Fiscal Period";
    }

    public static function getColumns() {
        return [

            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the fiscal period refers to.",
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

            'fiscal_year_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'finance\accounting\FiscalYear',
                'description'       => "The organisation the chart belongs to.",
                'required'          => true,
                'ondelete'          => 'cascade'
            ],

            'expense_statements_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\funding\ExpenseStatement',
                'foreign_field'     => 'fiscal_period_id',
                'domain'            => [
                    ['condo_id', '=', 'object.condo_id'],
                    ['fiscal_year_id', '=', 'object.fiscal_year_id'],
                    ['invoice_type', '=', 'expense_statement']
                ],
                'description'       => 'The expense statements relating to the fiscal period.',
                'help'              => "Normally there is only one expense statement, except when cancellations (rollbacks) have occurred."
            ],

            'name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'function'          => 'calcName',
                'store'             => true,
                'description'       => 'Label for identifying the fiscal year.',
            ],

            'date_from' => [
                'type'              => 'date',
                'description'       => 'First day (included) of the fiscal year.',
                'required'          => true,
                'dependents'        => ['name', 'code']
            ],

            'date_to' => [
                'type'              => 'date',
                'description'       => 'Last day (included) of the period.',
                'required'          => true,
                'dependents'        => ['name', 'code']
            ],

            'code' => [
                'type'              => 'computed',
                'result_type'       => 'integer',
                'description'       => 'Order of the period, based on its date within the fiscal year.',
                'help'              => 'This value is assigned by parent Fiscal Year, and is needed for purchase invoice sequence numbering.',
                'store'             => true,
                'function'          => 'calcCode'
            ],

            'fiscal_year_status' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'Order of the period, based on its date within the fiscal year.',
                'help'              => 'This value is assigned by parent Fiscal Year, and is needed for purchase invoice sequence numbering.',
                'store'             => false,
                'relation'          => ['fiscal_year_id' => 'status']
            ],

            'status' => [
                'type'        => 'string',
                'selection'   => [
                    'open',
                    'preclosed',
                    'closed'
                ],
                'default'     => 'open',
                'description' => 'Status of the accounting period.',
                'help'        => 'Status is `closed` once the expense statement has been validated.'
            ]

        ];
    }

    public static function getWorkflow() {
        return [
            'open' => [
                'description' => 'Pending fiscal period, that can be used for recording new accounting entries.',
                'icon' => 'draw',
                'transitions' => [
                    'preclose' => [
                        'description' => 'Mark fiscal period as pre-closed.',
                        'help' => 'This transition creates a related expense statement draft (must still be validated).',
                        'policies' => [
                            'can_preclose'
                        ],
                        'onbefore' => 'onbeforePreclose',
                        'onafter' => 'onafterPreclose',
                        'status' => 'preclosed'
                    ],
                    'close' => [
                        'description' => 'Close the fiscal period.',
                        'help' => 'A fiscal period is meant to be closed the sooner at the day matching date stored in `date_to` field.',
                        'policies' => [
                            'can_close'
                        ],
                        'onbefore' => 'onbeforeClose',
                        'status' => 'closed'
                    ]
                ]
            ],
            'preclosed' => [
                'description' => 'Preclosed fiscal period, having a proforma Expense statement, on which no new accounting entries can be recorded.',
                'icon' => 'draw',
                'transitions' => [
                    'close' => [
                        'description' => 'Close the fiscal period.',
                        'help' => 'A fiscal period is meant to be closed the sooner at the day matching date stored in `date_to` field.',
                        'policies' => [
                            'can_close'
                        ],
                        'onbefore' => 'onbeforeClose',
                        'status' => 'closed'
                    ]
                ]
            ],
            'closed' => [
                'description' => 'Draft fiscal year, still waiting to be completed for validation.',
                'icon' => 'lock',
                'transitions' => [
                    'repreclose' => [
                        'description' => 'Handle actions related to fiscal year closing.',
                        'help' => 'A fiscal year can be opened before the previous one is definitely closed.',
                        'policies' => [
                            'can_repreclose',
                        ],
                        'onafter' => 'onafterRePreclose',
                        'status' => 'preclosed',
                    ],
                ],
            ]
        ];
    }

    public static function getActions() {
        return [
            'renumber_misc_operations' => [
                'description'   => 'Renumber miscellaneous operations sequentially for the fiscal period.',
                'help'          => 'Assigns new operation numbers in posting date order and resets each related journal sequence.',
                'policies'      => ['can_renumber_accounting_objects'],
                'function'      => 'doRenumberMiscOperations'
            ],
            'renumber_purchase_invoices' => [
                'description'   => 'Renumber purchase invoices sequentially for the fiscal period.',
                'help'          => 'Assigns new purchase invoice numbers in emission date order and resets the related sequence to the next available number.',
                'policies'      => ['can_renumber_accounting_objects'],
                'function'      => 'doRenumberPurchaseInvoices'
            ],
            'renumber_fund_request_executions' => [
                'description'   => 'Renumber fund request executions sequentially for the fiscal period.',
                'help'          => 'Assigns new fund request execution numbers in posting date order and resets the related sale sequence.',
                'policies'      => ['can_renumber_accounting_objects'],
                'function'      => 'doRenumberFundRequestExecutions'
            ],
            'renumber_bank_statement_lines' => [
                'description'   => 'Renumber bank statement lines sequentially for the fiscal period.',
                'help'          => 'Assigns line numbers in transaction date order within each bank statement.',
                'policies'      => ['can_renumber_accounting_objects'],
                'function'      => 'doRenumberBankStatementLines'
            ],
            'renumber_accounting_entries' => [
                'description'   => 'Renumber accounting entries sequentially for the fiscal period.',
                'help'          => 'Assigns new entry numbers in entry date order and resets each related journal sequence.',
                'policies'      => ['can_renumber_accounting_objects'],
                'function'      => 'doRenumberAccountingEntries'
            ],
            'generate_accounting_entries' => [
                'description'   => 'Generate the accounting entries for closing the fiscal period.',
                'policies'      => ['is_balanced', 'can_generate_executions'],
                'function'      => 'doGenerateAccountingEntries'
            ]
        ];
    }

    public static function getPolicies(): array {
        return [
            'can_renumber_accounting_objects' => [
                'description' => 'Checks that accounting objects can be renumbered for the fiscal period.',
                'function'    => 'policyCanRenumberAccountingObjects'
            ],
            'can_close' => [
                'description' => 'Verifies that a fiscal period can be closed according its configuration.',
                'function'    => 'policyCanClose'
            ],
            'can_preclose' => [
                'description' => 'Verifies that a fiscal period can be pre-closed according its configuration.',
                'function'    => 'policyCanPreclose'
            ],
            'can_repreclose' => [
                'description' => 'Verifies that a fiscal period can be pre-closed according its configuration.',
                'function'    => 'policyCanRePreclose'
            ]
        ];
    }

    protected static function policyCanRenumberAccountingObjects($self): array {
        $result = [];

        $self->read(['status']);
        foreach($self as $id => $fiscalPeriod) {
            if(!in_array($fiscalPeriod['status'], ['open', 'preclosed'], true)) {
                $result[$id] = [
                    'fiscal_period_not_open' => 'Accounting objects can only be renumbered for an open fiscal period.'
                ];
            }
        }

        return $result;
    }

    protected static function doRenumberMiscOperations($self, $orm) {
        $self->read([
            'condo_id',
            'code',
            'fiscal_year_id' => ['code']
        ]);

        foreach($self as $id => $fiscalPeriod) {
            $miscOperations = MiscOperation::search([
                    ['fiscal_period_id', '=', $id],
                    ['status', 'in', ['posted', 'cancelled']]
                ])
                ->read([
                    'id',
                    'posting_date',
                    'journal_id' => ['code']
                ])
                ->toArray();

            usort($miscOperations, static function($left, $right) {
                $left_date = $left['posting_date'] ?? null;
                $right_date = $right['posting_date'] ?? null;

                if($left_date === $right_date) {
                    return $left['id'] <=> $right['id'];
                }
                if(!$left_date) {
                    return 1;
                }
                if(!$right_date) {
                    return -1;
                }

                return $left_date <=> $right_date;
            });

            $journal_codes = [];
            foreach($miscOperations as $miscOperation) {
                $journal_codes[$miscOperation['journal_id']['code']] = true;
            }

            foreach(array_keys($journal_codes) as $journal_code) {
                $sequence_code = "operation.sequence.{$fiscalPeriod['fiscal_year_id']['code']}.{$fiscalPeriod['code']}.{$journal_code}";
                $sequence_value = Setting::set_sequence(
                    'finance',
                    'accounting',
                    $sequence_code,
                    1,
                    ['condo_id' => $fiscalPeriod['condo_id']]
                );

                if($sequence_value !== 1) {
                    throw new \Exception('misc_operation_sequence_initialization_failed', EQ_ERROR_INVALID_CONFIG);
                }
            }

            foreach($miscOperations as $miscOperation) {
                $orm->write(MiscOperation::getType(), $miscOperation['id'], [
                    'operation_number' => null,
                    'name'             => null
                ]);

                MiscOperation::id($miscOperation['id'])
                    ->do('assign_operation_number');
            }

            if(count($miscOperations) > 0) {
                AccountingEntry::search([
                        ['status', '=', 'validated'],
                        ['misc_operation_id', 'in', array_column($miscOperations, 'id')]
                    ])
                    ->do('refresh_entry_reference');
            }
        }
    }

    protected static function doRenumberPurchaseInvoices($self) {
        $self->read([
            'condo_id',
            'code',
            'fiscal_year_id' => ['code']
        ]);

        foreach($self as $id => $fiscalPeriod) {
            $purchaseInvoices = PurchaseInvoice::search([
                    ['fiscal_period_id', '=', $id],
                    ['status', '<>', 'proforma']
                ])
                ->read(['id', 'emission_date'])
                ->toArray();

            usort($purchaseInvoices, static function($left, $right) {
                $left_date = $left['emission_date'] ?? null;
                $right_date = $right['emission_date'] ?? null;

                if($left_date === $right_date) {
                    return $left['id'] <=> $right['id'];
                }
                if(!$left_date) {
                    return 1;
                }
                if(!$right_date) {
                    return -1;
                }

                return $left_date <=> $right_date;
            });

            $sequence_code = "operation.sequence.{$fiscalPeriod['fiscal_year_id']['code']}.{$fiscalPeriod['code']}.PUR";
            $sequence_value = Setting::set_sequence(
                'finance',
                'accounting',
                $sequence_code,
                1,
                ['condo_id' => $fiscalPeriod['condo_id']]
            );

            if($sequence_value !== 1) {
                throw new \Exception('purchase_invoice_sequence_initialization_failed', EQ_ERROR_INVALID_CONFIG);
            }

            foreach($purchaseInvoices as $purchaseInvoice) {
                PurchaseInvoice::id($purchaseInvoice['id'])->do('assign_invoice_number');
            }

            if(count($purchaseInvoices) > 0) {
                AccountingEntry::search([
                        ['status', '=', 'validated'],
                        ['purchase_invoice_id', 'in', array_column($purchaseInvoices, 'id')]
                    ])
                    ->do('refresh_entry_reference');
            }
        }
    }

    protected static function doRenumberFundRequestExecutions($self) {
        $self->read([
            'condo_id',
            'code',
            'fiscal_year_id' => ['code']
        ]);

        foreach($self as $id => $fiscalPeriod) {
            $requestExecutions = FundRequestExecution::search([
                    ['fiscal_period_id', '=', $id],
                    ['status', '<>', 'proforma']
                ])
                ->read(['id', 'posting_date'])
                ->toArray();

            usort($requestExecutions, static function($left, $right) {
                $left_date = $left['posting_date'] ?? null;
                $right_date = $right['posting_date'] ?? null;

                if($left_date === $right_date) {
                    return $left['id'] <=> $right['id'];
                }
                if(!$left_date) {
                    return 1;
                }
                if(!$right_date) {
                    return -1;
                }

                return $left_date <=> $right_date;
            });

            $sequence_code = "operation.sequence.{$fiscalPeriod['fiscal_year_id']['code']}.{$fiscalPeriod['code']}.SAL";
            $sequence_value = Setting::set_sequence(
                'finance',
                'accounting',
                $sequence_code,
                1,
                ['condo_id' => $fiscalPeriod['condo_id']]
            );

            if($sequence_value !== 1) {
                throw new \Exception('fund_request_execution_sequence_initialization_failed', EQ_ERROR_INVALID_CONFIG);
            }

            foreach($requestExecutions as $requestExecution) {
                FundRequestExecution::id($requestExecution['id'])->do('reassign_invoice_number');
            }

            if(count($requestExecutions) > 0) {
                AccountingEntry::search([
                        ['status', '=', 'validated'],
                        ['sale_invoice_id', 'in', array_column($requestExecutions, 'id')]
                    ])
                    ->do('refresh_entry_reference');
            }
        }
    }

    protected static function doRenumberBankStatementLines($self, $orm) {
        foreach($self as $id => $fiscalPeriod) {
            $bankStatementLines = BankStatementLine::search([
                    ['fiscal_period_id', '=', $id]
                ])
                ->read(['bank_statement_id'])
                ->toArray();

            $bank_statement_ids = array_unique(array_column(
                $bankStatementLines, 'bank_statement_id'
            ));

            if(!count($bank_statement_ids)) {
                continue;
            }

            $bankStatementLines = BankStatementLine::search([
                    ['bank_statement_id', 'in', $bank_statement_ids]
                ])
                ->read(['id', 'date', 'bank_statement_id'])
                ->toArray();

            usort($bankStatementLines, static function($left, $right) {
                if($left['bank_statement_id'] !== $right['bank_statement_id']) {
                    return $left['bank_statement_id'] <=> $right['bank_statement_id'];
                }

                $left_date = $left['date'] ?? null;
                $right_date = $right['date'] ?? null;

                if($left_date === $right_date) {
                    return $left['id'] <=> $right['id'];
                }
                if(!$left_date) {
                    return 1;
                }
                if(!$right_date) {
                    return -1;
                }

                return $left_date <=> $right_date;
            });

            $current_bank_statement_id = null;
            $sequence_number = 0;

            foreach($bankStatementLines as $bankStatementLine) {
                if($bankStatementLine['bank_statement_id'] !== $current_bank_statement_id) {
                    $current_bank_statement_id = $bankStatementLine['bank_statement_id'];
                    $sequence_number = 0;
                }

                ++$sequence_number;
                $orm->write(BankStatementLine::getType(), $bankStatementLine['id'], [
                    'sequence_number' => $sequence_number,
                    'name'            => null
                ]);

                BankStatementLine::id($bankStatementLine['id'])
                    ->read(['name']);
            }

            AccountingEntry::search([
                    ['status', '=', 'validated'],
                    ['bank_statement_line_id', 'in', array_column($bankStatementLines, 'id')]
                ])
                ->do('refresh_entry_reference');
        }
    }

    protected static function doRenumberAccountingEntries($self) {
        $self->read([
            'condo_id',
            'code',
            'fiscal_year_id' => ['code']
        ]);

        foreach($self as $id => $fiscalPeriod) {
            $accountingEntries = AccountingEntry::search([
                    ['fiscal_period_id', '=', $id],
                    ['status', 'in', ['validated', 'reversed']],
                    ['is_temp', '=', false]
                ])
                ->read([
                    'id',
                    'entry_date',
                    'journal_id' => ['code'],
                    'sub_journal_id' => ['code']
                ])
                ->toArray();

            usort($accountingEntries, static function($left, $right) {
                $left_date = $left['entry_date'] ?? null;
                $right_date = $right['entry_date'] ?? null;

                if($left_date === $right_date) {
                    return $left['id'] <=> $right['id'];
                }
                if(!$left_date) {
                    return 1;
                }
                if(!$right_date) {
                    return -1;
                }

                return $left_date <=> $right_date;
            });

            $journal_codes = [];
            foreach($accountingEntries as $accountingEntry) {
                $journal_code = $accountingEntry['journal_id']['code'];
                if($accountingEntry['sub_journal_id']) {
                    $journal_code = $accountingEntry['sub_journal_id']['code'];
                }
                $journal_codes[$journal_code] = true;
            }

            foreach(array_keys($journal_codes) as $journal_code) {
                $sequence_code = "accounting_entry.sequence.{$fiscalPeriod['fiscal_year_id']['code']}.{$fiscalPeriod['code']}.{$journal_code}";
                $sequence_value = Setting::set_sequence(
                    'finance',
                    'accounting',
                    $sequence_code,
                    1,
                    ['condo_id' => $fiscalPeriod['condo_id']]
                );

                if($sequence_value !== 1) {
                    throw new \Exception('accounting_entry_sequence_initialization_failed', EQ_ERROR_INVALID_CONFIG);
                }
            }

            foreach($accountingEntries as $accountingEntry) {
                AccountingEntry::id($accountingEntry['id'])
                    ->do('reassign_entry_number');
            }
        }
    }

    /**
     * Check expense statement: if one already exists, leave it (proforma); otherwise create it as a draft.
     */
    protected static function onbeforePreclose($self) {
        $self->read(['condo_id', 'date_from', 'date_to', 'fiscal_year_id']);
        foreach($self as $id => $fiscalPeriod) {
            $existingExpenseStatement = ExpenseStatement::search([
                    ['condo_id', '=', $fiscalPeriod['condo_id']],
                    ['fiscal_year_id', '=', $fiscalPeriod['fiscal_year_id']],
                    ['fiscal_period_id', '=', $id],
                    ['invoice_type', '=', 'expense_statement'],
                    ['status', '=', 'proforma']
                ])
                ->first();

            if($existingExpenseStatement) {
                continue;
            }
            // create a draft expense statement if not exist
            ExpenseStatement::create([
                    'condo_id'          => $fiscalPeriod['condo_id'],
                    'fiscal_period_id'  => $id,
                    'fiscal_year_id'    => $fiscalPeriod['fiscal_year_id'],
                    'posting_date'      => time(),
                    'has_date_range'    => true,
                    'date_from'         => $fiscalPeriod['date_from'],
                    'date_to'           => $fiscalPeriod['date_to'],
                    'invoice_type'      => 'expense_statement'
                ])
                ->do('generate_statement');

        }
    }

    protected static function onafterPreclose($self) {
        $self->read(['date_to', 'fiscal_year_id' => ['date_to']]);
        foreach($self as $id => $fiscalPeriod) {
            // if last period of the fiscal year, transition fiscal year to preclose (must be 'open' as checked in policyCanPreclose)
            if($fiscalPeriod['date_to'] === $fiscalPeriod['fiscal_year_id']['date_to']) {
                FiscalYear::id($fiscalPeriod['fiscal_year_id']['id'])->transition('preclose');
            }
        }
    }

    protected static function onafterRePreclose($self) {
        $self->read(['condo_id', 'fiscal_year_id']);
        foreach($self as $id => $fiscalPeriod) {
            // Unlock ExpenseStatement:
            // - void accounting entry relating to the ExpenseStatement
            // - set back to proforma
            ExpenseStatement::search([
                    ['condo_id', '=', $fiscalPeriod['condo_id']],
                    ['fiscal_year_id', '=', $fiscalPeriod['fiscal_year_id']],
                    ['fiscal_period_id', '=', $id],
                    ['invoice_type', '=', 'expense_statement'],
                    ['status', '=', 'posted']
                ])
                ->do('unlock');
        }
    }

    /**
     * A period can be set back to preclosed if:
     * - it is currently closed
     * - its fiscal year is currently preclosed
     * - all following periods of the same fiscal year are open
     *
     */
    protected static function policyCanRePreclose($self) {
        $self->read(['status', 'date_to', 'fiscal_year_id' => ['status']]);
        foreach($self as $id => $fiscalPeriod) {
            if($fiscalPeriod['status'] !== 'closed') {
                $result[$id] = [
                    'invalid_status' => 'Period must be closed to be set back to preclosed.'
                ];
                continue;
            }
            if($fiscalPeriod['fiscal_year_id']['status'] !== 'preclosed') {
                $result[$id] = [
                    'invalid_fiscal_year_status' => 'Fiscal Year must be preclosed to set back a period to preclosed.'
                ];
                continue;
            }

            $nextFiscalPeriod = self::search([
                    ['fiscal_year_id', '=', $fiscalPeriod['fiscal_year_id']['id']],
                    ['date_to', '>', $fiscalPeriod['date_to']],
                    ['status', '<>', 'open']
                ])
                ->first();

            if($nextFiscalPeriod) {
                $result[$id] = [
                    'non_open_next_period' => 'All following periods of the fiscal year must be open to set back a period to preclosed.'
                ];
                continue;
            }
        }
    }

    protected static function doGenerateExpenseStatement($self) {
    }

    protected static function calcName($self) {
        $result = [];
        $self->read(['code', 'date_from', 'date_to', 'condo_id' => ['name']]);
        foreach($self as $id => $period) {
            if(!$period['date_from'] || !$period['date_to']) {
                continue;
            }
            $result[$id] = (strlen($period['code']) > 0) ? ($period['code'] . ' - ') : '';
            $result[$id] .= date('Y-m-d', $period['date_from']) . ' - ' . date('Y-m-d', $period['date_to']) . " ({$period['condo_id']['name']})";
        }
        return $result;
    }

    protected static function calcCode($self) {
        $result = [];
        $self->read(['date_to', 'fiscal_year_id' => ['fiscal_periods_ids' => ['date_from']]]);
        foreach($self as $id => $fiscalPeriod) {

            if(!$fiscalPeriod['date_to']) {
                continue;
            }

            if(!$fiscalPeriod['fiscal_year_id']['fiscal_periods_ids'] || !$fiscalPeriod['fiscal_year_id']['fiscal_periods_ids']->count()) {
                $periods = [];
            }
            else {
                $periods = $fiscalPeriod['fiscal_year_id']['fiscal_periods_ids']->get(true);
            }

            $nb_greater = 0;
            foreach($periods as $period) {
                if(!isset($period['date_from'])) {
                    continue;
                }
                if($period['date_from'] > $fiscalPeriod['date_to']) {
                    ++$nb_greater;
                }
            }

            $code = count($periods) - $nb_greater;
            if($code > 0) {
                $result[$id] = $code;
            }
        }
        return $result;
    }

    /**
     * If an ExpenseStatement already exists for the period, it must be in draft (proforma) to allow pre-closing.
     * Parent fiscal Year must be in  ['preopen', 'open'].
     * All previous periods of the same fiscal Year must be closed
     */
    protected static function policyCanPreclose($self) {
        $result = [];
        $self->read(['status', 'condo_id', 'date_from', 'date_to', 'fiscal_year_id' => ['status']]);

        foreach($self as $id => $fiscalPeriod) {

            if(!$fiscalPeriod['condo_id']) {
                $result[$id] = [
                    'missing_condo' => 'Condominium is mandatory.'
                ];
                continue;
            }
            if(!$fiscalPeriod['fiscal_year_id']) {
                $result[$id] = [
                    'missing_fiscal_year' => 'Fiscal Year is mandatory.'
                ];
                continue;
            }

            if(!$fiscalPeriod['date_from']) {
                $result[$id] = [
                    'missing_date_from' => 'Start date is mandatory.'
                ];
                continue;
            }

            if(!$fiscalPeriod['date_to']) {
                $result[$id] = [
                    'missing_date_to' => 'End date is mandatory.'
                ];
                continue;
            }

            if($fiscalPeriod['status'] !== 'open') {
                $result[$id] = [
                    'invalid_status' => 'Period not open.'
                ];
                continue;
            }

            if($fiscalPeriod['fiscal_year_id']['status'] !== 'open') {
                $result[$id] = [
                    'invalid_fiscal_year_status' => 'Fiscal Year must be open for a period to be closed.'
                ];
                continue;
            }

            // check non closed previous periods
            if(self::search([
                    ['fiscal_year_id', '=', $fiscalPeriod['fiscal_year_id']['id']],
                    ['date_to', '<', $fiscalPeriod['date_from']],
                    ['status', '<>', 'closed']
                ])->count() > 0
            ) {
                $result[$id] = [
                    'non_closed_previous_period' => 'All previous periods of the fiscal year must be closed before pre-closing this period.'
                ];
                continue;
            }

            $existingExpenseStatement = ExpenseStatement::search([
                    ['condo_id', '=', $fiscalPeriod['condo_id']],
                    ['fiscal_year_id', '=', $fiscalPeriod['fiscal_year_id']['id']],
                    ['fiscal_period_id', '=', $id],
                    ['invoice_type', '=', 'expense_statement']
                ])
                ->read(['status'])
                ->first();

            if($existingExpenseStatement && $existingExpenseStatement['status'] !== 'proforma') {
                $result[$id] = [
                    'invalid_expense_statement_status' => 'An expense statement already exist for this period and must be in "proforma" status to preclose the period.'
                ];
                continue;
            }
        }
        return $result;
    }

    protected static function policyCanClose($self) {
        $result = [];
        $self->read(['status', 'fiscal_year_id' => ['status']]);
        foreach($self as $id => $fiscalPeriod) {
            if(!$fiscalPeriod['fiscal_year_id']) {
                $result[$id] = [
                    'missing_fiscal_year' => 'Fiscal Year is mandatory.'
                ];
                continue;
            }

            if(!in_array($fiscalPeriod['status'], ['open', 'preclosed'])) {
                $result[$id] = [
                    'invalid_status' => 'Period already closed.'
                ];
                continue;
            }
            if(!in_array($fiscalPeriod['fiscal_year_id']['status'], ['open', 'preclosed'])) {
                $result[$id] = [
                    'invalid_fiscal_year_status' => 'Fiscal Year must be open or preclosed for a period to be closed.'
                ];
                continue;
            }
        }
        return $result;
    }

    public static function onbeforeClose($self) {
        // #todo #memo - nothing to do here: handled in expense statement and/or in FiscalYear
        // $self->do('generate_accounting_entries');
    }

    /**
     * Create accounting entries for closing the period.
     * #todo - to be completed
     *
     * - empty account expense_provisions with owners accounts
     *
     * il y a une question en cours sur la pertinence de faire cela (a priori uniquement 1) par tradition et 2) pour faciliter les calculs pour des infos sur des intervalles de dates arbitraires)
     */
    protected static function doGenerateAccountingEntries($self) {
        $self->read([
                'condo_id',
                'date_from',
                'date_to',
                'fiscal_year_id'
            ]);

        foreach($self as $id => $fiscalPeriod) {
            $miscJournal = Journal::search([
                    ['condo_id', '=', $fiscalPeriod['condo_id']],
                    ['journal_type', '=', 'MISC']
                ])
                ->first();

            if(!$miscJournal) {
                throw new \Exception('missing_misc_journal', EQ_ERROR_INVALID_CONFIG);
            }

            // retrieve expense provision account
            $expenseProvisionAccount = Account::search([
                    ['condo_id', '=', $fiscalPeriod['condo_id']],
                    ['operation_assignment', '=', 'expense_provisions']
                ])
                ->read(['id'])
                ->first();

            // #memo - execution can still be 'proforma' or can have been cancelled at some point in the period
            $requestExecutions = FundRequestExecution::search([
                    ['condo_id', '=', $fiscalPeriod['condo_id']],
                    ['posting_date', '>=', $fiscalPeriod['date_from']],
                    ['posting_date', '<=', $fiscalPeriod['date_to']],
                    ['status', '=', 'posted']
                ])
                ->read([
                    'fund_request_id' => ['request_type'],
                    'execution_lines_ids' => ['ownership_id', 'price']
                ]);

            $map_ownership_amounts = [];
            foreach($requestExecutions as $requestExecution) {
                if($requestExecution['fund_request_id']['request_type'] !== 'expense_provisions') {
                    continue;
                }
                foreach($requestExecution['execution_lines_ids'] as $requestExecutionLine) {
                    $ownership_id = $requestExecutionLine['ownership_id'];
                    $map_ownership_amounts[$ownership_id] = ($map_ownership_amounts[$ownership_id] ?? 0) + $requestExecutionLine['price'];
                }
            }

            if(count($map_ownership_amounts)) {
                $accountingEntry = AccountingEntry::create([
                        'condo_id'          => $fiscalPeriod['condo_id'],
                        'journal_id'        => $miscJournal['id'],
                        'description'       => 'Extourne des provisions pour charges',
                        'is_temp'           => true,
                        'fiscal_year_id'    => $fiscalPeriod['fiscal_year_id'],
                        'entry_date'        => time()
                    ])
                    ->first();

                foreach($map_ownership_amounts as $ownership_id => $amount) {
                    $ownershipAccount = Account::search([
                            ['condo_id', '=', $fiscalPeriod['condo_id']],
                            ['ownership_id', '=', $ownership_id],
                            ['operation_assignment', '=', 'co_owners_owner_working_fund']
                        ])
                        ->first();

                    if(!$ownershipAccount) {
                        throw new \Exception('missing_ownership_accounting_account', EQ_ERROR_INVALID_PARAM);
                    }

                    // debit account `expense_provisions` (7001)
                    AccountingEntryLine::create([
                            'condo_id'              => $fiscalPeriod['condo_id'],
                            'accounting_entry_id'   => $accountingEntry['id'],
                            'account_id'            => $expenseProvisionAccount['id'],
                            'debit'                 => $amount > 0.0 ? abs($amount) : 0.0,
                            'credit'                => $amount < 0.0 ? abs($amount) : 0.0
                        ]);

                    // credit owner account
                    AccountingEntryLine::create([
                            'condo_id'              => $fiscalPeriod['condo_id'],
                            'accounting_entry_id'   => $accountingEntry['id'],
                            'account_id'            => $ownershipAccount['id'],
                            'debit'                 => $amount < 0.0 ? abs($amount) : 0.0,
                            'credit'                => $amount > 0.0 ? abs($amount) : 0.0
                        ]);

                }

                // validate accounting entry
                AccountingEntry::id($accountingEntry['id'])->transition('validate');
            }

        }
    }

}
