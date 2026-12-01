<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace sale\receivable;
use \equal\orm\Model;

class ReceivablesQueue extends Model {

    public static function getDescription() {
        return "A Receivable Queue is created for each Customer and represent the list of items (receivables) that are waiting to be put on an invoice.";
    }

    public static function getColumns() {
        return [
            'customer_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'sale\customer\Customer',
                'description'       => 'The Customer the queue refers to.',
                'required'          => true
            ],

            'name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'The name of the receivables queue.',
                'function'          => 'calcName',
                'store'             => true
            ],

            'receivables_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'sale\receivable\Receivable',
                'foreign_field'     => 'receivables_queue_id',
                'description'       => 'The Receivables attached to the queue.'
            ],

            'pending_receivables_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'sale\receivable\Receivable',
                'foreign_field'     => 'receivables_queue_id',
                'description'       => 'The pending Receivables attached to the queue.',
                'domain'            => ['status', '=', 'pending']
            ],

            'invoiced_receivables_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'sale\receivable\Receivable',
                'foreign_field'     => 'receivables_queue_id',
                'description'       => 'The invoiced Receivables attached to the queue.',
                'domain'            => ['status', '=', 'invoiced']
            ],

            'pending_receivables_count' => [
                'type'              => 'computed',
                'result_type'       => 'integer',
                'description'       => 'Quantity of pending receivables attached to the queue.',
                'function'          => 'calcPendingReceivablesCount'
            ]

        ];
    }

    public function getIndexes(): array {
        return [
            ['customer_id']
        ];
    }

    protected static function calcName($self) {
        $result = [];
        $self->read(['customer_id' => ['name']]);
        foreach($self as $id => $receivables_queue) {
            $result[$id] = $receivables_queue['customer_id']['name'];
        }
        return $result;
    }

    protected static function calcPendingReceivablesCount($self): array {
        $result = [];
        $self->read(['pending_receivables_ids']);

        foreach($self as $id => $queue) {
            $result[$id] = count($queue['pending_receivables_ids'] ?? []);
        }

        return $result;
    }

}
