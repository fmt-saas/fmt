<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use documents\Document;
use documents\DocumentSubtype;
use documents\DocumentType;
use documents\processing\DocumentProcess;
use documents\recording\RecordingRuleLine;
use finance\accounting\Account;
use finance\accounting\FiscalPeriod;
use finance\bank\CondominiumBankAccount;
use finance\bank\SuppliershipBankAccount;
use hr\employee\Employee;
use hr\role\Role;
use hr\role\RoleAssignment;
use identity\Group;
use identity\Identity;
use identity\User;
use purchase\supplier\Supplier;
use purchase\supplier\Suppliership;
use purchase\supplier\SupplierType;
use realestate\finance\accounting\AccountingEntry;
use realestate\finance\accounting\AccountingEntryLine;
use realestate\property\Condominium;
use realestate\purchase\accounting\invoice\PurchaseInvoice;
use realestate\purchase\accounting\invoice\PurchaseInvoiceImport;
use realestate\purchase\accounting\invoice\PurchaseInvoiceLine;
use realestate\sale\pay\Funding;
use realestate\sale\pay\FundingAllocation;

$providers = eQual::inject(['context', 'orm', 'auth', 'access']);

$prepareDocumentValidation = function(string $test_id, ?string $role_code, ?int $process_condo_id, ?int $assignment_condo_id) use ($providers) {
    $document_type = DocumentType::search(['code', '=', 'supplier_invoice'])
        ->read(['id'])
        ->first();

    $role = null;
    if($role_code !== null) {
        $role = Role::search(['code', '=', $role_code])
            ->read(['id'])
            ->first();
    }

    if(!$document_type || ($role_code !== null && !$role)) {
        throw new Exception('document_validation_fixture_missing_reference', EQ_ERROR_UNKNOWN);
    }

    $employee = Employee::create([
            'firstname' => 'Document Validation',
            'lastname'  => 'Test Validator'
        ])
        ->read(['id', 'identity_id'])
        ->first();

    $groups_ids = Group::search(['name', 'in', ['employees', 'users']])->ids();

    $login = "document_validation_{$test_id}@example.com";
    $user = User::create([
            'login'       => $login,
            'password'    => 'abcd1234',
            'identity_id' => $employee['identity_id'],
            'groups_ids'  => $groups_ids
        ])
        ->read(['id', 'employee_id'])
        ->first();

    if(!$user || !$user['employee_id']) {
        throw new Exception('employee_user_fixture_creation_failed', EQ_ERROR_UNKNOWN);
    }

    $role_assignment_id = null;
    if($role !== null) {
        $role_assignment = RoleAssignment::create([
                'user_id'     => $user['id'],
                'employee_id' => $employee['id'],
                'role_id'     => $role['id'],
                'condo_id'    => $assignment_condo_id
            ])
            ->read(['id'])
            ->first();

        $role_assignment_id = $role_assignment['id'];
    }

    $document = Document::create([
            'name'             => "Document validation test {$test_id}",
            'document_type_id' => $document_type['id']
        ])
        ->read(['id'])
        ->first();

    // document_json is populated after creation, consistently with the invoice workflow fixture.
    Document::id($document['id'])->update([
        'document_json' => file_get_contents(EQ_BASEDIR.'/packages/fmt/tests/invoice_purchase.json')
    ]);

    $document_process = DocumentProcess::create([
            'name' => "Document validation test {$test_id}"
        ])
        ->read(['id'])
        ->first();

    /* @var \equal\orm\ObjectManager $orm */
    $orm = $providers['orm'];

    // Prepare the workflow state without triggering assignment or drafting hooks.
    $events = $orm->disableEvents();
    try {
        $orm->update(
            DocumentProcess::getType(),
            $document_process['id'],
            [
                'condo_id'         => $process_condo_id,
                'document_id'      => $document['id'],
                'document_type_id' => $document_type['id'],
                'status'           => 'completed'
            ]
        );
    }
    finally {
        $orm->enableEvents($events);
    }

    return [
        'document_id'         => $document['id'],
        'document_process_id' => $document_process['id'],
        'employee_id'         => $employee['id'],
        'identity_id'         => $employee['identity_id'],
        'login'               => $login,
        'role_assignment_id'  => $role_assignment_id,
        'user_id'             => $user['id']
    ];
};

$attemptDocumentValidation = function(array $fixture) use ($providers) {
    /** @var \equal\auth\AuthenticationManager $auth */
    $auth = $providers['auth'];

    $errors = [];
    $previous_user_id = $auth->userId();
    $auth->su($fixture['user_id']);
    try {
        DocumentProcess::id($fixture['document_process_id'])->transition('validate');
    }
    catch(Exception $e) {
        $details = @unserialize($e->getMessage());
        $errors = is_array($details) ? $details : ['exception' => $e->getMessage()];
    }
    finally {
        $auth->su($previous_user_id);
    }

    $document_process = DocumentProcess::id($fixture['document_process_id'])
        ->read(['status'])
        ->first();

    return [
        'errors'  => $errors,
        'fixture' => $fixture,
        'status'  => $document_process['status']
    ];
};

