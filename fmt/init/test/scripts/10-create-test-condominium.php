<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use finance\accounting\Account;
use finance\accounting\AccountChart;
use finance\accounting\AccountChartTemplate;
use finance\accounting\FiscalYear;
use finance\bank\CondominiumBankAccount;
use hr\employee\Employee;
use hr\role\Role;
use hr\role\RoleAssignment;
use identity\Identity;
use realestate\management\ManagingAgent;
use realestate\property\Apportionment;
use realestate\property\Condominium;
use realestate\property\PropertyLot;
use realestate\property\PropertyLotApportionmentShare;
use realestate\property\PropertyLotNature;

$owners_fixture_path = __DIR__ . '/owners.json';

try {
    $owners_fixture = json_decode(
        file_get_contents($owners_fixture_path),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
}
catch(\Throwable $e) {
    trigger_error('INIT::Unable to load the test owners fixture: ' . $e->getMessage(), EQ_REPORT_ERROR);
    throw new \RuntimeException('invalid_test_owners_fixture');
}

$managing_agent = ManagingAgent::search()
    ->read(['id'])
    ->first();

if(!$managing_agent) {
    throw new \RuntimeException('missing_test_managing_agent');
}

$employee_identity = Identity::create([
        'type_id'         => 1,
        'type'            => 'IN',
        'firstname'       => 'Test',
        'lastname'        => 'Accountant',
        'email'           => 'accountant@example.test',
        'lang_id'         => 2,
        'address_street'  => 'Rue du Test, 1',
        'address_city'    => 'Bruxelles',
        'address_zip'     => '1000',
        'address_country' => 'BE',
        'is_active'       => true
    ])
    ->first();

$employee = Employee::create([
        'identity_id' => $employee_identity['id'],
        'code'        => 'TEST_ACCOUNTANT',
        'is_active'   => true
    ])
    ->first();

$condominium_identity = Identity::create([
        'type_id'             => 3,
        'type'                => 'CO',
        'legal_name'          => 'ACP HAUTE 115-117',
        'short_name'          => 'ACP HAUTE 115-117',
        'registration_number' => '0554791203',
        'nationality'         => 'BE',
        'lang_id'             => 2,
        'address_street'      => 'Rue Haute 115-117',
        'address_city'        => 'Bruxelles',
        'address_zip'         => '1000',
        'address_country'     => 'BE',
        'is_active'           => true
    ])
    ->first();

$condominium = Condominium::create([
        'identity_id'             => $condominium_identity['id'],
        'managing_agent_id'       => $managing_agent['id'],
        'total_shares'            => 1000,
        'fiscal_year_start'       => strtotime('2024-01-01T00:00:00Z'),
        'fiscal_year_end'         => strtotime('2024-12-31T00:00:00Z'),
        'fiscal_period_frequency' => 'A',
        'expense_management_mode' => 'provisions'
    ])
    ->do('sync_from_identity')
    ->first();

$mandatory_roles = Role::search(['is_mandatory', '=', true])
    ->read(['id', 'code']);

if($mandatory_roles->count() === 0) {
    throw new \RuntimeException('missing_test_mandatory_roles');
}

foreach($mandatory_roles as $role) {
    RoleAssignment::create([
        'condo_id'    => $condominium['id'],
        'employee_id' => $employee['id'],
        'role_id'     => $role['id']
    ]);
}

Condominium::id($condominium['id'])->transition('validate');

$apartment_nature = PropertyLotNature::search(['code', '=', 'apartment'])
    ->read(['id'])
    ->first();

if(!$apartment_nature) {
    throw new \RuntimeException('missing_test_property_lot_nature');
}

$property_lots = [];
foreach($owners_fixture as $owner_fixture) {
    $property_lot = PropertyLot::create([
            'condo_id'        => $condominium['id'],
            'property_lot_ref' => $owner_fixture['property_lot_ref'],
            'nature_id'       => $apartment_nature['id'],
            'is_primary'      => true
        ])
        ->read(['id', 'property_lot_ref'])
        ->first();

    $property_lots[$owner_fixture['key']] = $property_lot;
}

$statutory_apportionment = Apportionment::create([
        'condo_id'      => $condominium['id'],
        'description'   => 'Statutory shares',
        'is_statutory'  => true,
        'total_shares'  => 1000
    ])
    ->read(['id'])
    ->first();

$common_apportionment = Apportionment::create([
        'condo_id'      => $condominium['id'],
        'description'   => 'Common expenses',
        'is_statutory'  => false,
        'total_shares'  => 1000
    ])
    ->read(['id', 'code'])
    ->first();

foreach($owners_fixture as $owner_fixture) {
    foreach([$statutory_apportionment['id'], $common_apportionment['id']] as $apportionment_id) {
        PropertyLotApportionmentShare::create([
            'condo_id'           => $condominium['id'],
            'apportionment_id'   => $apportionment_id,
            'property_lot_id'    => $property_lots[$owner_fixture['key']]['id'],
            'property_lot_shares' => $owner_fixture['shares']
        ]);
    }
}

Apportionment::ids([
        $statutory_apportionment['id'],
        $common_apportionment['id']
    ])
    ->transition('validate');

$account_chart = AccountChart::search(['condo_id', '=', $condominium['id']])
    ->read(['id'])
    ->first();
$account_chart_template = AccountChartTemplate::search()
    ->read(['id'])
    ->first();

if(!$account_chart || !$account_chart_template) {
    throw new \RuntimeException('missing_test_account_chart');
}

AccountChart::id($account_chart['id'])
    ->do('import_accounts', ['chart_template_id' => $account_chart_template['id']])
    ->transition('activation');

Account::search([
        [
            ['condo_id', '=', $condominium['id']],
            ['is_control_account', '=', false],
            ['operation_assignment', '=', 'reserve_fund']
        ],
        [
            ['condo_id', '=', $condominium['id']],
            ['is_control_account', '=', false],
            ['code', 'like', '61%']
        ]
    ])
    ->update(['apportionment_id' => $common_apportionment['id']]);

$current_bank_account = CondominiumBankAccount::create([
        'condo_id'          => $condominium['id'],
        'owner_identity_id' => $condominium_identity['id'],
        'description'       => 'Test current account',
        'bank_account_type' => 'bank_current',
        'bank_account_iban' => 'BE04233241973931',
        'bank_account_bic'  => 'GKCCBEBB',
        'is_primary'        => true,
        'is_active'         => true
    ])
    ->read(['id'])
    ->first();

$savings_bank_account = CondominiumBankAccount::create([
        'condo_id'          => $condominium['id'],
        'owner_identity_id' => $condominium_identity['id'],
        'description'       => 'Test savings account',
        'bank_account_type' => 'bank_savings',
        'bank_account_iban' => 'BE53456595434922',
        'bank_account_bic'  => 'GKCCBEBB',
        'is_primary_reserve' => true,
        'is_active'         => true
    ])
    ->read(['id'])
    ->first();

CondominiumBankAccount::ids([
        $current_bank_account['id'],
        $savings_bank_account['id']
    ])
    ->transition('validate');

Condominium::id($condominium['id'])->do('create_draft_fiscal_year');

FiscalYear::search([
        ['condo_id', '=', $condominium['id']],
        ['status', '=', 'draft']
    ])
    ->do('generate_periods')
    ->transition('preopen');

Condominium::id($condominium['id'])->do('create_draft_fiscal_year');

FiscalYear::search([
        ['condo_id', '=', $condominium['id']],
        ['status', '=', 'draft']
    ])
    ->do('generate_periods');

Condominium::id($condominium['id'])->do('open_fiscal_year');

