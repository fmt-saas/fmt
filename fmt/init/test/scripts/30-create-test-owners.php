<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use identity\Identity;
use realestate\ownership\Owner;
use realestate\ownership\Ownership;
use realestate\property\Condominium;
use realestate\property\PropertyLot;
use realestate\property\PropertyLotOwnership;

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

$condominium = Condominium::search(['registration_number', '=', '0554791203'])
    ->read(['id'])
    ->first();

if(!$condominium) {
    throw new \RuntimeException('missing_test_condominium');
}

foreach($owners_fixture as $owner_fixture) {
    $identity = Identity::create([
            'type_id'         => 1,
            'type'            => 'IN',
            'firstname'       => $owner_fixture['firstname'],
            'lastname'        => $owner_fixture['lastname'],
            'email'           => $owner_fixture['email'],
            'lang_id'         => 2,
            'nationality'     => 'BE',
            'address_street'  => $owner_fixture['address_street'],
            'address_city'    => $owner_fixture['address_city'],
            'address_zip'     => $owner_fixture['address_zip'],
            'address_country' => 'BE',
            'is_active'       => true
        ])
        ->do('refresh_addresses')
        ->first();

    $property_lot = PropertyLot::search([
            ['condo_id', '=', $condominium['id']],
            ['property_lot_ref', '=', $owner_fixture['property_lot_ref']]
        ])
        ->read(['id'])
        ->first();

    if(!$property_lot) {
        throw new \RuntimeException('missing_test_property_lot');
    }

    $ownership = Ownership::create([
            'condo_id'       => $condominium['id'],
            'description'    => 'Test ownership for ' . $owner_fixture['firstname'] . ' ' . $owner_fixture['lastname'],
            'ownership_type' => 'unique',
            'shares_total'   => 1,
            'date_from'      => strtotime('2024-01-01T00:00:00Z')
        ])
        ->read(['id'])
        ->first();

    Owner::create([
            'condo_id'             => $condominium['id'],
            'ownership_id'         => $ownership['id'],
            'identity_id'          => $identity['id'],
            'shares_full_property' => 1
        ])
        ->do('sync_from_identity');

    PropertyLot::id($property_lot['id'])->update(['active_ownership_id' => $ownership['id']]);

    PropertyLotOwnership::create([
        'condo_id'        => $condominium['id'],
        'property_lot_id' => $property_lot['id'],
        'ownership_id'    => $ownership['id'],
        'date_from'       => strtotime('2024-01-01T00:00:00Z')
    ]);

    Ownership::id($ownership['id'])->transition('validate');
}