$cleanupDocumentValidation = function($result) use ($providers) {
    if(!is_array($result) || !isset($result['fixture'])) {
        return;
    }

    $fixture = $result['fixture'];

    /* @var \equal\orm\ObjectManager $orm */
    $orm = $providers['orm'];
    $orm->delete(DocumentProcess::getType(), $fixture['document_process_id'], true);
    $orm->delete(Document::getType(), $fixture['document_id'], true);
    if($fixture['role_assignment_id']) {
        $orm->delete(RoleAssignment::getType(), $fixture['role_assignment_id'], true);
    }
    $orm->delete(User::getType(), $fixture['user_id'], true);
    $orm->delete(Employee::getType(), $fixture['employee_id'], true);
    $orm->delete(Identity::getType(), $fixture['identity_id'], true);
};

$attemptInvoiceOperation = function(callable $operation): array {
    try {
        $operation();
    }
    catch(Exception $e) {
        $details = @unserialize($e->getMessage());
        return is_array($details) ? $details : ['exception' => $e->getMessage()];
    }

    return [];
};

$prepareFundingInvoice = function(string $test_id) use ($providers): array {
    $condo = Condominium::search(['registration_number', '=', '0554791203'])
        ->read(['id'])
        ->first();

    $supplier = Supplier::search(['name', '=', 'VIVAQUA'])
        ->read(['id'])
        ->first();

    if(!$condo || !$supplier) {
        throw new Exception('funding_policy_fixture_missing_business_partner', EQ_ERROR_UNKNOWN);
    }

    $suppliership = Suppliership::search([
            ['condo_id', '=', $condo['id']],
            ['supplier_id', '=', $supplier['id']]
        ])
        ->read(['id'])
        ->first();

    if(!$suppliership) {
        throw new Exception('funding_policy_fixture_missing_suppliership', EQ_ERROR_UNKNOWN);
    }

    $suppliership_bank_account = SuppliershipBankAccount::search([
            ['condo_id', '=', $condo['id']],
            ['suppliership_id', '=', $suppliership['id']]
        ])
        ->read(['id', 'bank_account_id'])
        ->first();

    $condo_bank_account = CondominiumBankAccount::search([
            ['condo_id', '=', $condo['id']],
            ['bank_account_type', '=', 'bank_current']
        ])
        ->read(['id'])
        ->first();

    $suppliership_account = Account::search([
            ['condo_id', '=', $condo['id']],
            ['suppliership_id', '=', $suppliership['id']],
            ['operation_assignment', '=', 'suppliers_supplier']
        ])
        ->read(['id'])
        ->first();

    $recording_rule_line = RecordingRuleLine::search([
            ['condo_id', '=', $condo['id']],
            ['account_id', '<>', null],
            ['apportionment_id', '<>', null]
        ])
        ->read(['account_id', 'apportionment_id'])
        ->first();

    $fiscal_period = null;
    $fiscal_periods = FiscalPeriod::search([
            ['condo_id', '=', $condo['id']],
            ['status', '<>', 'closed']
        ])
        ->read([
            'date_from',
            'date_to',
            'fiscal_year_id' => ['status']
        ]);

    foreach($fiscal_periods as $candidate) {
        if(
            $candidate['fiscal_year_id']
            && in_array($candidate['fiscal_year_id']['status'], ['preopen', 'open', 'preclosed'], true)
        ) {
            $fiscal_period = $candidate;
            break;
        }
    }

    if(
        !$suppliership_bank_account
        || !$suppliership_bank_account['bank_account_id']
        || !$condo_bank_account
        || !$suppliership_account
        || !$recording_rule_line
        || !$recording_rule_line['account_id']
        || !$recording_rule_line['apportionment_id']
        || !$fiscal_period
    ) {
        throw new Exception('funding_policy_fixture_missing_accounting_prerequisite', EQ_ERROR_UNKNOWN);
    }

    $posting_date = $fiscal_period['date_from'];
    $amount = 125.00;

    $invoice = PurchaseInvoice::create([
            'condo_id'                     => $condo['id'],
            'status'                       => 'proforma',
            'invoice_type'                 => 'invoice',
            'description'                  => "Funding policy test {$test_id}",
            'supplier_invoice_number'      => "FUNDING-{$test_id}",
            'suppliership_id'              => $suppliership['id'],
            'suppliership_bank_account_id' => $suppliership_bank_account['id'],
            'condo_bank_account_id'        => $condo_bank_account['id'],
            'payable_amount'               => $amount,
            'emission_date'                => $posting_date,
            'due_date'                     => $posting_date + (30 * 86400),
            'has_date_range'               => false,
            'date_from'                    => $posting_date,
            'date_to'                      => $posting_date,
            'has_fund_usage'               => false,
            'has_instant_reinvoice'        => false
        ])
        ->update(['posting_date' => $posting_date])
        ->read(['id'])
        ->first();

    $invoice_line = PurchaseInvoiceLine::create([
            'condo_id'              => $condo['id'],
            'invoice_id'            => $invoice['id'],
            'description'           => "Funding policy test line {$test_id}",
            'expense_account_id'    => $recording_rule_line['account_id'],
            'apportionment_id'      => $recording_rule_line['apportionment_id'],
            'is_private_expense'    => false,
            'has_instant_reinvoice' => false,
            'has_date_range'        => false,
            'date_from'             => $posting_date,
            'date_to'               => $posting_date,
            'owner_share'           => 100,
            'tenant_share'          => 0,
            'total'                 => $amount,
            'price'                 => $amount,
            'vat_rate'              => 0.0
        ])
        ->read(['id', 'price'])
        ->first();

    PurchaseInvoice::id($invoice['id'])->update(['payable_amount' => $invoice_line['price']]);

    $invoice = PurchaseInvoice::id($invoice['id'])
        ->read(['document_id', 'document_process_id'])
        ->first();

    /* @var \equal\orm\ObjectManager $orm */
    $orm = $providers['orm'];
    $events = $orm->disableEvents();
    try {
        $orm->update(
            PurchaseInvoice::getType(),
            $invoice['id'],
            [
                'document_id'         => null,
                'document_process_id' => null
            ]
        );
    }
    finally {
        $orm->enableEvents($events);
    }

    return [
        'document_id'             => $invoice['document_id'],
        'document_process_id'     => $invoice['document_process_id'],
        'invoice_id'              => $invoice['id'],
        'invoice_line_id'         => $invoice_line['id'],
        'suppliership_account_id' => $suppliership_account['id'],
        'suppliership_id'         => $suppliership['id']
    ];
};

