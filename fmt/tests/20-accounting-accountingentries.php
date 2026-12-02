<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use finance\accounting\Account;
use finance\accounting\AccountingEntry;
use finance\accounting\AccountingEntryLine;
use finance\accounting\FiscalYear;
use finance\accounting\Journal;
use realestate\property\Condominium;

$providers = eQual::inject(['context', 'orm', 'auth', 'access']);

$getAccountingFixture = function() {
    $condominium = Condominium::search(['registration_number', '=', '0554791203'])
        ->read(['id'])
        ->first();

    if(!$condominium) {
        throw new Exception('missing_test_condominium');
    }

    $fiscal_year = FiscalYear::search([
            ['condo_id', '=', $condominium['id']],
            ['status', '=', 'open']
        ])
        ->read(['id', 'date_from'])
        ->first();
    $journal = Journal::search([
            ['condo_id', '=', $condominium['id']],
            ['journal_type', '=', 'PURC']
        ])
        ->read(['id'])
        ->first();
    $expense_account = Account::search([
            ['condo_id', '=', $condominium['id']],
            ['code', '=', '6100003']
        ])
        ->read(['id'])
        ->first();
    $supplier_account = Account::search([
            ['condo_id', '=', $condominium['id']],
            ['code', '=', '440']
        ])
        ->read(['id'])
        ->first();

    if(!$fiscal_year || !$journal || !$expense_account || !$supplier_account) {
        throw new Exception('incomplete_test_accounting_context');
    }

    return [
        'condo_id'            => $condominium['id'],
        'fiscal_year_id'      => $fiscal_year['id'],
        'entry_date'          => $fiscal_year['date_from'],
        'journal_id'          => $journal['id'],
        'expense_account_id'  => $expense_account['id'],
        'supplier_account_id' => $supplier_account['id']
    ];
};

$createAccountingEntry = function($description, $credit) use($getAccountingFixture) {
    $fixture = $getAccountingFixture();

    $accounting_entry = AccountingEntry::create([
            'condo_id'       => $fixture['condo_id'],
            'description'    => $description,
            'status'         => 'pending',
            'journal_id'     => $fixture['journal_id'],
            'fiscal_year_id' => $fixture['fiscal_year_id'],
            'entry_date'     => $fixture['entry_date']
        ])
        ->read(['id'])
        ->first();

    AccountingEntryLine::create([
        'condo_id'            => $fixture['condo_id'],
        'accounting_entry_id' => $accounting_entry['id'],
        'account_id'          => $fixture['expense_account_id'],
        'debit'               => 1000.0,
        'credit'              => 0.0
    ]);

    AccountingEntryLine::create([
        'condo_id'            => $fixture['condo_id'],
        'accounting_entry_id' => $accounting_entry['id'],
        'account_id'          => $fixture['supplier_account_id'],
        'debit'               => 0.0,
        'credit'              => $credit
    ]);

    return $accounting_entry['id'];
};

$cleanupAccountingEntry = function($accounting_entry_id) use($providers) {
    if(!$accounting_entry_id) {
        return;
    }

    $entry = AccountingEntry::id($accounting_entry_id)
        ->read(['reversed_entry_id'])
        ->first();

    $entry_ids = [$accounting_entry_id];
    if($entry && $entry['reversed_entry_id']) {
        $entry_ids[] = $entry['reversed_entry_id'];
    }

    ['orm' => $orm] = $providers;
    $entry_line_ids = AccountingEntryLine::search(['accounting_entry_id', 'in', $entry_ids])->ids();
    if(count($entry_line_ids)) {
        $orm->delete(AccountingEntryLine::getType(), $entry_line_ids, true);
    }
    $orm->delete(AccountingEntry::getType(), $entry_ids, true);
};

$tests = [
    '1101' => [
        'description' => 'Accounting entry with balanced lines.',
        'help'        => 'Create an accounting entry with two balanced lines and verify its computed balance.',
        'return'      => ['boolean'],
        'arrange'     => function() use($createAccountingEntry) {
            return $createAccountingEntry('TEST balanced accounting entry', 1000.0);
        },
        'act'         => function($accounting_entry_id) {
            return $accounting_entry_id;
        },
        'assert'      => function($accounting_entry_id) {
            $accounting_entry = AccountingEntry::id($accounting_entry_id)
                ->read(['is_balanced'])
                ->first();

            return $accounting_entry['is_balanced'];
        },
        'rollback'    => function($accounting_entry_id) use($cleanupAccountingEntry) {
            $cleanupAccountingEntry($accounting_entry_id);
        }
    ],

    '1102' => [
        'description' => 'Accounting entry with non-balanced lines.',
        'help'        => 'Create an accounting entry with two non-balanced lines and verify its computed balance.',
        'return'      => ['boolean'],
        'arrange'     => function() use($createAccountingEntry) {
            return $createAccountingEntry('TEST non-balanced accounting entry', 500.0);
        },
        'act'         => function($accounting_entry_id) {
            return $accounting_entry_id;
        },
        'assert'      => function($accounting_entry_id) {
            $accounting_entry = AccountingEntry::id($accounting_entry_id)
                ->read(['is_balanced'])
                ->first();

            return !$accounting_entry['is_balanced'];
        },
        'rollback'    => function($accounting_entry_id) use($cleanupAccountingEntry) {
            $cleanupAccountingEntry($accounting_entry_id);
        }
    ],

    '1103' => [
        'description' => 'Accounting entry cancellation creates a linked reversal entry.',
        'help'        => 'Validate and cancel an entry, then verify that both entries are linked and reversed.',
        'return'      => ['boolean'],
        'arrange'     => function() use($createAccountingEntry) {
            return $createAccountingEntry('TEST reversible accounting entry', 1000.0);
        },
        'act'         => function($accounting_entry_id) {
            AccountingEntry::id($accounting_entry_id)->transition('validate');
            AccountingEntry::id($accounting_entry_id)->do('cancel');
            return $accounting_entry_id;
        },
        'assert'      => function($accounting_entry_id) {
            $entry = AccountingEntry::id($accounting_entry_id)
                ->read(['id', 'status', 'reversed_entry_id'])
                ->first();

            if(!$entry || $entry['status'] !== 'reversed' || !$entry['reversed_entry_id']) {
                return false;
            }

            $reverse_entry = AccountingEntry::id($entry['reversed_entry_id'])
                ->read(['id', 'status', 'reversed_entry_id'])
                ->first();

            return $reverse_entry
                && $reverse_entry['status'] === 'reversed'
                && $reverse_entry['reversed_entry_id'] === $accounting_entry_id;
        },
        'rollback'    => function($accounting_entry_id) use($cleanupAccountingEntry) {
            $cleanupAccountingEntry($accounting_entry_id);
        }
    ]
];
