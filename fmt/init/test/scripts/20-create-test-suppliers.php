<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use documents\DocumentSubtype;
use documents\DocumentType;
use documents\recording\RecordingRule;
use documents\recording\RecordingRuleLine;
use finance\accounting\Account;
use finance\bank\Bank;
use identity\Identity;
use purchase\supplier\Supplier;
use purchase\supplier\Suppliership;
use purchase\supplier\SupplierType;
use realestate\property\Apportionment;
use realestate\property\Condominium;

$suppliers_fixture_path = __DIR__ . '/suppliers.json';

try {
    $suppliers_fixture = json_decode(
        file_get_contents($suppliers_fixture_path),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
}
catch(\Throwable $e) {
    trigger_error('INIT::Unable to load the test suppliers fixture: ' . $e->getMessage(), EQ_REPORT_ERROR);
    throw new \RuntimeException('invalid_test_suppliers_fixture');
}

$condominium = Condominium::search(['registration_number', '=', '0554791203'])
    ->read(['id'])
    ->first();

if(!$condominium) {
    throw new \RuntimeException('missing_test_condominium');
}

$bank = Bank::search(['bic', '=', 'GEBABEBB'])
    ->read(['id'])
    ->first();

if(!$bank) {
    $bank_supplier_type = SupplierType::search(['code', '=', 'bank'])
        ->read(['id'])
        ->first();

    if(!$bank_supplier_type) {
        throw new \RuntimeException('missing_test_bank_supplier_type');
    }

    $bank_identity = Identity::create([
            'type_id'             => 3,
            'type'                => 'CO',
            'legal_name'          => 'BNP PARIBAS FORTIS',
            'short_name'          => 'BNP PARIBAS FORTIS - FINTRO',
            'registration_number' => '0403199702',
            'has_vat'             => true,
            'vat_number'          => 'BE0403199702',
            'nationality'         => 'BE',
            'lang_id'             => 2,
            'address_street'      => 'Rue Montagne du Parc, 3',
            'address_city'        => 'Bruxelles',
            'address_zip'         => '1000',
            'address_country'     => 'BE',
            'email'               => 'info@bnpparibasfortis.com',
            'is_active'           => true
        ])
        ->first();

    $bank = Bank::create([
            'identity_id'      => $bank_identity['id'],
            'supplier_type_id' => $bank_supplier_type['id'],
            'bic'              => 'GEBABEBB',
            'is_active'        => true,
            'address_street'   => 'Rue Montagne du Parc, 3',
            'address_city'     => 'Bruxelles',
            'address_zip'      => '1000',
            'address_country'  => 'BE'
        ])
        ->do('sync_from_identity')
        ->read(['id'])
        ->first();
}

$bank_suppliership = Suppliership::search([
        ['condo_id', '=', $condominium['id']],
        ['supplier_id', '=', $bank['id']]
    ])
    ->read(['id', 'status'])
    ->first();

if(!$bank_suppliership) {
    $bank_suppliership = Suppliership::create([
            'condo_id'    => $condominium['id'],
            'supplier_id' => $bank['id']
        ])
        ->read(['id', 'status'])
        ->first();
}

if($bank_suppliership['status'] !== 'validated') {
    Suppliership::id($bank_suppliership['id'])->transition('validate');
}

foreach($suppliers_fixture as $supplier_fixture) {
    $identity_values = [
        'type_id'             => 3,
        'type'                => 'CO',
        'legal_name'          => $supplier_fixture['legal_name'],
        'short_name'          => $supplier_fixture['legal_name'],
        'registration_number' => $supplier_fixture['registration_number'],
        'has_vat'             => isset($supplier_fixture['vat_number']),
        'vat_number'          => $supplier_fixture['vat_number'] ?? null,
        'email'               => $supplier_fixture['email'] ?? null,
        'bank_account_iban'   => $supplier_fixture['bank_account_iban'] ?? null,
        'bank_account_bic'    => $supplier_fixture['bank_account_bic'] ?? null,
        'nationality'         => 'BE',
        'lang_id'             => 2,
        'address_street'      => $supplier_fixture['address_street'],
        'address_city'        => $supplier_fixture['address_city'],
        'address_zip'         => $supplier_fixture['address_zip'],
        'address_country'     => 'BE',
        'is_active'           => true
    ];

    $identity = Identity::create($identity_values)
        ->do('refresh_bank_accounts')
        ->do('refresh_addresses')
        ->first();

    $supplier = Supplier::create([
            'identity_id'     => $identity['id'],
            'is_active'       => true,
            'address_street'  => $supplier_fixture['address_street'],
            'address_city'    => $supplier_fixture['address_city'],
            'address_zip'     => $supplier_fixture['address_zip'],
            'address_country' => 'BE'
        ])
        ->do('sync_from_identity')
        ->read(['id'])
        ->first();

    $supplier_type_codes = $supplier_fixture['supplier_type_codes'] ?? [];
    if(count($supplier_type_codes)) {
        $supplier_type_ids = SupplierType::search(['code', 'in', $supplier_type_codes])->ids();
        if(count($supplier_type_ids) !== count($supplier_type_codes)) {
            throw new \RuntimeException('missing_test_supplier_type');
        }
        Supplier::id($supplier['id'])->update(['supplier_types_ids' => $supplier_type_ids]);
    }

    $suppliership = Suppliership::create([
            'condo_id'    => $condominium['id'],
            'supplier_id' => $supplier['id']
        ])
        ->read(['id', 'status'])
        ->first();

    if($suppliership['status'] !== 'validated') {
        Suppliership::id($suppliership['id'])->transition('validate');
    }
}

$document_type = DocumentType::search(['code', '=', 'supplier_invoice'])
    ->read(['id'])
    ->first();
$document_subtype = DocumentSubtype::search(['code', '=', 'advance_invoice'])
    ->read(['id'])
    ->first();
$water_supplier_type = SupplierType::search(['code', '=', 'water'])
    ->read(['id'])
    ->first();
$expense_account = Account::search([
        ['condo_id', '=', $condominium['id']],
        ['code', '=', '6150002']
    ])
    ->read(['id'])
    ->first();
$common_apportionment = Apportionment::search([
        ['condo_id', '=', $condominium['id']],
        ['is_statutory', '=', false],
        ['code', '=', '0001']
    ])
    ->read(['id'])
    ->first();

if(!$document_type || !$document_subtype || !$water_supplier_type || !$expense_account || !$common_apportionment) {
    throw new \RuntimeException('missing_test_recording_rule_dependency');
}

$recording_rule = RecordingRule::create([
        'condo_id'            => $condominium['id'],
        'name'                => 'Test water advance invoice',
        'document_type_id'    => $document_type['id'],
        'document_subtype_id' => $document_subtype['id'],
        'supplier_type_id'    => $water_supplier_type['id']
    ])
    ->read(['id'])
    ->first();

RecordingRuleLine::create([
    'condo_id'          => $condominium['id'],
    'name'              => 'Test water expense',
    'recording_rule_id' => $recording_rule['id'],
    'account_id'        => $expense_account['id'],
    'apportionment_id'  => $common_apportionment['id'],
    'owner_share'       => 100,
    'tenant_share'      => 0,
    'share'             => 1.0
]);