$cleanupFundingInvoice = function($result) use ($providers) {
    if(!is_array($result) || !isset($result['fixture']['invoice_id'])) {
        return;
    }

    $invoice_id = $result['fixture']['invoice_id'];

    $funding_allocation_ids = FundingAllocation::search(['purchase_invoice_id', '=', $invoice_id])->ids();
    $funding_ids = Funding::search(['purchase_invoice_id', '=', $invoice_id])->ids();
    $accounting_entry_ids = AccountingEntry::search(['purchase_invoice_id', '=', $invoice_id])->ids();
    $accounting_entry_line_ids = empty($accounting_entry_ids)
        ? []
        : AccountingEntryLine::search(['accounting_entry_id', 'in', $accounting_entry_ids])->ids();
    $invoice_line_ids = PurchaseInvoiceLine::search(['invoice_id', '=', $invoice_id])->ids();

    /* @var \equal\orm\ObjectManager $orm */
    $orm = $providers['orm'];

    if(!empty($funding_allocation_ids)) {
        $orm->delete(FundingAllocation::getType(), $funding_allocation_ids, true);
    }
    if(!empty($funding_ids)) {
        $orm->delete(Funding::getType(), $funding_ids, true);
    }
    if(!empty($accounting_entry_line_ids)) {
        $orm->delete(AccountingEntryLine::getType(), $accounting_entry_line_ids, true);
    }
    if(!empty($accounting_entry_ids)) {
        $orm->delete(AccountingEntry::getType(), $accounting_entry_ids, true);
    }
    if(!empty($invoice_line_ids)) {
        $orm->delete(PurchaseInvoiceLine::getType(), $invoice_line_ids, true);
    }
    if($result['fixture']['document_process_id']) {
        $orm->delete(DocumentProcess::getType(), $result['fixture']['document_process_id'], true);
    }
    if($result['fixture']['document_id']) {
        $orm->delete(Document::getType(), $result['fixture']['document_id'], true);
    }
    $orm->delete(PurchaseInvoice::getType(), $invoice_id, true);
};

