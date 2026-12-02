<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use finance\accounting\Journal;
use finance\accounting\Account;
use finance\accounting\FiscalYear;
use finance\accounting\MiscOperation;
use finance\accounting\MiscOperationLine;
use finance\bank\BankStatement;
use finance\bank\BankStatementImport;
use finance\bank\CondominiumBankAccount;
use equal\data\DataFormatter;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlsDate;
use realestate\finance\accounting\AccountingEntry;
use realestate\finance\accounting\AccountingEntryLine;
use realestate\finance\accounting\MoneyTransfer;
use realestate\property\Condominium;
use realestate\sale\pay\Funding;

$providers = eQual::inject(['context', 'orm', 'auth', 'access']);

$getTestCondominium = function() {
    $condominium = Condominium::search(['registration_number', '=', '0554791203'])
        ->read(['id'])
        ->first();

    if(!$condominium) {
        throw new Exception('missing_test_condominium');
    }

    return $condominium;
};

$tests = [

    '1101' => [
            'description'       => "Create Misc Operation.",
            'help'              => "Create an accounting entry, with 2 balanced lines. Entry balance test is expected to return true.",
            'return'            => ['boolean'],
            'arrange'           => function() use($getTestCondominium) {

                    $condominium = $getTestCondominium();

                    $bankAccount = CondominiumBankAccount::search([
                            ['condo_id', '=', $condominium['id']],
                            ['bank_account_type', '=', 'bank_savings']
                        ])
                        ->read(['accounting_account_id'])
                        ->first();

                    $journal = Journal::search([
                            ['condo_id', '=', $condominium['id']],
                            ['journal_type', '=', 'MISC']
                        ])
                        ->first();
                    $transferAccount = Account::search([
                            ['condo_id', '=', $condominium['id']],
                            ['operation_assignment', '=', 'bank_transfer']
                        ])
                        ->first();

                    if(!$bankAccount || !$journal || !$transferAccount) {
                        throw new Exception('incomplete_test_accounting_context');
                    }

                    $accountingEntry = AccountingEntry::create([
                            'condo_id'          => $condominium['id'],
                            'description'       => 'reprise de compte épargne',
                            'entry_date'        => strtotime('2024-01-01T00:00:00Z'),
                            'journal_id'        => $journal['id']
                        ])
                        ->first();

                    AccountingEntryLine::create([
                            'condo_id'              => $condominium['id'],
                            'accounting_entry_id'   => $accountingEntry['id'],
                            'account_id'            => $transferAccount['id'],
                            'credit'                => 5000
                        ]);

                    AccountingEntryLine::create([
                            'condo_id'              => $condominium['id'],
                            'accounting_entry_id'   => $accountingEntry['id'],
                            'account_id'            => $bankAccount['accounting_account_id'],
                            'debit'                 => 5000
                        ]);

                    return $accountingEntry;
                },
            'act'               => function($accountingEntry) {
                    AccountingEntry::id($accountingEntry['id'])
                        ->transition('validate');
                },
            'assert'            => function() use($getTestCondominium) {
                    $condominium = $getTestCondominium();
                    $bankAccount = CondominiumBankAccount::search([
                            ['condo_id', '=', $condominium['id']],
                            ['bank_account_type', '=', 'bank_savings']
                        ])
                        ->read(['current_balance'])
                        ->first();

                    return $bankAccount && $bankAccount['current_balance'] == 5000;
                },
            'rollback'          => function() {
                }
        ],

    '1102' => [
            'description'       => "Create Money transfer.",
            'help'              => "Create an accounting entry, with 2 balanced lines. Entry balance test is expected to return true.",
            'return'            => ['boolean'],
            'arrange'           => function() use($getTestCondominium) {
                    $condominium = $getTestCondominium();
                    $currentAccount = CondominiumBankAccount::search([
                            ['condo_id', '=', $condominium['id']],
                            ['bank_account_type', '=', 'bank_current']
                        ])
                        ->first();

                    $savingsAccount = CondominiumBankAccount::search([
                            ['condo_id', '=', $condominium['id']],
                            ['bank_account_type', '=', 'bank_savings']
                        ])
                        ->first();

                    if(!$currentAccount || !$savingsAccount) {
                        throw new Exception('incomplete_test_bank_context');
                    }

                    $moneyTransfer = MoneyTransfer::create([
                            'condo_id'                      => $condominium['id'],
                            'description'                   => 'Money Transfer',
                            'posting_date'                  => time(),
                            'amount'                        => 5000,
                            'bank_account_id'               => $savingsAccount['id'],
                            'counterpart_bank_account_id'   => $currentAccount['id']
                        ])
                        ->read(['id'])
                        ->first();

                    return $moneyTransfer;
                },
            'act'               => function($moneyTransfer) {
                    MoneyTransfer::id($moneyTransfer['id'])
                        ->transition('post');
                },
            'assert'            => function() use($getTestCondominium) {
                    $condominium = $getTestCondominium();
                    $bankAccount = CondominiumBankAccount::search([
                            ['condo_id', '=', $condominium['id']],
                            ['bank_account_type', '=', 'bank_savings']
                        ])
                        ->read(['available_balance'])
                        ->first();

                    return $bankAccount && abs($bankAccount['available_balance']) < 0.01;
                },
            'rollback'          => function() {
                }
        ],
    '1103' => [
            'description'       => "Import Bank statement with Money transfer.",
            'help'              => "Load a bank statement, validate it, and account for the validation of the Money Transfer.",
            'return'            => ['boolean'],
            'arrange'           => function() use($getTestCondominium) {
                    $condominium = $getTestCondominium();
                    $moneyTransfer = MoneyTransfer::search(
                            [
                                ['condo_id', '=', $condominium['id']],
                                ['status', '=', 'posted']
                            ],
                            ['sort' => ['id' => 'desc'], 'limit' => 1]
                        )
                        ->read(['id'])
                        ->first();

                    if(!$moneyTransfer) {
                        throw new Exception('missing_test_money_transfer');
                    }

                    $funding = Funding::search(['money_transfer_id', '=', $moneyTransfer['id']])
                        ->read(['payment_reference'])
                        ->first();

                    if(!$funding || !$funding['payment_reference']) {
                        throw new Exception('missing_test_money_transfer_reference');
                    }

                    $fiscalYear = FiscalYear::search([
                            ['condo_id', '=', $condominium['id']],
                            ['status', '=', 'open']
                        ])
                        ->read(['date_from'])
                        ->first();

                    if(!$fiscalYear) {
                        throw new Exception('missing_test_open_fiscal_year');
                    }

                    $spreadsheet = IOFactory::load(EQ_BASEDIR . '/packages/fmt/tests/bank_isabel_demo.xlsx');
                    $worksheet = $spreadsheet->getActiveSheet();
                    $paymentReference = DataFormatter::format($funding['payment_reference'], 'scor');
                    $worksheet->setCellValue('T2', $paymentReference);
                    $worksheet->setCellValue('T3', $paymentReference);

                    $statementDate = XlsDate::PHPToExcel($fiscalYear['date_from']);
                    foreach(['I2', 'K2', 'N2', 'O2', 'I3', 'K3', 'N3', 'O3'] as $cell) {
                        $worksheet->setCellValue($cell, $statementDate);
                    }

                    $tmpFile = tempnam(sys_get_temp_dir(), 'bank_statement_import_test_');
                    if($tmpFile === false) {
                        throw new Exception('unable_to_create_temporary_import_file', EQ_ERROR_UNKNOWN);
                    }

                    try {
                        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tmpFile);
                        $data = file_get_contents($tmpFile);
                    }
                    finally {
                        $spreadsheet->disconnectWorksheets();
                        unlink($tmpFile);
                    }

                    BankStatementImport::create()
                        ->update(['name' => 'bank_statement_import.xlsx'])
                        ->update(['data' => $data]);

                    return $moneyTransfer['id'];
                },
            'act'               => function($money_transfer_id) use($getTestCondominium) {
                    $condominium = $getTestCondominium();
                    BankStatement::search(['condo_id', '=', $condominium['id']], ['sort' => ['date' => 'desc'], 'limit' => 2])
                        ->do('attempt_reconcile')
                        ->transition('post');

                    return $money_transfer_id;
                },
            'assert'            => function($money_transfer_id) {
                    $moneyTransfer = MoneyTransfer::id($money_transfer_id)
                        ->read(['payment_status'])
                        ->first();

                    return $moneyTransfer && $moneyTransfer['payment_status'] === 'balanced';
                },
            'rollback'          => function() {
                }
        ]

];
