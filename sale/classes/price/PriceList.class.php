<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

namespace sale\price;

use equal\orm\Model;

class PriceList extends Model {

    public static function getName(): string {
        return 'Price list';
    }

    public static function getDescription(): string {
        return 'A price list allows to easily manage prices, to create a period of validity for them.'
            .' Prices of active lists will be proposed to the users.';
    }

    public static function getColumns(): array {
        return [

            'name' => [
                'type'              => 'string',
                'description'       => "Short label to ease identification of the list.",
                'dependents'        => ['prices_ids' => 'name']
            ],

            'description' => [
                'type'              => 'string',
                'description'       => "Description of the list."
            ],

            'organization_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'identity\Organisation',
                'description'       => "The organization the price list relates to.",
                'help'              => "Relates to the specific organization the price applies to.",
                'default'           => 1
            ],

            'condo_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\property\Condominium',
                'description'       => "The condominium the price list relates to.",
                'help'              => "If set, relates to the specific condominium the price applies to."
            ],

            'date_from' => [
                'type'              => 'date',
                'description'       => "Start of validity period.",
                'required'          => true
            ],

            'date_to' => [
                'type'              => 'date',
                'description'       => "End of validity period.",
                'required'          => true
            ],

            'duration' => [
                'type'              => 'computed',
                'result_type'       => 'integer',
                'function'          => 'calcDuration',
                'store'             => true,
                'description'       => "Price list validity duration, in days."
            ],

            // #memo - once published, a price list shouldn't be editable
            'status' => [
                'type'              => 'string',
                'selection'         => [
                    'pending',              // list is "under construction" (to be confirmed)
                    'published',            // completed and ready to be used
                    'paused',               // (temporarily) on hold (not to be used)
                    'closed'                // can no longer be used (similar to archive)
                ],
                'description'       => 'Status of the list.',
                'dependents'        => ['is_active', 'prices_ids' => 'is_active'],
                'default'           => 'published'
            ],

            // needed for retrieving prices without checking the dates
            'is_active' => [
                'type'              => 'computed',
                'result_type'       => 'boolean',
                'function'          => 'calcIsActive',
                'description'       => "Is the price list currently applicable? ",
                'help'              => "When this flag is set to true, it means the list is eligible for future bookings. i.e. with a 'date_to' in the future and 'published'.",
                'store'             => true,
                'readonly'          => true
            ],

            'prices_count' => [
                'type'              => 'computed',
                'result_type'       => 'integer',
                'function'          => 'calcPricesCount',
                'description'       => "Number of prices defined in list."
            ],

            'prices_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'sale\price\Price',
                'foreign_field'     => 'price_list_id',
                'description'       => "Prices that are related to this list, if any.",
            ],

            'price_list_category_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'sale\price\PriceListCategory',
                'description'       => "Category this list is related to, if any.",
            ]

        ];
    }

    public function getUnique(): array {
        return [
            ['condo_id', 'date_from', 'date_to']
        ];
    }

    protected static function calcDuration($self): array {
        $result = [];
        $self->read(['date_from', 'date_to']);
        foreach($self as $id => $list) {
            $result[$id] = round( ($list['date_to'] - $list['date_from']) / (60 * 60 * 24));
        }

        return $result;
    }

    protected static function calcIsActive($self): array {
        $result = [];
        $self->read(['prices_ids', 'date_from', 'date_to', 'status']);
        $now = time();
        foreach($self as $id => $list) {
            $is_active = $list['date_from'] <= $now && $list['date_to'] >= $now && $list['status'] == 'published';

            Price::ids($list['prices_ids'])
                ->update(['is_active' => $is_active]);

            $result[$id] = $is_active;
        }

        return $result;
    }

    protected static function calcPricesCount($self): array {
        $result = [];
        $self->read(['prices_ids']);
        foreach($self as $id => $list) {
            $result[$id] = count($list['prices_ids']);
        }

        return $result;
    }
}
