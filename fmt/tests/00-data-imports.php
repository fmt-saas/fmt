<?php

use documents\Document;
use documents\navigation\Node;
use finance\accounting\Account;
use finance\accounting\AccountChart;
use finance\accounting\ClosingBalance;
use finance\accounting\CurrentBalance;
use finance\accounting\FiscalPeriod;
use finance\accounting\FiscalYear;
use finance\accounting\Journal;
use finance\accounting\OpeningBalance;
use finance\bank\Bank;
use finance\bank\BankAccount;
use finance\bank\OwnershipBankAccount;
use finance\bank\SuppliershipBankAccount;
use hr\employee\Employee;
use fmt\import\DataImport;
use hr\role\RoleAssignment;
use identity\Identity;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use purchase\supplier\Supplier;
use purchase\supplier\Suppliership;
use realestate\finance\accounting\CondoFund;
use realestate\ownership\Owner;
use realestate\ownership\Ownership;
use realestate\ownership\OwnershipCommunicationPreference;
use realestate\property\Apportionment;
use realestate\property\Condominium;
use realestate\property\PropertyEntrance;
use realestate\property\PropertyLot;
use realestate\property\PropertyLotApportionmentShare;
use realestate\property\PropertyLotOwnership;
use realestate\property\Tenant;

/**
 * @var \equal\orm\ObjectManager $orm
 */
['orm' => $orm] = eQual::inject(['orm']);

$checkItems = function($expected_items, $items) {
    if(count($items) !== count($expected_items)) {
        // condominium entrance not created
        return false;
    }
    foreach($expected_items as $index => $expected_item) {
        $item = $items[$index];
        foreach(array_keys($expected_item) as $field) {
            if($expected_item[$field] != $item[$field]) {
                // item value not expected
                return false;
            }
        }
    }

    return true;
};

$prepareCondominiumImport = function() {
    $managerEmployee = Employee::create([
            'firstname' => 'Manager',
            'lastname'  => 'Condominium Import Test'
        ])
        ->read(['id'])
        ->first();

    $accountantEmployee = Employee::create([
            'firstname' => 'Accountant',
            'lastname'  => 'Condominium Import Test'
        ])
        ->read(['id'])
        ->first();

    $supplier = Supplier::search(['registration_number', '=', 'TEST-DULIEU'])
        ->read(['id'])
        ->first();

    if(!$supplier) {
        throw new Exception('missing_test_supplier');
    }

    $spreadsheet = IOFactory::load(EQ_BASEDIR . '/packages/fmt/tests/condominium_import.xlsx');
    $condominiumWorksheet = $spreadsheet->getSheetByName('Condominium');
    $suppliershipsWorksheet = $spreadsheet->getSheetByName('Supplierships');
    if(!$condominiumWorksheet || !$suppliershipsWorksheet) {
        throw new Exception('missing_condominium_import_worksheet', EQ_ERROR_UNKNOWN);
    }

    $condominiumWorksheet->setCellValue('L2', $managerEmployee['id']);
    $condominiumWorksheet->setCellValue('M2', $accountantEmployee['id']);
    $suppliershipsWorksheet->setCellValue('A2', $supplier['id']);

    $tmpFile = tempnam(sys_get_temp_dir(), 'condominium_import_test_');
    if($tmpFile === false) {
        throw new Exception('unable_to_create_temporary_import_file', EQ_ERROR_UNKNOWN);
    }

    try {
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tmpFile);
        return file_get_contents($tmpFile);
    }
    finally {
        $spreadsheet->disconnectWorksheets();
        unlink($tmpFile);
    }
};

$cleanupCondominiumImportEmployees = function() {
    $employees = Employee::search(['lastname', '=', 'Condominium Import Test'])->read(['identity_id']);
    $identityIds = [];
    foreach($employees as $employee) {
        if($employee['identity_id']) {
            $identityIds[] = $employee['identity_id'];
        }
    }

    Employee::search(['lastname', '=', 'Condominium Import Test'])->delete(true);
    foreach($identityIds as $identityId) {
        Identity::id($identityId)->delete(true);
    }
};

$prepareOwnershipImport = function(array $overrides = []) {
    $headers = [
        'condo_code', 'type', 'lastname', 'firstname', 'title', 'street',
        'zip', 'city', 'country', 'lang', 'phone_1', 'phone_2', 'mobile_1',
        'email_1', 'email_2', 'iban_1', 'iban_2', 'iban_3', 'date_of_birth',
        'citizen_identification', 'vat_number', 'registration_number',
        'shares_full_property', 'shares_bare_property', 'shares_usufruct',
        'shares_total', 'is_representative_owner'
    ];

    $values = array_replace([
        'condo_code'             => 'IMPORT-OWNERSHIP-TEST',
        'type'                   => 'CO',
        'lastname'               => 'Ownership Import Test',
        'firstname'              => null,
        'title'                  => null,
        'street'                 => 'Test street 1',
        'zip'                    => 1000,
        'city'                   => 'Brussels',
        'country'                => 'BE',
        'lang'                   => 'en',
        'phone_1'                => null,
        'phone_2'                => null,
        'mobile_1'               => null,
        'email_1'                => 'ownership-import@example.test',
        'email_2'                => null,
        'iban_1'                 => null,
        'iban_2'                 => null,
        'iban_3'                 => null,
        'date_of_birth'          => null,
        'citizen_identification' => null,
        'vat_number'             => null,
        'registration_number'    => '0999999999',
        'shares_full_property'   => 1.0,
        'shares_bare_property'   => 0.0,
        'shares_usufruct'        => 0.0,
        'shares_total'           => 1.0,
        'is_representative_owner' => 1
    ], $overrides);

    $row = array_map(
        static fn($header) => $values[$header] ?? null,
        $headers
    );

    $spreadsheet = new Spreadsheet();
    $worksheet = $spreadsheet->getActiveSheet();
    $worksheet->setTitle('ownerships');
    $worksheet->fromArray([$headers, $row], '__NULL__', 'A1');

    $tmpFile = tempnam(sys_get_temp_dir(), 'ownership_import_test_');
    if($tmpFile === false) {
        throw new Exception('unable_to_create_temporary_import_file', EQ_ERROR_UNKNOWN);
    }

    try {
        IOFactory::createWriter($spreadsheet, 'Xlsx')->save($tmpFile);
        return file_get_contents($tmpFile);
    }
    finally {
        $spreadsheet->disconnectWorksheets();
        unlink($tmpFile);
    }
};

