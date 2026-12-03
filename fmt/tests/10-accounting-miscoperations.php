<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use documents\Document;
use documents\processing\DocumentProcess;
use equal\data\DataFormatter;
use finance\accounting\Account;
use finance\accounting\FiscalYear;
use finance\accounting\Journal;
use finance\bank\BankStatement;
use finance\bank\BankStatementImport;
use finance\bank\BankStatementLine;
use finance\bank\CondominiumBankAccount;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlsDate;
use realestate\finance\accounting\AccountingEntry;
use realestate\finance\accounting\AccountingEntryLine;
use realestate\finance\accounting\MoneyTransfer;
use realestate\property\Condominium;
use realestate\sale\pay\Funding;

$providers = eQual::inject(['context', 'orm', 'auth', 'access']);
$testFixtures = [];

$tests = [
    '1101' => [
        'description' => 'Create and validate a balanced opening accounting entry.',
        'help'        => 'Validate a balanced accounting entry and verify its impact relative to the initial bank balance.',
        'return'      => ['array'],
        'arrange'     => function() use(&$testFixtures) {
            $condominium = Condominium::search(['registration_number', '=', '0554791203'])
                ->read(['id'])
                ->first();

            if(!$condominium) {
                throw new Exception('missing_test_condominium');
            }

            $savingsAccount = CondominiumBankAccount::search([
                    ['condo_id', '=', $condominium['id']],
                    ['bank_account_type', '=', 'bank_savings']
                ])
                ->read(['id', 'accounting_account_id', 'current_balance'])
                ->first();
            $journal = Journal::search([
                    ['condo_id', '=', $condominium['id']],
                    ['journal_type', '=', 'MISC']
                ])
                ->read(['id'])
                ->first();
            $transferAccount = Account::search([
                    ['condo_id', '=', $condominium['id']],
                    ['operation_assignment', '=', 'bank_transfer']
                ])
                ->read(['id'])
                ->first();
            $fiscalYear = FiscalYear::search([
                    ['condo_id', '=', $condominium['id']],
                    ['status', '=', 'open']
                ])
                ->read(['date_from'])
                ->first();

            if(!$savingsAccount || !$journal || !$transferAccount || !$fiscalYear) {
                throw new Exception('incomplete_test_accounting_context');
            }

            $fixture = [
                'condo_id'                => $condominium['id'],
                'savings_account_id'      => $savingsAccount['id'],
                'initial_savings_balance' => (float) $savingsAccount['current_balance']
            ];

            $accountingEntry = AccountingEntry::create([
                    'condo_id'    => $condominium['id'],
                    'description' => 'TEST 1101 opening balance',
                    'entry_date'  => $fiscalYear['date_from'],
                    'journal_id'  => $journal['id']
                ])
                ->read(['id'])
                ->first();

            $fixture['amount'] = round(5000 + ($accountingEntry['id'] / 100), 2);
            $fixture['opening_entry_id'] = $accountingEntry['id'];

            AccountingEntryLine::create([
                'condo_id'            => $condominium['id'],
                'accounting_entry_id' => $accountingEntry['id'],
                'account_id'          => $transferAccount['id'],
                'credit'              => $fixture['amount']
            ]);
            AccountingEntryLine::create([
                'condo_id'            => $condominium['id'],
                'accounting_entry_id' => $accountingEntry['id'],
                'account_id'          => $savingsAccount['accounting_account_id'],
                'debit'               => $fixture['amount']
            ]);

            $testFixtures['1101'] = $fixture;

            return $fixture;
        },
        'act'         => function($fixture) {
            AccountingEntry::id($fixture['opening_entry_id'])->transition('validate');

            return $fixture;
        },
        'assert'      => function($fixture) {
            $bankAccount = CondominiumBankAccount::id($fixture['savings_account_id'])
                ->read(['current_balance'])
                ->first();

            return $bankAccount
                && abs($bankAccount['current_balance'] - $fixture['initial_savings_balance'] - $fixture['amount']) < 0.01;
        },
        'rollback'    => function() use(&$testFixtures, $providers) {
            $fixture = $testFixtures['1101'] ?? null;
            if(!is_array($fixture)) {
                return;
            }

            /* @var \equal\orm\ObjectManager $orm */
            $orm = $providers['orm'];
            $openingEntry = AccountingEntry::id($fixture['opening_entry_id'])
                ->read(['status', 'reversed_entry_id'])
                ->first();
            $openingEntryIds = [$fixture['opening_entry_id']];

            if($openingEntry && $openingEntry['status'] === 'validated') {
                AccountingEntry::id($fixture['opening_entry_id'])->do('cancel');
                $openingEntry = AccountingEntry::id($fixture['opening_entry_id'])
                    ->read(['reversed_entry_id'])
                    ->first();
            }
            if($openingEntry && $openingEntry['reversed_entry_id']) {
                $openingEntryIds[] = $openingEntry['reversed_entry_id'];
            }

            $orm->delete(AccountingEntry::getType(), array_unique($openingEntryIds), true);
            unset($testFixtures['1101']);
        }
    ],

    '1102' => [
        'description' => 'Create and post a money transfer.',
        'help'        => 'Create an isolated opening balance, post a money transfer and verify the resulting available balance.',
        'return'      => ['array'],
        'arrange'     => function() use(&$testFixtures) {
            $condominium = Condominium::search(['registration_number', '=', '0554791203'])
                ->read(['id'])
                ->first();

            if(!$condominium) {
                throw new Exception('missing_test_condominium');
            }

            $currentAccount = CondominiumBankAccount::search([
                    ['condo_id', '=', $condominium['id']],
                    ['bank_account_type', '=', 'bank_current']
                ])
                ->read(['id'])
                ->first();
            $savingsAccount = CondominiumBankAccount::search([
                    ['condo_id', '=', $condominium['id']],
                    ['bank_account_type', '=', 'bank_savings']
                ])
                ->read(['id', 'accounting_account_id', 'available_balance'])
                ->first();
            $journal = Journal::search([
                    ['condo_id', '=', $condominium['id']],
                    ['journal_type', '=', 'MISC']
                ])
                ->read(['id'])
                ->first();
            $transferAccount = Account::search([
                    ['condo_id', '=', $condominium['id']],
                    ['operation_assignment', '=', 'bank_transfer']
                ])
                ->read(['id'])
                ->first();
            $fiscalYear = FiscalYear::search([
                    ['condo_id', '=', $condominium['id']],
                    ['status', '=', 'open']
                ])
                ->read(['date_from'])
                ->first();

            if(!$currentAccount || !$savingsAccount || !$journal || !$transferAccount || !$fiscalYear) {
                throw new Exception('incomplete_test_accounting_context');
            }

            $accountingEntry = AccountingEntry::create([
                    'condo_id'    => $condominium['id'],
                    'description' => 'TEST 1102 money transfer opening balance',
                    'entry_date'  => $fiscalYear['date_from'],
                    'journal_id'  => $journal['id']
                ])
                ->read(['id'])
                ->first();
            $amount = round(5000 + ($accountingEntry['id'] / 100), 2);

            AccountingEntryLine::create([
                'condo_id'            => $condominium['id'],
                'accounting_entry_id' => $accountingEntry['id'],
                'account_id'          => $transferAccount['id'],
                'credit'              => $amount
            ]);
            AccountingEntryLine::create([
                'condo_id'            => $condominium['id'],
                'accounting_entry_id' => $accountingEntry['id'],
                'account_id'          => $savingsAccount['accounting_account_id'],
                'debit'               => $amount
            ]);
            AccountingEntry::id($accountingEntry['id'])->transition('validate');

            $moneyTransfer = MoneyTransfer::create([
                    'condo_id'                    => $condominium['id'],
                    'description'                 => 'TEST 1102 money transfer',
                    'posting_date'                => time(),
                    'amount'                      => $amount,
                    'bank_account_id'             => $savingsAccount['id'],
                    'counterpart_bank_account_id' => $currentAccount['id']
                ])
                ->read(['id'])
                ->first();

            $testFixtures['1102'] = [
                'opening_entry_id'         => $accountingEntry['id'],
                'money_transfer_id'        => $moneyTransfer['id'],
                'savings_account_id'       => $savingsAccount['id'],
                'initial_available_balance' => (float) $savingsAccount['available_balance']
            ];

            return $testFixtures['1102'];
        },
        'act'         => function($fixture) {
            MoneyTransfer::id($fixture['money_transfer_id'])->transition('post');

            return $fixture;
        },
        'assert'      => function($fixture) {
            $bankAccount = CondominiumBankAccount::id($fixture['savings_account_id'])
                ->read(['available_balance'])
                ->first();

            return $bankAccount
                && abs($bankAccount['available_balance'] - $fixture['initial_available_balance']) < 0.01;
        },
        'rollback'    => function() use(&$testFixtures, $providers) {
            $fixture = $testFixtures['1102'] ?? null;
            if(!is_array($fixture)) {
                return;
            }

            /* @var \equal\orm\ObjectManager $orm */
            $orm = $providers['orm'];
            $fundings = Funding::search(['money_transfer_id', '=', $fixture['money_transfer_id']])
                ->read(['sepa_document_id']);
            $fundingIds = [];
            $sepaDocumentIds = [];

            foreach($fundings as $fundingId => $funding) {
                $fundingIds[] = $fundingId;
                if($funding['sepa_document_id']) {
                    $sepaDocumentIds[] = $funding['sepa_document_id'];
                }
            }

            if(count($fundingIds)) {
                $orm->delete(Funding::getType(), $fundingIds, true);
            }
            if(count($sepaDocumentIds)) {
                $orm->delete(Document::getType(), $sepaDocumentIds, true);
            }
            $orm->delete(MoneyTransfer::getType(), $fixture['money_transfer_id'], true);

            $openingEntry = AccountingEntry::id($fixture['opening_entry_id'])
                ->read(['status', 'reversed_entry_id'])
                ->first();
            $openingEntryIds = [$fixture['opening_entry_id']];

            if($openingEntry && $openingEntry['status'] === 'validated') {
                AccountingEntry::id($fixture['opening_entry_id'])->do('cancel');
                $openingEntry = AccountingEntry::id($fixture['opening_entry_id'])
                    ->read(['reversed_entry_id'])
                    ->first();
            }
            if($openingEntry && $openingEntry['reversed_entry_id']) {
                $openingEntryIds[] = $openingEntry['reversed_entry_id'];
            }

            $orm->delete(AccountingEntry::getType(), array_unique($openingEntryIds), true);
            unset($testFixtures['1102']);
        }
    ],

    '1103' => [
        'description' => 'Import bank statements and reconcile an isolated money transfer.',
        'help'        => 'Create and post a transfer, import its bank statements, then verify that reconciliation balances the transfer.',
        'return'      => ['array'],
        'arrange'     => function() use(&$testFixtures) {
            $condominium = Condominium::search(['registration_number', '=', '0554791203'])
                ->read(['id'])
                ->first();

            if(!$condominium) {
                throw new Exception('missing_test_condominium');
            }

            $currentAccount = CondominiumBankAccount::search([
                    ['condo_id', '=', $condominium['id']],
                    ['bank_account_type', '=', 'bank_current']
                ])
                ->read(['id'])
                ->first();
            $savingsAccount = CondominiumBankAccount::search([
                    ['condo_id', '=', $condominium['id']],
                    ['bank_account_type', '=', 'bank_savings']
                ])
                ->read(['id', 'accounting_account_id'])
                ->first();
            $journal = Journal::search([
                    ['condo_id', '=', $condominium['id']],
                    ['journal_type', '=', 'MISC']
                ])
                ->read(['id'])
                ->first();
            $transferAccount = Account::search([
                    ['condo_id', '=', $condominium['id']],
                    ['operation_assignment', '=', 'bank_transfer']
                ])
                ->read(['id'])
                ->first();
            $fiscalYear = FiscalYear::search([
                    ['condo_id', '=', $condominium['id']],
                    ['status', '=', 'open']
                ])
                ->read(['date_from'])
                ->first();

            if(!$currentAccount || !$savingsAccount || !$journal || !$transferAccount || !$fiscalYear) {
                throw new Exception('incomplete_test_accounting_context');
            }

            $accountingEntry = AccountingEntry::create([
                    'condo_id'    => $condominium['id'],
                    'description' => 'TEST 1103 reconciled money transfer opening balance',
                    'entry_date'  => $fiscalYear['date_from'],
                    'journal_id'  => $journal['id']
                ])
                ->read(['id'])
                ->first();
            $amount = round(5000 + ($accountingEntry['id'] / 100), 2);

            AccountingEntryLine::create([
                'condo_id'            => $condominium['id'],
                'accounting_entry_id' => $accountingEntry['id'],
                'account_id'          => $transferAccount['id'],
                'credit'              => $amount
            ]);
            AccountingEntryLine::create([
                'condo_id'            => $condominium['id'],
                'accounting_entry_id' => $accountingEntry['id'],
                'account_id'          => $savingsAccount['accounting_account_id'],
                'debit'               => $amount
            ]);
            AccountingEntry::id($accountingEntry['id'])->transition('validate');

            $moneyTransfer = MoneyTransfer::create([
                    'condo_id'                    => $condominium['id'],
                    'description'                 => 'TEST 1103 reconciled money transfer',
                    'posting_date'                => time(),
                    'amount'                      => $amount,
                    'bank_account_id'             => $savingsAccount['id'],
                    'counterpart_bank_account_id' => $currentAccount['id']
                ])
                ->read(['id'])
                ->first();

            $testFixtures['1103'] = [
                'condo_id'            => $condominium['id'],
                'current_account_id'  => $currentAccount['id'],
                'savings_account_id'  => $savingsAccount['id'],
                'entry_date'          => $fiscalYear['date_from'],
                'amount'              => $amount,
                'opening_entry_id'    => $accountingEntry['id'],
                'money_transfer_id'   => $moneyTransfer['id']
            ];

            return $testFixtures['1103'];
        },
        'act'         => function() use(&$testFixtures) {
            $fixture = &$testFixtures['1103'];

            MoneyTransfer::id($fixture['money_transfer_id'])->transition('post');

            $funding = Funding::search([
                    ['money_transfer_id', '=', $fixture['money_transfer_id']],
                    ['bank_account_id', '=', $fixture['savings_account_id']]
                ])
                ->read(['payment_reference'])
                ->first();

            if(!$funding || !$funding['payment_reference']) {
                throw new Exception('missing_test_money_transfer_reference');
            }

            $spreadsheet = IOFactory::load(EQ_BASEDIR . '/packages/fmt/tests/bank_isabel_demo.xlsx');
            $worksheet = $spreadsheet->getActiveSheet();
            $paymentReference = DataFormatter::format($funding['payment_reference'], 'scor');
            $worksheet->setCellValue('T2', $paymentReference);
            $worksheet->setCellValue('T3', $paymentReference);

            $currentAccount = CondominiumBankAccount::id($fixture['current_account_id'])
                ->read(['current_balance'])
                ->first();
            $savingsAccount = CondominiumBankAccount::id($fixture['savings_account_id'])
                ->read(['current_balance'])
                ->first();

            $statementNumber = ($fixture['money_transfer_id'] * 2) % 1000;
            $worksheet->setCellValue('G2', sprintf('%03d', $statementNumber));
            $worksheet->setCellValue('G3', sprintf('%03d', ($statementNumber + 1) % 1000));
            $worksheet->setCellValue('J2', $currentAccount['current_balance']);
            $worksheet->setCellValue('L2', $currentAccount['current_balance'] + $fixture['amount']);
            $worksheet->setCellValue('P2', $fixture['amount']);
            $worksheet->setCellValue('J3', $savingsAccount['current_balance']);
            $worksheet->setCellValue('L3', $savingsAccount['current_balance'] - $fixture['amount']);
            $worksheet->setCellValue('P3', -$fixture['amount']);

            $statementDate = XlsDate::PHPToExcel($fixture['entry_date']);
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

            $importName = "test_1103_bank_statement_import_{$fixture['money_transfer_id']}.xlsx";
            $processName = pathinfo($importName, PATHINFO_FILENAME);
            $fixture['expected_process_names'] = [
                $processName . '(1).xlsx',
                $processName . '(2).xlsx'
            ];

            $bankStatementImport = BankStatementImport::create(['name' => $importName])
                ->read(['id'])
                ->first();
            $fixture['bank_statement_import_id'] = $bankStatementImport['id'];

            BankStatementImport::id($bankStatementImport['id'])->update(['data' => $data]);

            $fixture['document_process_ids'] = [];
            $fixture['document_ids'] = [];
            $fixture['bank_statement_ids'] = [];

            foreach($fixture['expected_process_names'] as $expectedProcessName) {
                $documentProcess = DocumentProcess::search(['name', '=', $expectedProcessName])
                    ->read(['id', 'document_id', 'document_bank_statement_id'])
                    ->first(true);

                if(!$documentProcess) {
                    continue;
                }

                $fixture['document_process_ids'][] = $documentProcess['id'];
                if($documentProcess['document_id']) {
                    $fixture['document_ids'][] = $documentProcess['document_id'];
                }
                if($documentProcess['document_bank_statement_id']) {
                    $fixture['bank_statement_ids'][] = $documentProcess['document_bank_statement_id'];
                }
            }

            if(count($fixture['bank_statement_ids']) !== 2) {
                throw new Exception('unexpected_test_bank_statement_count');
            }

            BankStatement::ids($fixture['bank_statement_ids'])
                ->do('attempt_reconcile')
                ->transition('post');

            return $fixture;
        },
        'assert'      => function($fixture) {
            $moneyTransfer = MoneyTransfer::id($fixture['money_transfer_id'])
                ->read(['payment_status'])
                ->first();

            return $moneyTransfer && $moneyTransfer['payment_status'] === 'balanced';
        },
        'rollback'    => function() use(&$testFixtures, $providers) {
            $fixture = $testFixtures['1103'] ?? null;
            if(!is_array($fixture)) {
                return;
            }

            /* @var \equal\orm\ObjectManager $orm */
            $orm = $providers['orm'];
            $accountingEntryIds = [];
            $documentProcessIds = $fixture['document_process_ids'] ?? [];
            $documentIds = $fixture['document_ids'] ?? [];
            $statementIds = $fixture['bank_statement_ids'] ?? [];

            foreach($fixture['expected_process_names'] ?? [] as $expectedProcessName) {
                $documentProcess = DocumentProcess::search(['name', '=', $expectedProcessName])
                    ->read(['id', 'document_id', 'document_bank_statement_id'])
                    ->first(true);

                if(!$documentProcess) {
                    continue;
                }

                $documentProcessIds[] = $documentProcess['id'];
                if($documentProcess['document_id']) {
                    $documentIds[] = $documentProcess['document_id'];
                }
                if($documentProcess['document_bank_statement_id']) {
                    $statementIds[] = $documentProcess['document_bank_statement_id'];
                }
            }

            $documentProcessIds = array_unique($documentProcessIds);
            $documentIds = array_unique($documentIds);
            $statementIds = array_unique($statementIds);

            if(count($statementIds)) {
                $statements = BankStatement::ids($statementIds)
                    ->read(['document_process_id', 'document_id', 'statement_lines_ids']);
                $statementLineIds = [];

                foreach($statements as $statement) {
                    if($statement['document_process_id']) {
                        $documentProcessIds[] = $statement['document_process_id'];
                    }
                    if($statement['document_id']) {
                        $documentIds[] = $statement['document_id'];
                    }
                    $statementLineIds = array_merge($statementLineIds, $statement['statement_lines_ids']);
                }

                if(count($statementLineIds)) {
                    $statementLines = BankStatementLine::ids($statementLineIds)
                        ->read(['status', 'accounting_entry_id']);
                    $postedStatementLineIds = [];

                    foreach($statementLines as $statementLineId => $statementLine) {
                        if($statementLine['accounting_entry_id']) {
                            $accountingEntryIds[] = $statementLine['accounting_entry_id'];
                        }
                        if($statementLine['status'] === 'posted') {
                            $postedStatementLineIds[] = $statementLineId;
                        }
                    }

                    if(count($postedStatementLineIds)) {
                        BankStatementLine::ids($postedStatementLineIds)->do('cancel');
                    }
                }

                $orm->delete(BankStatement::getType(), $statementIds, true);
            }

            if(count($documentProcessIds)) {
                $orm->delete(DocumentProcess::getType(), array_unique($documentProcessIds), true);
            }
            if(count($documentIds)) {
                $orm->delete(Document::getType(), array_unique($documentIds), true);
            }

            if(count($accountingEntryIds)) {
                $accountingEntries = AccountingEntry::ids($accountingEntryIds)
                    ->read(['reversed_entry_id']);
                foreach($accountingEntries as $accountingEntry) {
                    if($accountingEntry['reversed_entry_id']) {
                        $accountingEntryIds[] = $accountingEntry['reversed_entry_id'];
                    }
                }
                $orm->delete(AccountingEntry::getType(), array_unique($accountingEntryIds), true);
            }

            if(!empty($fixture['bank_statement_import_id'])) {
                $orm->delete(BankStatementImport::getType(), $fixture['bank_statement_import_id'], true);
            }

            $fundings = Funding::search(['money_transfer_id', '=', $fixture['money_transfer_id']])
                ->read(['sepa_document_id']);
            $fundingIds = [];
            $sepaDocumentIds = [];

            foreach($fundings as $fundingId => $funding) {
                $fundingIds[] = $fundingId;
                if($funding['sepa_document_id']) {
                    $sepaDocumentIds[] = $funding['sepa_document_id'];
                }
            }

            if(count($fundingIds)) {
                $orm->delete(Funding::getType(), $fundingIds, true);
            }
            if(count($sepaDocumentIds)) {
                $orm->delete(Document::getType(), $sepaDocumentIds, true);
            }
            $orm->delete(MoneyTransfer::getType(), $fixture['money_transfer_id'], true);

            $openingEntry = AccountingEntry::id($fixture['opening_entry_id'])
                ->read(['status', 'reversed_entry_id'])
                ->first();
            $openingEntryIds = [$fixture['opening_entry_id']];

            if($openingEntry && $openingEntry['status'] === 'validated') {
                AccountingEntry::id($fixture['opening_entry_id'])->do('cancel');
                $openingEntry = AccountingEntry::id($fixture['opening_entry_id'])
                    ->read(['reversed_entry_id'])
                    ->first();
            }
            if($openingEntry && $openingEntry['reversed_entry_id']) {
                $openingEntryIds[] = $openingEntry['reversed_entry_id'];
            }

            $orm->delete(AccountingEntry::getType(), array_unique($openingEntryIds), true);
            unset($testFixtures['1103']);
        }
    ]
];