$tests = [

    '3101' => [
        'description' => "Validate purchase invoice import.",
        'help'        => "Convert a purchase invoice to standardized JSON and validate result against `purchase-invoice` schema.",
        'arrange'     => function () {
        },
        'act'         => function () {
            $data = file_get_contents(EQ_BASEDIR.'/packages/fmt/tests/'.'invoice_purchase.json');
            return $data;
        },
        'assert'      => function ($json_invoice) {
            $data = eQual::run('get', 'json-validate', ['json' => $json_invoice, 'schema_id' => 'urn:fmt:json-schema:finance:purchase-invoice']);
            $valid = $data['result'] ?? false;
            return $valid;
        },
        'rollback'    => function () {
        }
    ],

    '3102' => [
        'description' => "Test document processing of purchase invoice document.",
        'help'        => "Create PurchaseInvoiceImport with purchase invoice json to test the creation of the DocumentProcess.",
        'arrange'     => function () {
            $purchaseInvoiceImport = PurchaseInvoiceImport::create([
                'name' => 'Test document processing of Purchase invoice document'
            ])
                ->read(['id'])
                ->first();

            return $purchaseInvoiceImport;
        },
        'act'         => function ($purchaseInvoiceImport) {
            $data = file_get_contents(EQ_BASEDIR.'/packages/fmt/tests/'.'invoice_purchase.json');

            PurchaseInvoiceImport::id($purchaseInvoiceImport['id'])->update(['data' => $data]);

            return $purchaseInvoiceImport;
        },
        'assert'      => function ($purchaseInvoiceImport) {
            $invoiceDocument = Document::search(['name', '=', 'Test document processing of Purchase invoice document'])
                ->read(['name'])
                ->first();

            $documentProcess = DocumentProcess::search(['name', '=', 'Test document processing of Purchase invoice document'])
                ->read(['status'])
                ->first();

            return $invoiceDocument['name'] === 'Test document processing of Purchase invoice document'
                 && $documentProcess['status'] === 'created';
        },
        'rollback'    => function () use ($providers) {
            $invoiceDocument = Document::search(['name', '=', 'Test document processing of Purchase invoice document'])
                ->read(['document_process_id'])
                ->first();

            /* @var \equal\orm\ObjectManager $orm */
            $orm = $providers['orm'];

            $orm->delete(Document::getType(), $invoiceDocument['id'], true);
            $orm->delete(DocumentProcess::getType(), $invoiceDocument['document_process_id'], true);
        }
    ],

    '3103' => [
        'description' => "Test document processing of purchase invoice document.",
        'help'        => "Create PurchaseInvoiceImport with purchase invoice json to test the DocumentProcess workflow to the final integration.
            - Test PurchaseInvoice creation
            - Test RecordingRule application (water invoice)
            - Test AccountingEntry and AccountingEntryLine creation
            - Test AccountingEntry validated
            - Test Funding creation
        ",
        'arrange'     => function () {
            $condo = Condominium::search(['registration_number', '=', '0554791203'])
                ->read(['suppliers_ids'])
                ->first(true);

            $documentType = DocumentType::search(['code', '=', 'supplier_invoice'])
                ->read(['id'])
                ->first();

            $documentSubtype = DocumentSubtype::search(['code', '=', 'advance_invoice'])
                ->read(['id'])
                ->first();

            $supplierType = SupplierType::search(['code', '=', 'water'])
                ->read(['id'])
                ->first();

            $authorizedRole = Role::search(['code', '=', 'manager'])
                ->read(['id'])
                ->first();

            // Match the access groups assigned to employee user accounts.
            $authorizedGroupsIds = Group::search(['name', 'in', ['employees', 'users']])->ids();

            $authorizedEmployee = Employee::create([
                'firstname' => 'Invoice Workflow',
                'lastname'  => 'Test Validator'
            ])
                ->read(['id', 'identity_id'])
                ->first();

            $authorizedUser = User::create([
                'login'       => 'invoice_workflow_test@example.com',
                'password'    => 'abcd1234',
                'identity_id' => $authorizedEmployee['identity_id'],
                'groups_ids'  => $authorizedGroupsIds
            ])
                ->read(['id', 'employee_id'])
                ->first();

            if(!$authorizedUser || !$authorizedUser['employee_id']) {
                throw new Exception('employee_user_fixture_creation_failed', EQ_ERROR_UNKNOWN);
            }

            RoleAssignment::create([
                'user_id'     => $authorizedUser['id'],
                'employee_id' => $authorizedEmployee['id'],
                'role_id'     => $authorizedRole['id'],
                'condo_id'    => $condo['id']
            ]);

            $purchaseInvoiceImport = PurchaseInvoiceImport::create([
                'name' => 'Test document processing of Purchase invoice document'
            ])
                ->read(['id'])
                ->first();

            $pdf_invoice_data = file_get_contents(EQ_BASEDIR.'/packages/fmt/tests/'.'invoice_purchase.pdf');
            PurchaseInvoiceImport::id($purchaseInvoiceImport['id'])->update(['data' => $pdf_invoice_data]);

            // bypass extraction for this test and force "document_json" field
            $json_invoice_data = file_get_contents(EQ_BASEDIR.'/packages/fmt/tests/'.'invoice_purchase.json');
            Document::search(['name', '=', 'Test document processing of Purchase invoice document'])
                ->update(['document_json' => $json_invoice_data]);

            $invoice_data = json_decode($json_invoice_data, true);

            $supplier = Supplier::search(['name', '=', $invoice_data['supplier']['name']])
                ->read(['id', 'supplier_types_ids'])
                ->first();

            // create suppliership if it doesn't exist yet
            if(!in_array($supplier['id'], $condo['suppliers_ids'])) {
                Suppliership::create([
                    'condo_id'      => $condo['id'],
                    'supplier_id'   => $supplier['id']
                ]);
            }

            // link supplier type to supplier if not done yet
            if(!in_array($supplierType['id'], $supplier['supplier_types_ids'])) {
                Supplier::id($supplier['id'])->update(['supplier_types_ids' => [$supplierType['id']]]);
            }

            return compact('condo', 'documentType', 'documentSubtype', 'supplierType', 'purchaseInvoiceImport', 'authorizedUser');
        },
        'act'         => function ($data) use ($providers) {
            [
                'condo'                 => $condo,
                'documentType'          => $documentType,
                'documentSubtype'       => $documentSubtype,
                'supplierType'          => $supplierType,
                'purchaseInvoiceImport' => $purchaseInvoiceImport,
                'authorizedUser'        => $authorizedUser
            ]
                = $data;

            /** @var \equal\auth\AuthenticationManager $auth */
            $auth = $providers['auth'];

            $documentProcess = DocumentProcess::search(['name', '=', 'Test document processing of Purchase invoice document'])
                ->read(['id'])
                ->first();

            // set condo_id on document (will assign it)
            DocumentProcess::id($documentProcess['id'])->update([
                'condo_id'              => $condo['id'],
                // 'document_type_id'      => $documentType['id'], #memo - is automatically set from PurchaseInvoiceImport
                'document_subtype_id'   => $documentSubtype['id'],
                'supplier_type_id'      => $supplierType['id']
            ]);

            // link document process to existing entities
            DocumentProcess::id($documentProcess['id'])->do('perform_matching');

            DocumentProcess::id($documentProcess['id'])->transition('complete');

            $previous_user_id = $auth->userId();
            $auth->su($authorizedUser['id']);
            try {
                DocumentProcess::id($documentProcess['id'])->transition('validate');
            }
            finally {
                $auth->su($previous_user_id);
            }

            // create purchase invoice
            DocumentProcess::id($documentProcess['id'])->do('perform_drafting');

            // integrate purchase invoice
            DocumentProcess::id($documentProcess['id'])->transition('integrate');

            return $documentProcess['id'];
        },
        'assert'      => function ($document_process_id) {
            $documentProcess = DocumentProcess::id($document_process_id)
                ->read([
                    'status',
                    'document_invoice_id' => [
                        'invoice_number',
                        'invoice_lines_ids',
                        'funding_id' => [
                            'due_amount'
                        ],
                        'accounting_entries_ids' => [
                            'status',
                            'entry_lines_ids'
                        ]
                    ]
                ])
                ->first(true);

            return $documentProcess['status'] === 'integrated'
                && $documentProcess['document_invoice_id']['invoice_number']
                && !empty($documentProcess['document_invoice_id']['invoice_lines_ids'])
                && $documentProcess['document_invoice_id']['funding_id']
                && $documentProcess['document_invoice_id']['funding_id']['due_amount'] === -1115.00
                && !empty($documentProcess['document_invoice_id']['accounting_entries_ids'])
                && $documentProcess['document_invoice_id']['accounting_entries_ids'][0]['status'] === 'validated'
                && !empty($documentProcess['document_invoice_id']['accounting_entries_ids'][0]['entry_lines_ids']);
        },
        'rollback'    => function () use ($providers) {
            $authorizedUsers = User::search(['login', '=', 'invoice_workflow_test@example.com'])
                ->read(['identity_id']);
            $authorizedIdentityIds = [];
            foreach($authorizedUsers as $authorizedUser) {
                if($authorizedUser['identity_id']) {
                    $authorizedIdentityIds[] = $authorizedUser['identity_id'];
                }
            }

            User::search(['login', '=', 'invoice_workflow_test@example.com'])->delete(true);
            Employee::search(['lastname', '=', 'Test Validator'])->delete(true);
            Identity::ids($authorizedIdentityIds)->delete(true);

            $purchaseInvoiceDocument = Document::search(['name', '=', 'Test document processing of Purchase invoice document'])
                ->read(['document_process_id' => ['document_invoice_id' => ['invoice_lines_ids', 'funding_id', 'accounting_entries_ids' => ['entry_lines_ids']]]])
                ->first();

            $accounting_entries_ids = [];
            $accounting_entries_lines_ids = [];
            foreach($purchaseInvoiceDocument['document_process_id']['document_invoice_id']['accounting_entries_ids'] as $id => $accounting_entry) {
                $accounting_entries_ids[] = $id;
                foreach($accounting_entry['entry_lines_ids'] as $line) {
                    $accounting_entries_lines_ids[] = $line['id'];
                }
            }

            /* @var \equal\orm\ObjectManager $orm */
            $orm = $providers['orm'];

            $orm->delete(Document::getType(), $purchaseInvoiceDocument['id'], true);
            $orm->delete(DocumentProcess::getType(), $purchaseInvoiceDocument['document_process_id']['id'], true);

            $orm->delete(PurchaseInvoice::getType(), $purchaseInvoiceDocument['document_process_id']['document_invoice_id']['id'], true);
            $orm->delete(PurchaseInvoiceLine::getType(), $purchaseInvoiceDocument['document_process_id']['document_invoice_id']['invoice_lines_ids'], true);

            $orm->delete(AccountingEntry::getType(), $accounting_entries_ids, true);
            $orm->delete(AccountingEntryLine::getType(), $accounting_entries_lines_ids, true);

            $orm->delete(Funding::getType(), $purchaseInvoiceDocument['document_process_id']['document_invoice_id']['funding_id']);
        }
    ],

    '3104' => [
        'description' => "Test that DocumentProcess validate works for user without a condo_id.",
        'arrange'     => function () use ($prepareDocumentValidation) {
            return $prepareDocumentValidation('3104', 'manager', null, null);
        },
        'act'         => function ($fixture) use ($attemptDocumentValidation) {
            return $attemptDocumentValidation($fixture);
        },
        'assert'      => function ($result) {
            return $result['status'] === 'validated'
                && empty($result['errors']);
        },
        'rollback'    => function ($result) use ($cleanupDocumentValidation) {
            $cleanupDocumentValidation($result);
        }
    ],

    '3105' => [
        'description' => "Test that DocumentProcess validate works for condominium manager.",
        'arrange'     => function () use ($prepareDocumentValidation) {
            $condo_id = Condominium::search()->ids()[0] ?? null;
            if(!$condo_id) {
                throw new Exception('document_validation_fixture_missing_condominium', EQ_ERROR_UNKNOWN);
            }

            return $prepareDocumentValidation('3105', 'condo_manager', $condo_id, $condo_id);
        },
        'act'         => function ($fixture) use ($attemptDocumentValidation) {
            return $attemptDocumentValidation($fixture);
        },
        'assert'      => function ($result) {
            return $result['status'] === 'validated'
                && empty($result['errors']);
        },
        'rollback'    => function ($result) use ($cleanupDocumentValidation) {
            $cleanupDocumentValidation($result);
        }
    ],

    '3106' => [
        'description' => "Test that DocumentProcess validate rejects a manager assigned to another condominium.",
        'arrange'     => function () use ($prepareDocumentValidation) {
            $condo_ids = array_slice(Condominium::search()->ids(), 0, 2);
            if(count($condo_ids) < 2) {
                throw new Exception('document_validation_fixture_missing_condominiums', EQ_ERROR_UNKNOWN);
            }

            return $prepareDocumentValidation('3106', 'manager', $condo_ids[0], $condo_ids[1]);
        },
        'act'         => function ($fixture) use ($attemptDocumentValidation) {
            return $attemptDocumentValidation($fixture);
        },
        'assert'      => function ($result) {
            return $result['status'] === 'completed'
                && isset($result['errors']['can_validate']['not_allowed']);
        },
        'rollback'    => function ($result) use ($cleanupDocumentValidation) {
            $cleanupDocumentValidation($result);
        }
    ],

    '3107' => [
        'description' => "Test that DocumentProcess validate works for user with role `director`.",
        'arrange'     => function () use ($prepareDocumentValidation) {
            $condo_id = Condominium::search()->ids()[0] ?? null;
            if(!$condo_id) {
                throw new Exception('document_validation_fixture_missing_condominium', EQ_ERROR_UNKNOWN);
            }

            return $prepareDocumentValidation('3107', 'director', $condo_id, $condo_id);
        },
        'act'         => function ($fixture) use ($attemptDocumentValidation) {
            return $attemptDocumentValidation($fixture);
        },
        'assert'      => function ($result) {
            return $result['status'] === 'validated'
                && empty($result['errors']);
        },
        'rollback'    => function ($result) use ($cleanupDocumentValidation) {
            $cleanupDocumentValidation($result);
        }
    ],

    '3108' => [
        'description' => "Test that DocumentProcess validate works for user with role `manager`.",
        'arrange'     => function () use ($prepareDocumentValidation) {
            $condo_id = Condominium::search()->ids()[0] ?? null;
            if(!$condo_id) {
                throw new Exception('document_validation_fixture_missing_condominium', EQ_ERROR_UNKNOWN);
            }

            return $prepareDocumentValidation('3108', 'manager', $condo_id, $condo_id);
        },
        'act'         => function ($fixture) use ($attemptDocumentValidation) {
            return $attemptDocumentValidation($fixture);
        },
        'assert'      => function ($result) {
            return $result['status'] === 'validated'
                && empty($result['errors']);
        },
        'rollback'    => function ($result) use ($cleanupDocumentValidation) {
            $cleanupDocumentValidation($result);
        }
    ],

    '3109' => [
        'description' => "Test that DocumentProcess validate works for a globally assigned manager.",
        'arrange'     => function () use ($prepareDocumentValidation) {
            $condo_id = Condominium::search()->ids()[0] ?? null;
            if(!$condo_id) {
                throw new Exception('document_validation_fixture_missing_condominium', EQ_ERROR_UNKNOWN);
            }

            return $prepareDocumentValidation('3109', 'manager', $condo_id, null);
        },
        'act'         => function ($fixture) use ($attemptDocumentValidation) {
            return $attemptDocumentValidation($fixture);
        },
        'assert'      => function ($result) {
            return $result['status'] === 'validated'
                && empty($result['errors']);
        },
        'rollback'    => function ($result) use ($cleanupDocumentValidation) {
            $cleanupDocumentValidation($result);
        }
    ],

    '3110' => [
        'description' => "Test that DocumentProcess validate works for a globally assigned director.",
        'arrange'     => function () use ($prepareDocumentValidation) {
            $condo_id = Condominium::search()->ids()[0] ?? null;
            if(!$condo_id) {
                throw new Exception('document_validation_fixture_missing_condominium', EQ_ERROR_UNKNOWN);
            }

            return $prepareDocumentValidation('3110', 'director', $condo_id, null);
        },
        'act'         => function ($fixture) use ($attemptDocumentValidation) {
            return $attemptDocumentValidation($fixture);
        },
        'assert'      => function ($result) {
            return $result['status'] === 'validated'
                && empty($result['errors']);
        },
        'rollback'    => function ($result) use ($cleanupDocumentValidation) {
            $cleanupDocumentValidation($result);
        }
    ],

    '3111' => [
        'description' => "Test that DocumentProcess validate rejects an assistant assigned to the same condominium.",
        'arrange'     => function () use ($prepareDocumentValidation) {
            $condo_id = Condominium::search()->ids()[0] ?? null;
            if(!$condo_id) {
                throw new Exception('document_validation_fixture_missing_condominium', EQ_ERROR_UNKNOWN);
            }

            return $prepareDocumentValidation('3111', 'assistant', $condo_id, $condo_id);
        },
        'act'         => function ($fixture) use ($attemptDocumentValidation) {
            return $attemptDocumentValidation($fixture);
        },
        'assert'      => function ($result) {
            return $result['status'] === 'completed'
                && isset($result['errors']['can_validate']['not_allowed']);
        },
        'rollback'    => function ($result) use ($cleanupDocumentValidation) {
            $cleanupDocumentValidation($result);
        }
    ],

    '3112' => [
        'description' => "Test that DocumentProcess validate rejects a user without a role.",
        'arrange'     => function () use ($prepareDocumentValidation) {
            $condo_id = Condominium::search()->ids()[0] ?? null;
            if(!$condo_id) {
                throw new Exception('document_validation_fixture_missing_condominium', EQ_ERROR_UNKNOWN);
            }

            return $prepareDocumentValidation('3112', null, $condo_id, null);
        },
        'act'         => function ($fixture) use ($attemptDocumentValidation) {
            return $attemptDocumentValidation($fixture);
        },
        'assert'      => function ($result) {
            return $result['status'] === 'completed'
                && isset($result['errors']['can_validate']['not_allowed']);
        },
        'rollback'    => function ($result) use ($cleanupDocumentValidation) {
            $cleanupDocumentValidation($result);
        }
    ],

    '3113' => [
        'description' => 'Test that posting rejects a missing suppliership before accounting side effects.',
        'arrange'     => function () use ($prepareFundingInvoice, $providers) {
            $fixture = $prepareFundingInvoice('3113');

            /* @var \equal\orm\ObjectManager $orm */
            $orm = $providers['orm'];
            $events = $orm->disableEvents();
            try {
                $orm->update(
                    PurchaseInvoice::getType(),
                    $fixture['invoice_id'],
                    ['suppliership_id' => null]
                );
            }
            finally {
                $orm->enableEvents($events);
            }

            return $fixture;
        },
        'act'         => function ($fixture) use ($attemptInvoiceOperation) {
            $errors = $attemptInvoiceOperation(function () use ($fixture) {
                PurchaseInvoice::id($fixture['invoice_id'])->transition('post');
            });

            $invoice = PurchaseInvoice::id($fixture['invoice_id'])
                ->read(['status', 'accounting_entry_id'])
                ->first();

            return [
                'accounting_entry_count' => count(AccountingEntry::search(['purchase_invoice_id', '=', $fixture['invoice_id']])->ids()),
                'errors'                 => $errors,
                'fixture'                => $fixture,
                'funding_count'          => count(Funding::search(['purchase_invoice_id', '=', $fixture['invoice_id']])->ids()),
                'invoice'                => $invoice
            ];
        },
        'assert'      => function ($result) {
            return isset($result['errors']['can_prepare_fundings']['missing_suppliership_id'])
                && $result['invoice']['status'] === 'proforma'
                && !$result['invoice']['accounting_entry_id']
                && $result['accounting_entry_count'] === 0
                && $result['funding_count'] === 0;
        },
        'rollback'    => function ($result) use ($cleanupFundingInvoice) {
            $cleanupFundingInvoice($result);
        }
    ],

    '3114' => [
        'description' => 'Test that create_fundings rejects a purchase invoice without an accounting entry.',
        'arrange'     => function () use ($prepareFundingInvoice) {
            return $prepareFundingInvoice('3114');
        },
        'act'         => function ($fixture) use ($attemptInvoiceOperation) {
            $errors = $attemptInvoiceOperation(function () use ($fixture) {
                PurchaseInvoice::id($fixture['invoice_id'])->do('create_fundings');
            });

            return [
                'errors'        => $errors,
                'fixture'       => $fixture,
                'funding_count' => count(Funding::search(['purchase_invoice_id', '=', $fixture['invoice_id']])->ids())
            ];
        },
        'assert'      => function ($result) {
            return isset($result['errors']['can_create_fundings']['missing_accounting_entry'])
                && $result['funding_count'] === 0;
        },
        'rollback'    => function ($result) use ($cleanupFundingInvoice) {
            $cleanupFundingInvoice($result);
        }
    ],

    '3115' => [
        'description' => 'Test that create_fundings rejects an accounting entry without its supplier line.',
        'arrange'     => function () use ($prepareFundingInvoice) {
            $fixture = $prepareFundingInvoice('3115');

            PurchaseInvoice::id($fixture['invoice_id'])->do('generate_accounting_entries');

            $invoice = PurchaseInvoice::id($fixture['invoice_id'])
                ->read(['accounting_entry_id'])
                ->first();

            AccountingEntryLine::search([
                    ['accounting_entry_id', '=', $invoice['accounting_entry_id']],
                    ['account_id', '=', $fixture['suppliership_account_id']]
                ])
                ->delete(true);

            return $fixture;
        },
        'act'         => function ($fixture) use ($attemptInvoiceOperation) {
            $errors = $attemptInvoiceOperation(function () use ($fixture) {
                PurchaseInvoice::id($fixture['invoice_id'])->do('create_fundings');
            });

            return [
                'errors'        => $errors,
                'fixture'       => $fixture,
                'funding_count' => count(Funding::search(['purchase_invoice_id', '=', $fixture['invoice_id']])->ids())
            ];
        },
        'assert'      => function ($result) {
            return isset($result['errors']['can_create_fundings']['missing_suppliership_accounting_entry_line'])
                && $result['funding_count'] === 0;
        },
        'rollback'    => function ($result) use ($cleanupFundingInvoice) {
            $cleanupFundingInvoice($result);
        }
    ],

    '3116' => [
        'description' => 'Test that posting a valid purchase invoice creates its accounting entry and funding.',
        'arrange'     => function () use ($prepareFundingInvoice) {
            return $prepareFundingInvoice('3116');
        },
        'act'         => function ($fixture) use ($attemptInvoiceOperation) {
            $errors = $attemptInvoiceOperation(function () use ($fixture) {
                PurchaseInvoice::id($fixture['invoice_id'])->transition('post');
            });

            $invoice = PurchaseInvoice::id($fixture['invoice_id'])
                ->read(['status', 'accounting_entry_id', 'invoice_number'])
                ->first();

            return [
                'errors'        => $errors,
                'fixture'       => $fixture,
                'funding_count' => count(Funding::search(['purchase_invoice_id', '=', $fixture['invoice_id']])->ids()),
                'invoice'       => $invoice
            ];
        },
        'assert'      => function ($result) {
            return empty($result['errors'])
                && $result['invoice']['status'] === 'posted'
                && $result['invoice']['accounting_entry_id']
                && $result['invoice']['invoice_number']
                && $result['funding_count'] === 1;
        },
        'rollback'    => function ($result) use ($cleanupFundingInvoice) {
            $cleanupFundingInvoice($result);
        }
    ],

    '3117' => [
        'description' => 'Test that repeated create_fundings calls do not duplicate the purchase invoice funding.',
        'arrange'     => function () use ($prepareFundingInvoice) {
            $fixture = $prepareFundingInvoice('3117');
            PurchaseInvoice::id($fixture['invoice_id'])->do('generate_accounting_entries');

            return $fixture;
        },
        'act'         => function ($fixture) use ($attemptInvoiceOperation) {
            $first_errors = $attemptInvoiceOperation(function () use ($fixture) {
                PurchaseInvoice::id($fixture['invoice_id'])->do('create_fundings');
            });
            $first_count = count(Funding::search(['purchase_invoice_id', '=', $fixture['invoice_id']])->ids());

            $second_errors = $attemptInvoiceOperation(function () use ($fixture) {
                PurchaseInvoice::id($fixture['invoice_id'])->do('create_fundings');
            });
            $second_count = count(Funding::search(['purchase_invoice_id', '=', $fixture['invoice_id']])->ids());

            return [
                'first_count'   => $first_count,
                'first_errors'  => $first_errors,
                'fixture'       => $fixture,
                'second_count'  => $second_count,
                'second_errors' => $second_errors
            ];
        },
        'assert'      => function ($result) {
            return empty($result['first_errors'])
                && empty($result['second_errors'])
                && $result['first_count'] === 1
                && $result['second_count'] === 1;
        },
        'rollback'    => function ($result) use ($cleanupFundingInvoice) {
            $cleanupFundingInvoice($result);
        }
    ]
];