$cleanupOwnershipImport = function(string $import_name) use($orm) {
    DataImport::search(['name', '=', $import_name])->delete(true);
    Document::search(['name', '=', $import_name])->delete(true);

    $condominium = Condominium::search(['code', '=', 'IMPORT-OWNERSHIP-TEST'])
        ->read(['id'])
        ->first();

    if($condominium) {
        $owner_ids = Owner::search(['condo_id', '=', $condominium['id']])->ids();
        $ownership_ids = Ownership::search(['condo_id', '=', $condominium['id']])->ids();

        $orm->delete(Owner::getType(), $owner_ids, true);
        $orm->delete(Ownership::getType(), $ownership_ids, true);
        Condominium::id($condominium['id'])->delete(true);
    }

    Identity::search(['registration_number', '=', '0999999999'])->delete(true);
};

$cleanupOwnershipFixtureImport = function() use($orm) {
    DataImport::search(['name', '=', 'Ownership fixture import test'])->delete(true);
    Document::search(['name', '=', 'Ownership fixture import test'])->delete(true);

    $identity = Identity::search(['email', '=', 'john.doe@example.com'])
        ->read(['id'])
        ->first();
    if(!$identity) {
        return;
    }

    $owners = Owner::search(['identity_id', '=', $identity['id']])
        ->read(['ownership_id']);
    $ownership_ids = [];
    foreach($owners as $owner) {
        if($owner['ownership_id']) {
            $ownership_ids[] = $owner['ownership_id'];
        }
    }
    $ownership_ids = array_values(array_unique($ownership_ids));

    $orm->delete(Owner::getType(), $owners->ids(), true);
    if(count($ownership_ids)) {
        OwnershipBankAccount::search(['ownership_id', 'in', $ownership_ids])->delete(true);
        $orm->delete(Ownership::getType(), $ownership_ids, true);
    }

    $bank_account_ids = BankAccount::search(['owner_identity_id', '=', $identity['id']])->ids();
    $orm->delete(BankAccount::getType(), $bank_account_ids, true);
    Identity::id($identity['id'])->delete(true);
};

$cleanupTenantFixtureImport = function() use($orm) {
    DataImport::search(['name', '=', 'Tenant fixture import test'])->delete(true);
    Document::search(['name', '=', 'Tenant fixture import test'])->delete(true);

    $identity = Identity::search(['email', '=', 'john.fitzpatrick@example.com'])
        ->read(['id'])
        ->first();
    if(!$identity) {
        return;
    }

    Tenant::search(['identity_id', '=', $identity['id']])->delete(true);
    $bank_account_ids = BankAccount::search(['owner_identity_id', '=', $identity['id']])->ids();
    $orm->delete(BankAccount::getType(), $bank_account_ids, true);
    Identity::id($identity['id'])->delete(true);
};

$tests = [
    // SUPPLIERS IMPORT
    '0101' => [
        'description'       => "Tests that check data import works for suppliers_import.",
        'help'              => "
            Creates a document and a data import for suppliers with suppliers_import.xls file.
            Triggers action fmt_import_DataImport_check on data import.
            Assert that the check was successful.
            Removes the created data import and document.
        ",
        'return'            => ['boolean'],
        'arrange'           => function() {
            $data = file_get_contents(EQ_BASEDIR . '/packages/fmt/tests/' . 'suppliers_import.xlsx');

            $document = Document::create([
                    'name' => 'Suppliers import test 1'
                ])
                ->update(['data' => $data])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'          => 'Suppliers import test 1',
                    'document_id'   => $document['id'],
                    'import_type'   => 'suppliers_import'
                ])
                ->read(['id'])
                ->first();
        },
        'act'               => function($data_import) {
            return eQual::run('do', 'fmt_import_DataImport_check', ['id' => $data_import['id']])['result'];
        },
        'assert'            => function($check_results) {
            return $check_results['errors'] === 0;
        },
        'rollback'          => function() {
            DataImport::search(['name', '=', 'Suppliers import test 1'])->delete(true);
            Document::search(['name', '=', 'Suppliers import test 1'])->delete(true);
        }
    ],
    '0102' => [
        'description'       => "Tests that import data import works for suppliers_import.",
        'help'              => "
            Creates a document and a data import for suppliers with suppliers_import.xls file.
            Triggers action fmt_import_DataImport_import on data import.
            Assert that the suppliers were successful imported.
            Removes the created data import, document, identities and suppliers.
        ",
        'return'            => ['boolean'],
        'arrange'           => function() {
            $data = file_get_contents(EQ_BASEDIR . '/packages/fmt/tests/' . 'suppliers_import.xlsx');

            $document = Document::create([
                    'name' => 'Suppliers import test 2'
                ])
                ->update(['data' => $data])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'          => 'Suppliers import test 2',
                    'document_id'   => $document['id'],
                    'import_type'   => 'suppliers_import'
                ])
                ->update(['status' => 'ready'])
                ->read(['id'])
                ->first();
        },
        'act'               => function($data_import) {
            eQual::run('do', 'fmt_import_DataImport_import', ['id' => $data_import['id']]);
        },
        'assert'            => function() {
            $suppliers_ids = Supplier::search(['registration_number', 'in', ['0743926184', '0618459037', '0581742962', '0937604158', '0826091475']])->ids();
            $identities_ids = Identity::search(['registration_number', 'in', ['0743926184', '0618459037', '0581742962', '0937604158', '0826091475']])->ids();

            return count($suppliers_ids) === 5 && count($identities_ids) === 5;
        },
        'rollback'          => function() {
            DataImport::search(['name', '=', 'Suppliers import test 2'])->delete(true);
            Document::search(['name', '=', 'Suppliers import test 2'])->delete(true);

            Supplier::search(['registration_number', 'in', ['0743926184', '0618459037', '0581742962', '0937604158', '0826091475']])->delete(true);
            Identity::search(['registration_number', 'in', ['0743926184', '0618459037', '0581742962', '0937604158', '0826091475']])->delete(true);
        }
    ],
    // BANKS IMPORT
    '0201' => [
        'description'       => "Tests that check data import works for banks_import.",
        'help'              => "
            Creates a document and a data import for banks with banks_import.xls file.
            Triggers action fmt_import_DataImport_check on data import.
            Assert that the check was successful.
            Removes the created data import and document.
        ",
        'return'            => ['boolean'],
        'arrange'           => function() {
            $data = file_get_contents(EQ_BASEDIR . '/packages/fmt/tests/' . 'banks_import.xlsx');

            $document = Document::create([
                    'name' => 'Banks import test 1'
                ])
                ->update(['data' => $data])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'          => 'Banks import test 1',
                    'document_id'   => $document['id'],
                    'import_type'   => 'banks_import'
                ])
                ->read(['id'])
                ->first();
        },
        'act'               => function($data_import) {
            return eQual::run('do', 'fmt_import_DataImport_check', ['id' => $data_import['id']])['result'];
        },
        'assert'            => function($check_results) {
            return $check_results['errors'] === 0;
        },
        'rollback'          => function() {
            DataImport::search(['name', '=', 'Banks import test 1'])->delete(true);
            Document::search(['name', '=', 'Banks import test 1'])->delete(true);
        }
    ],
    '0202' => [
        'description'       => "Tests that import data import works for banks_import.",
        'help'              => "
            Creates a document and a data import for banks with banks_import.xls file.
            Triggers action fmt_import_DataImport_import on data import.
            Assert that the banks were successful imported.
            Removes the created data import, document, identities and banks.
        ",
        'return'            => ['boolean'],
        'arrange'           => function() {
            $data = file_get_contents(EQ_BASEDIR . '/packages/fmt/tests/' . 'banks_import.xlsx');

            $document = Document::create([
                    'name' => 'Banks import test 2'
                ])
                ->update(['data' => $data])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'          => 'Banks import test 2',
                    'document_id'   => $document['id'],
                    'import_type'   => 'banks_import'
                ])
                ->update(['status' => 'ready'])
                ->read(['id'])
                ->first();
        },
        'act'               => function($data_import) {
            eQual::run('do', 'fmt_import_DataImport_import', ['id' => $data_import['id']]);
        },
        'assert'            => function() {
            $banks_ids = Bank::search(['registration_number', 'in', ['0869211432', '0443859893', '0446220001', '0454506981', '0153596651']])->ids();
            $identities_ids = Identity::search(['registration_number', 'in', ['0869211432', '0443859893', '0446220001', '0454506981', '0153596651']])->ids();

            return count($banks_ids) === 5 && count($identities_ids) === 5;
        },
        'rollback'          => function() {
            DataImport::search(['name', '=', 'Banks import test 2'])->delete(true);
            Document::search(['name', '=', 'Banks import test 2'])->delete(true);

            Bank::search(['registration_number', 'in', ['0869211432', '0443859893', '0446220001', '0454506981', '0153596651']])->delete(true);
            Identity::search(['registration_number', 'in', ['0869211432', '0443859893', '0446220001', '0454506981', '0153596651']])->delete(true);
        }
    ],
    // CONDOMINIUM IMPORT
    '0301' => [
        'description'       => "Tests that check data import works for condominium_import.",
        'help'              => "
            Creates a document and a data import for condominium with condominium_import.xls file.
            Triggers action fmt_import_DataImport_check on data import.
            Assert that the check was successful.
            Removes the created data import and document.
        ",
        'return'            => ['boolean'],
        'arrange'           => function() use($prepareCondominiumImport) {
            $data = $prepareCondominiumImport();

            $document = Document::create([
                    'name' => 'Condominium import test 1'
                ])
                ->update(['data' => $data])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'          => 'Condominium import test 1',
                    'document_id'   => $document['id'],
                    'import_type'   => 'condominium_import'
                ])
                ->read(['id'])
                ->first();
        },
        'act'               => function($data_import) {
            return eQual::run('do', 'fmt_import_DataImport_check', ['id' => $data_import['id']])['result'];
        },
        'assert'            => function($check_results) {
            return $check_results['errors'] === 0;
        },
        'rollback'          => function() use($cleanupCondominiumImportEmployees) {
            DataImport::search(['name', '=', 'Condominium import test 1'])->delete(true);
            Document::search(['name', '=', 'Condominium import test 1'])->delete(true);
            $cleanupCondominiumImportEmployees();
        }
    ],
    '0302' => [
        'description'       => "Tests that import data import works for condominium_import.",
        'help'              => "
            Creates a document and a data import for condominium with condominium_import.xls file.
            Triggers action fmt_import_DataImport_import on data import.
            Assert that the banks were successful imported.
            Removes the created data import, document, identities and condominium.
        ",
        'return'            => ['boolean'],
        'arrange'           => function() use($prepareCondominiumImport) {
            $data = $prepareCondominiumImport();

            $document = Document::create([
                'name' => 'Condominium import test 2'
            ])
                ->update(['data' => $data])
                ->read(['id'])
                ->first();

            return DataImport::create([
                'name'          => 'Condominium import test 2',
                'document_id'   => $document['id'],
                'import_type'   => 'condominium_import'
            ])
                ->update(['status' => 'ready'])
                ->read(['id'])
                ->first();
        },
        'act'               => function($data_import) {
            eQual::run('do', 'fmt_import_DataImport_import', ['id' => $data_import['id']]);
        },
        'assert'            => function() use($checkItems) {
            $condominium_code = str_pad('17', 6, '0', STR_PAD_LEFT);

            $condominium = Condominium::search(['code', '=', $condominium_code])
                ->read([
                    'code',
                    'legal_name',
                    'managing_agent_id',
                    'cadastral_number',
                    'fiscal_year_start',
                    'fiscal_year_end',
                    'fiscal_period_frequency',
                    'expense_management_mode',
                    'role_assignments_ids',
                    'identity_id'               => ['type_id', 'type', 'legal_name', 'nationality', 'has_vat', 'vat_number', 'registration_number', 'lang_id', 'address_street', 'address_zip', 'address_city', 'address_country'],
                    'bank_accounts_ids'         => ['description', 'bank_account_iban', 'bank_account_type'],
                    'ownerships_ids'            => ['owners_ids', 'ownership_type'],
                    'property_entrances_ids'    => ['name', 'address_street', 'address_city', 'address_zip', 'address_country'],
                    'property_lots_ids'         => ['property_lot_ref'],
                    'apportionments_ids'        => ['description', 'total_shares']
                ])
                ->first(true);

            $expected_condominiums = [
                [
                    'code'                      => '000017',
                    'legal_name'                => 'ACP BRINDISI',
                    'managing_agent_id'         => 1,
                    'cadastral_number'          => '21392B0083/00E002',
                    'fiscal_year_start'         => strtotime('2022-07-01'),
                    'fiscal_year_end'           => strtotime('2023-06-30'),
                    'fiscal_period_frequency'   => 'A',
                    'expense_management_mode'   => 'provisions'
                ]
            ];
            if(!$checkItems($expected_condominiums, [$condominium])) {
                // condominium not created
                return false;
            }

            $expected_identities = [
                [
                    'type_id'               => 3,
                    'type'                  => 'CO',
                    'legal_name'            => 'ACP BRINDISI',
                    'nationality'           => 'BE',
                    'has_vat'               => false,
                    'vat_number'            => null,
                    'registration_number'   => '0848605092',
                    'lang_id'               => 2,
                    'address_street'        => 'Avenue Van Overbeke, 56',
                    'address_zip'           => 1083,
                    'address_city'          => 'Ganshoren',
                    'address_country'       => 'BE'
                ]
            ];
            if(!$checkItems($expected_identities, [$condominium['identity_id']])) {
                // condominium identity not created
                return false;
            }

            if(count($condominium['role_assignments_ids']) !== 2) {
                // condominium roles not assigned
                return false;
            }

            $expected_bank_accounts = [
                ['description' => 'Compte courant Belfius', 'bank_account_iban' => 'BE95068892422558', 'bank_account_type' => 'bank_current'],
                ['description' => 'Compte épargne Belfius', 'bank_account_iban' => 'BE97088251565249', 'bank_account_type' => 'bank_savings']
            ];
            if(!$checkItems($expected_bank_accounts, $condominium['bank_accounts_ids'])) {
                // condominium roles not assigned
                return false;
            }

            $owners_identities_ids = Identity::search(['email', 'in', ['johanna.huge@outlook.com', 'cindylinskens@hotmail.com', 'shqiprim-mehmeti96@outlook.com', 'van_hauwe_monique@hotmail.com', 'yvette_van_hauwe@yahoo.com']])->ids();
            if(count($owners_identities_ids) !== 5) {
                // owners identities not created
                return false;
            }

            if(count($condominium['ownerships_ids']) !== 4) {
                // condominium ownerships not assigned
                return false;
            }

            foreach($condominium['ownerships_ids'] as $ownership) {
                if(count($ownership['owners_ids']) !== 1) {
                    // condominium ownerships owner not assigned
                    return false;
                }
            }

            foreach($condominium['ownerships_ids'] as $ownership) {
                if($ownership['ownership_type'] !== 'unique') {
                    // condominium ownerships ownership_type not equal to joint
                    return false;
                }
            }

            $expected_entrances = [
                [
                    'name'              => 'ACP BRINDISI',
                    'address_street'    => 'Avenue Van Overbeke, 56',
                    'address_city'      => 'Ganshoren',
                    'address_zip'       => '1083',
                    'address_country'   => 'BE'
                ]
            ];
            if(!$checkItems($expected_entrances, $condominium['property_entrances_ids'])) {
                // entrance not as expected
                return false;
            }

            $expected_property_lots = [
                ['property_lot_ref' => 'A1'],
                ['property_lot_ref' => 'A2'],
                ['property_lot_ref' => 'B1'],
                ['property_lot_ref' => 'B2'],
                ['property_lot_ref' => 'C'],
                ['property_lot_ref' => 'GAR1-2'],
                ['property_lot_ref' => 'GAR3'],
                ['property_lot_ref' => 'GAR4'],
                ['property_lot_ref' => 'GAR5-6'],
                ['property_lot_ref' => 'Cave 1A'],
                ['property_lot_ref' => 'Cave 2A'],
                ['property_lot_ref' => 'Cave 1B'],
                ['property_lot_ref' => 'Cave 2B'],
                ['property_lot_ref' => 'Cave C']
            ];
            if(!$checkItems($expected_property_lots, $condominium['property_lots_ids'])) {
                // lots not as expected
                return false;
            }

            $property_lot_ownerships = PropertyLotOwnership::search(['condo_id', '=', $condominium['id']])
                ->read(['id'])
                ->get(true);
            $expected_property_lot_ownerships = array_fill(0, 14, []);
            if(!$checkItems($expected_property_lot_ownerships, $property_lot_ownerships)) {
                // lot ownerships not as expected
                return false;
            }

            // 'Madame HUGE Johanna' not created because no ownership history
            $ownerships_address_recipient = ['Monsieur LINSKENS Cindy', 'Monsieur MEHMETI Sciprim', 'Madame VAN HAUWE Monique', 'Madame VAN HAUWE Yvette'];
            $com_pref_ownerships_ids = Ownership::search(['address_recipient', 'in', $ownerships_address_recipient])->ids();
            if(count($com_pref_ownerships_ids) !== count($ownerships_address_recipient)) {
                // communication preferences ownerships not as expected
                return false;
            }

            $communication_preferences = OwnershipCommunicationPreference::search([
                    ['condo_id', '=', $condominium['id']],
                    ['ownership_id', 'in', $com_pref_ownerships_ids]
                ])
                ->read(['id'])
                ->get(true);
            $preferences = ['general_assembly_call', 'general_assembly_minutes', 'expense_statement', 'fund_request', 'technical_communication'];
            $expected_communication_preferences = array_fill(0, count($preferences) * count($ownerships_address_recipient), []);
            if(!$checkItems($expected_communication_preferences, $communication_preferences)) {
                // lot communication preferences not as expected
                return false;
            }

            $expected_apportionments = [
                ['description' => 'Acte de base', 'total_shares' => 1000],
                ['description' => 'Charges communes', 'total_shares' => 1000]
            ];
            if(!$checkItems($expected_apportionments, $condominium['apportionments_ids'])) {
                // apportionments not as expected
                return false;
            }

            $apportionment_shares = PropertyLotApportionmentShare::search(['condo_id', '=', $condominium['id']])
                ->read(['property_lot_shares'])
                ->get(true);
            $expected_apportionment_shares = [
                ['property_lot_shares' => 163],
                ['property_lot_shares' => 163],
                ['property_lot_shares' => 124],
                ['property_lot_shares' => 124],
                ['property_lot_shares' => 263],
                ['property_lot_shares' => 64],
                ['property_lot_shares' => 16],
                ['property_lot_shares' => 19],
                ['property_lot_shares' => 64],
                ['property_lot_shares' => 163],
                ['property_lot_shares' => 163],
                ['property_lot_shares' => 124],
                ['property_lot_shares' => 124],
                ['property_lot_shares' => 263],
                ['property_lot_shares' => 64],
                ['property_lot_shares' => 16],
                ['property_lot_shares' => 19],
                ['property_lot_shares' => 64]
            ];
            if(!$checkItems($expected_apportionment_shares, $apportionment_shares)) {
                // apportionment shares not as expected
                return false;
            }

            $supplierships = Suppliership::search([
                ['condo_id', '=', $condominium['id']],
                ['supplier_id', '<>', 1]
            ])
                ->read(['id'])
                ->get(true);
            $expected_supplierships = array_fill(0, 1, []);
            if(!$checkItems($expected_supplierships, $supplierships)) {
                // supplierships not as expected
                return false;
            }

            return true;
        },
        'rollback'          => function() use($orm, $cleanupCondominiumImportEmployees) {
            DataImport::search(['name', '=', 'Condominium import test 2'])->delete(true);
            Document::search(['name', '=', 'Condominium import test 2'])->delete(true);

            $condominium_code = str_pad('17', 6, '0', STR_PAD_LEFT);
            $condominium = Condominium::search(['code', '=', $condominium_code])
                ->read(['identity_id'])
                ->first();

            // condominium and its identity
            $orm->delete(Condominium::getType(), $condominium['id'], true);
            $orm->delete(Identity::getType(), $condominium['identity_id'], true);

            // owners identities
            $identities_ids = Identity::search(['email', 'in', ['johanna.huge@outlook.com', 'cindylinskens@hotmail.com', 'shqiprim-mehmeti96@outlook.com', 'van_hauwe_monique@hotmail.com', 'yvette_van_hauwe@yahoo.com']])->ids();
            $orm->delete(Identity::getType(), $identities_ids, true);

            // other related items
            $types = [
                RoleAssignment::getType(),
                BankAccount::getType(),
                Ownership::getType(),
                Owner::getType(),
                PropertyEntrance::getType(),
                PropertyLot::getType(),
                PropertyLotOwnership::getType(),
                OwnershipCommunicationPreference::getType(),
                Apportionment::getType(),
                PropertyLotApportionmentShare::getType(),
                Suppliership::getType(),
                CondoFund::getType(),
                Node::getType(),
                Account::getType(),
                AccountChart::getType(),
                OpeningBalance::getType(),
                ClosingBalance::getType(),
                FiscalPeriod::getType(),
                FiscalYear::getType(),
                Journal::getType(),
                OwnershipBankAccount::getType(),
                SuppliershipBankAccount::getType()
            ];
            foreach($types as $type) {
                $items_ids = $type::search(['condo_id', '=', $condominium['id']])->ids();
                $orm->delete($type, $items_ids, true);
            }

            $cleanupCondominiumImportEmployees();
        }
    ],
    '0303' => [
        'description'       => "Tests that condominium import check rejects invalid column headers.",
        'help'              => "
            Removes the shares_total column from the Ownerships sheet.
            Triggers action fmt_import_DataImport_check on the malformed data import.
            Asserts that the check reports the invalid headers and marks the import as failing.
            Removes the created data import and document.
        ",
        'return'            => ['boolean'],
        'arrange'           => function() {
            $spreadsheet = IOFactory::load(EQ_BASEDIR . '/packages/fmt/tests/condominium_import.xlsx');
            $worksheet = $spreadsheet->getSheetByName('Ownerships');
            if(!$worksheet) {
                throw new Exception('missing_ownerships_worksheet', EQ_ERROR_UNKNOWN);
            }

            $worksheet->removeColumn('F');

            $tmpFile = tempnam(sys_get_temp_dir(), 'condominium_import_headers_test_');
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

            $document = Document::create([
                    'name' => 'Condominium import invalid headers test'
                ])
                ->update(['data' => $data])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'          => 'Condominium import invalid headers test',
                    'document_id'   => $document['id'],
                    'import_type'   => 'condominium_import'
                ])
                ->read(['id'])
                ->first();
        },
        'act'               => function($data_import) {
            return eQual::run('do', 'fmt_import_DataImport_check', ['id' => $data_import['id']])['result'];
        },
        'assert'            => function($check_results) {
            $data_import = DataImport::search(['name', '=', 'Condominium import invalid headers test'])
                ->read(['status'])
                ->first();

            return $check_results['errors'] === 1
                && $check_results['logs'] === [
                    "ERR - invalid column headers in `Ownerships` sheet at column `F`: expected `shares_total`."
                ]
                && $data_import
                && $data_import['status'] === 'failing';
        },
        'rollback'          => function() {
            DataImport::search(['name', '=', 'Condominium import invalid headers test'])->delete(true);
            Document::search(['name', '=', 'Condominium import invalid headers test'])->delete(true);
        }
    ],
    '0401' => [
        'description' => "Tests ownership import target type validation and normalization.",
        'help' => "
            Creates an ownership import containing integral XLSX numeric values.
            Checks that target integer values are normalized before ORM compatibility validation.
            Removes the created data import, document and condominium.
        ",
        'return' => ['boolean'],
        'arrange' => function() use($prepareOwnershipImport, $cleanupOwnershipImport) {
            $cleanupOwnershipImport('Ownership import validation test');

            Condominium::create(['code' => 'IMPORT-OWNERSHIP-TEST']);
            $document = Document::create(['name' => 'Ownership import validation test'])
                ->update(['data' => $prepareOwnershipImport()])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'        => 'Ownership import validation test',
                    'document_id' => $document['id'],
                    'import_type' => 'ownership_import'
                ])
                ->read(['id'])
                ->first();
        },
        'act' => function($data_import) {
            $check_result = eQual::run(
                'do',
                'fmt_import_DataImport_check',
                ['id' => $data_import['id']]
            )['result'];
            $parsed = eQual::run(
                'get',
                'fmt_import_DataImport_parse',
                ['id' => $data_import['id']]
            );

            return [
                'check' => $check_result,
                'types' => [
                    'shares_full_property' => gettype(current($parsed)[0]['shares_full_property']),
                    'shares_bare_property' => gettype(current($parsed)[0]['shares_bare_property']),
                    'shares_usufruct'      => gettype(current($parsed)[0]['shares_usufruct']),
                    'shares_total'         => gettype(current($parsed)[0]['shares_total']),
                    'zip'                  => gettype(current($parsed)[0]['zip'])
                ]
            ];
        },
        'assert' => function($result) {
            return $result['check']['errors'] === 0
                && $result['types']['shares_full_property'] === 'integer'
                && $result['types']['shares_bare_property'] === 'integer'
                && $result['types']['shares_usufruct'] === 'integer'
                && $result['types']['shares_total'] === 'integer'
                && $result['types']['zip'] === 'string';
        },
        'rollback' => function() use($cleanupOwnershipImport) {
            $cleanupOwnershipImport('Ownership import validation test');
        }
    ],
    '0402' => [
        'description' => "Tests ownership import processing after handler extraction.",
        'help' => "
            Imports one ownership and owner through the public controller.
            Checks the persisted integer share values and imported status.
            Removes all created records.
        ",
        'return' => ['boolean'],
        'arrange' => function() use($prepareOwnershipImport, $cleanupOwnershipImport) {
            $cleanupOwnershipImport('Ownership import processing test');

            Condominium::create(['code' => 'IMPORT-OWNERSHIP-TEST']);
            $document = Document::create(['name' => 'Ownership import processing test'])
                ->update(['data' => $prepareOwnershipImport()])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'        => 'Ownership import processing test',
                    'document_id' => $document['id'],
                    'import_type' => 'ownership_import'
                ])
                ->update(['status' => 'ready'])
                ->read(['id'])
                ->first();
        },
        'act' => function($data_import) {
            eQual::run('do', 'fmt_import_DataImport_import', ['id' => $data_import['id']]);

            $data_import = DataImport::search(['name', '=', 'Ownership import processing test'])
                ->read(['status', 'ownership_id', 'logs'])
                ->first();

            if(!$data_import || $data_import['status'] !== 'imported' || !$data_import['ownership_id']) {
                return [
                    'data_import' => $data_import ? [
                        'status'       => $data_import['status'],
                        'ownership_id' => $data_import['ownership_id'],
                        'logs'         => $data_import['logs']
                    ] : null
                ];
            }

            $ownership = Ownership::id($data_import['ownership_id'])
                ->read(['shares_total', 'owners_ids' => [
                    'shares_full_property',
                    'shares_bare_property',
                    'shares_usufruct'
                ]])
                ->first();

            if(!$ownership || $ownership['owners_ids']->count() !== 1) {
                return [
                    'data_import' => [
                        'status'       => $data_import['status'],
                        'ownership_id' => $data_import['ownership_id'],
                        'logs'         => $data_import['logs']
                    ],
                    'ownership' => $ownership ? [
                        'shares_total' => $ownership['shares_total'],
                        'owner_count'  => $ownership['owners_ids']->count()
                    ] : null
                ];
            }

            $owner = $ownership['owners_ids']->first();

            return [
                'data_import' => [
                    'status'       => $data_import['status'],
                    'ownership_id' => $data_import['ownership_id']
                ],
                'ownership'   => [
                    'shares_total' => $ownership['shares_total']
                ],
                'owner' => [
                    'shares_full_property' => $owner['shares_full_property'],
                    'shares_bare_property' => $owner['shares_bare_property'],
                    'shares_usufruct'      => $owner['shares_usufruct']
                ]
            ];
        },
        'assert' => function($result) {
            return ($result['data_import']['status'] ?? null) === 'imported'
                && ($result['ownership']['shares_total'] ?? null) == 1
                && ($result['owner']['shares_full_property'] ?? null) == 1
                && ($result['owner']['shares_bare_property'] ?? null) == 0
                && ($result['owner']['shares_usufruct'] ?? null) == 0;
        },
        'rollback' => function() use($cleanupOwnershipImport) {
            $cleanupOwnershipImport('Ownership import processing test');
        }
    ],
    '0403' => [
        'description' => "Tests ownership import rejects a value incompatible with its ORM target.",
        'help' => "
            Creates an ownership import with a fractional value targeting an integer field.
            Checks that the generic target validator reports the type incompatibility.
            Removes the created data import, document and condominium.
        ",
        'return' => ['boolean'],
        'arrange' => function() use($prepareOwnershipImport, $cleanupOwnershipImport) {
            $cleanupOwnershipImport('Ownership import invalid target type test');

            Condominium::create(['code' => 'IMPORT-OWNERSHIP-TEST']);
            $document = Document::create(['name' => 'Ownership import invalid target type test'])
                ->update(['data' => $prepareOwnershipImport([
                    'shares_full_property' => 1.5
                ])])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'        => 'Ownership import invalid target type test',
                    'document_id' => $document['id'],
                    'import_type' => 'ownership_import'
                ])
                ->read(['id'])
                ->first();
        },
        'act' => function($data_import) {
            return eQual::run(
                'do',
                'fmt_import_DataImport_check',
                ['id' => $data_import['id']]
            )['result'];
        },
        'assert' => function($result) {
            foreach($result['logs'] as $log) {
                if(str_contains(
                    $log,
                    'invalid type for `shares_full_property` targeting `shares_full_property` (expected `integer`)'
                )) {
                    return true;
                }
            }

            return false;
        },
        'rollback' => function() use($cleanupOwnershipImport) {
            $cleanupOwnershipImport('Ownership import invalid target type test');
        }
    ],
    '0404' => [
        'description' => "Tests ownership import using the owners_import.xlsx fixture.",
        'help' => "
            Creates a data import from the owners_import.xlsx fixture.
            Checks and imports the fixture through the public controllers.
            Asserts that its ownership, owner and identity are created, then removes them.
        ",
        'return' => ['boolean'],
        'arrange' => function() use($cleanupOwnershipFixtureImport) {
            $cleanupOwnershipFixtureImport();

            $document = Document::create(['name' => 'Ownership fixture import test'])
                ->update(['data' => file_get_contents(EQ_BASEDIR . '/packages/fmt/tests/owners_import.xlsx')])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'        => 'Ownership fixture import test',
                    'document_id' => $document['id'],
                    'import_type' => 'ownership_import'
                ])
                ->read(['id'])
                ->first();
        },
        'act' => function($data_import) {
            $check_result = eQual::run(
                'do',
                'fmt_import_DataImport_check',
                ['id' => $data_import['id']]
            )['result'];

            if($check_result['errors'] === 0) {
                eQual::run('do', 'fmt_import_DataImport_import', ['id' => $data_import['id']]);
            }

            $data_import = DataImport::id($data_import['id'])
                ->read(['status', 'ownership_id', 'logs'])
                ->first();
            $identity = Identity::search(['email', '=', 'john.doe@example.com'])
                ->read(['id', 'firstname', 'lastname'])
                ->first();

            $ownership = null;
            $owner = null;
            if($data_import && $data_import['ownership_id']) {
                $ownership = Ownership::id($data_import['ownership_id'])
                    ->read(['shares_total'])
                    ->first();
                if($identity) {
                    $owner = Owner::search([
                            ['ownership_id', '=', $data_import['ownership_id']],
                            ['identity_id', '=', $identity['id']]
                        ])
                        ->read([
                            'shares_full_property',
                            'shares_bare_property',
                            'shares_usufruct'
                        ])
                        ->first();
                }
            }

            return [
                'check'       => $check_result,
                'data_import' => $data_import,
                'identity'    => $identity,
                'ownership'   => $ownership,
                'owner'       => $owner
            ];
        },
        'assert' => function($result) {
            return ($result['check']['errors'] ?? null) === 0
                && ($result['data_import']['status'] ?? null) === 'imported'
                && ($result['identity']['firstname'] ?? null) === 'John'
                && ($result['identity']['lastname'] ?? null) === 'DOE'
                && ($result['ownership']['shares_total'] ?? null) == 1
                && ($result['owner']['shares_full_property'] ?? null) == 1;
        },
        'rollback' => function() use($cleanupOwnershipFixtureImport) {
            $cleanupOwnershipFixtureImport();
        }
    ],
    // TENANT IMPORT
    '0501' => [
        'description' => "Tests tenant import using the tenants_import.xlsx fixture.",
        'help' => "
            Creates a data import from the tenants_import.xlsx fixture.
            Checks and imports the fixture through the public controllers.
            Asserts that its tenant and identity are created, then removes them.
        ",
        'return' => ['boolean'],
        'arrange' => function() use($cleanupTenantFixtureImport) {
            $cleanupTenantFixtureImport();

            $document = Document::create(['name' => 'Tenant fixture import test'])
                ->update(['data' => file_get_contents(EQ_BASEDIR . '/packages/fmt/tests/tenants_import.xlsx')])
                ->read(['id'])
                ->first();

            return DataImport::create([
                    'name'        => 'Tenant fixture import test',
                    'document_id' => $document['id'],
                    'import_type' => 'tenant_import'
                ])
                ->read(['id'])
                ->first();
        },
        'act' => function($data_import) {
            $check_result = eQual::run(
                'do',
                'fmt_import_DataImport_check',
                ['id' => $data_import['id']]
            )['result'];

            if($check_result['errors'] === 0) {
                eQual::run('do', 'fmt_import_DataImport_import', ['id' => $data_import['id']]);
            }

            $data_import = DataImport::id($data_import['id'])
                ->read(['status', 'logs'])
                ->first();
            $identity = Identity::search(['email', '=', 'john.fitzpatrick@example.com'])
                ->read(['id', 'firstname', 'lastname'])
                ->first();
            $tenant = null;
            if($identity) {
                $tenant = Tenant::search(['identity_id', '=', $identity['id']])
                    ->read(['id', 'condo_id'])
                    ->first();
            }
            $condominium = Condominium::search(['code', '=', '000001'])
                ->read(['id'])
                ->first();

            return [
                'check'       => $check_result,
                'data_import' => $data_import,
                'identity'    => $identity,
                'tenant'      => $tenant,
                'condominium' => $condominium
            ];
        },
        'assert' => function($result) {
            return ($result['check']['errors'] ?? null) === 0
                && ($result['data_import']['status'] ?? null) === 'imported'
                && ($result['identity']['firstname'] ?? null) === 'John'
                && ($result['identity']['lastname'] ?? null) === 'FITZPATRICK'
                && !empty($result['tenant']['id'])
                && ($result['tenant']['condo_id'] ?? null) === ($result['condominium']['id'] ?? null);
        },
        'rollback' => function() use($cleanupTenantFixtureImport) {
            $cleanupTenantFixtureImport();
        }
    ],
];
