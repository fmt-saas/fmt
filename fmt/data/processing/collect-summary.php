<?php
/*
    This file is part of the Discope property management software <https://github.com/discope-pms/discope>
    Some Rights Reserved, Discope PMS, 2020-2025
    Original author(s): Yesbabylon SRL
    Licensed under GNU AGPL 3 license <http://www.gnu.org/licenses/>
*/

use communication\email\Email;
use documents\processing\DocumentProcess;
use equal\orm\Domain;
use finance\bank\BankStatement;
use realestate\funding\ExpenseStatement;
use realestate\funding\FundRequestExecution;
use realestate\funding\PaymentReminder;
use realestate\purchase\accounting\invoice\PurchaseInvoice;

[$params, $providers] = eQual::announce([
    'description'   => 'Lists all processings.',
    'params'        => [
        /* mixed-usage parameters: required both for fetching data (input) and property of virtual entity (output) */
        'employee_id' => [
            'type'              => 'many2one',
            'foreign_object'    => 'hr\employee\Employee',
            'description'       => "Output: Center of the sojourn / Input: The center for which the stats are required."
        ],

        'domain' => [
            'description'   => 'Criterias that results have to match (serie of conjunctions)',
            'type'          => 'array',
            'default'       => []
        ],

        /* parameters used as properties of virtual entity */

        'date_last' => [
            'type'              => 'date',
            'description'       => "Output: Day of arrival / Input: Date interval lower limit (defaults to first day of previous month).",
            'default'           => mktime(0, 0, 0, date("m")-1, 1)
        ],
        'document_type_code' => [
            'type'              => 'string',
            'selection'         => [
                'document_all',
                'document_my',
                'supplier_invoice',
                'bank_statement',
                'expense_statement',
                'fund_request',
                'payment_reminder',
                'email'
            ],
            'description'       => 'Code identifier of the document type.',
            'help'              => 'The document type code is used for identifying the type of processing (invoice, bank_statement, maintenance_report, contract, etc.'
        ],
        'count' => [
            'type'              => 'integer',
            'description'       => 'Total revenue from meals.'
        ],
        'count_alerts' => [
            'type'              => 'integer',
            'description'       => 'Total revenue from meals.'
        ]
    ],
    'response'      => [
        'content-type'  => 'application/json',
        'charset'       => 'utf-8',
        'accept-origin' => '*',
        'cacheable'     => true,
        'cache-vary'    => ['user'],
        'expires'       => 30
    ],
    'providers'     => ['context', 'auth']
]);

/**
 * @var \equal\php\Context                  $context
 * @var \equal\auth\AuthenticationManager   $auth
 */
['context' => $context, 'auth' => $auth] = $providers;


// build final result
$result = [];


$employee_id = $params['employee_id'] ?? null;

// look for a given employee_id in the domain, if not explicitly provided
if(count($params['domain'])) {
    $tmpDomain = new Domain($params['domain']);
    foreach($tmpDomain->getClauses() as $clause) {
        foreach($clause->getConditions() as $condition) {
            if($condition->getOperand() === 'assigned_employee_id' && in_array($condition->getOperator(), ['=', 'in'], true)) {
                $employee_id = $condition->getValue();
                break 2;
            }
        }
    }
}

// #memo - employee_id is mandatory : either as param or within the domain


// #todo - restrict by status matching employee's roles
// retrouver les roles de l'employé


// 1) special case for DocumentProcess

// if the employee has the role `document_dispatch_officer`, assume they are assigned to all documents with status `created` and not yet `assigned`
if($employee_id) {
    $documentProcesses = DocumentProcess::search([
            ['status', 'in', ['created', 'assigned']],
            ['has_target_object', '=', false]
        ])
        ->read(['id', 'created', 'assigned_employee_id']);

    if($documentProcesses->count() > 0) {
        $count = 0;
        $count_my = 0;
        $alerts = 0;
        $date_last = 0;
        foreach($documentProcesses as $documentProcess) {
            ++$count;
            if($documentProcess['assigned_employee_id'] == $employee_id) {
                ++$count_my;
            }
            if($documentProcess['created'] > $date_last) {
                $date_last = $documentProcess['created'];
            }
            /*
            if($documentProcess['alert'] && !in_array($documentProcess['alert'], ['info', 'success'], true)) {
                ++$alerts;
            }
            */
        }

        foreach(['document_all', 'document_my'] as $document_type_code) {
            $result[] = [
                'document_type_code'    => $document_type_code,
                'count'                 => ($document_type_code === 'document_all') ? $count : $count_my,
                'count_alerts'          => $alerts,
                'date_last'             => date('c', $date_last)
            ];
        }
    }
}

// 2) retrieve and merge all results for each document type

$domain = [
    ['document_process_status', '<>', 'integrated']
];

if($employee_id) {
    $domain[] = ['assigned_employee_id', '=', $employee_id];
}


$purchaseInvoices = PurchaseInvoice::search($domain)->read(['id', 'alert', 'created']);

if($purchaseInvoices->count() > 0) {
    $count = 0;
    $alerts = 0;
    $date_last = 0;
    foreach($purchaseInvoices as $purchaseInvoice) {
        ++$count;
        if($purchaseInvoice['created'] > $date_last) {
            $date_last = $purchaseInvoice['created'];
        }
        if($purchaseInvoice['alert'] && !in_array($purchaseInvoice['alert'], ['info', 'success'], true)) {
            ++$alerts;
        }
    }

    $result[] = [
        'document_type_code'    => 'supplier_invoice',
        'count'                 => $count,
        'count_alerts'          => $alerts,
        'date_last'             => date('c', $date_last)
    ];
}

$bankStatements = BankStatement::search($domain)->read(['id', 'alert', 'created']);

if($bankStatements->count() > 0) {
    $count = 0;
    $alerts = 0;
    $date_last = 0;
    foreach($bankStatements as $bankStatement) {
        ++$count;
        if($bankStatement['created'] > $date_last) {
            $date_last = $bankStatement['created'];
        }
        if($bankStatement['alert'] && !in_array($bankStatement['alert'], ['info', 'success'], true)) {
            ++$alerts;
        }
    }

    $result[] = [
        'document_type_code'    => 'bank_statement',
        'count'                 => $count,
        'count_alerts'          => $alerts,
        'date_last'             => date('c', $date_last)
    ];
}



$domain = [
    ['status', '=', 'proforma'],
    ['invoice_type', '=', 'expense_statement']
];

/*
// #todo
if($employee_id) {
    $domain[] = ['assigned_employee_id', '=', $employee_id];
}
*/

$expenseStatements = ExpenseStatement::search($domain)->read(['id', 'created']);

if($expenseStatements->count() > 0) {
    $count = 0;
    $alerts = 0;
    $date_last = 0;
    foreach($expenseStatements as $expenseStatement) {
        ++$count;
        if($expenseStatement['created'] > $date_last) {
            $date_last = $expenseStatement['created'];
        }
        /*
        if($expenseStatement['alert'] && $expenseStatement['alert'] !== 'info') {
            ++$alerts;
        }
        */
    }

    $result[] = [
        'document_type_code'    => 'expense_statement',
        'count'                 => $count,
        // 'count_alerts'          => $alerts,
        'count_alerts'          => 0,
        'date_last'             => date('c', $date_last)
    ];
}


$domain = [
    ['status', '=', 'proforma'],
    ['invoice_type', '=', 'fund_request']
];

/*
// #todo
if($employee_id) {
    $domain[] = ['assigned_employee_id', '=', $employee_id];
}
*/

$fundRequestExecutions = FundRequestExecution::search($domain)->read(['id', 'created']);

if($fundRequestExecutions->count() > 0) {
    $count = 0;
    $alerts = 0;
    $date_last = 0;
    foreach($fundRequestExecutions as $fundRequestExecution) {
        ++$count;
        if($fundRequestExecution['created'] > $date_last) {
            $date_last = $fundRequestExecution['created'];
        }
        /*
        if($fundRequestExecution['alert'] && $fundRequestExecution['alert'] !== 'info') {
            ++$alerts;
        }
        */
    }

    $result[] = [
        'document_type_code'    => 'fund_request',
        'count'                 => $count,
        // 'count_alerts'          => $alerts,
        'count_alerts'          => 0,
        'date_last'             => date('c', $date_last)
    ];
}


// #todo

$domain = [
    ['status', 'in', ['draft', 'pending']]
];

$paymentReminders = PaymentReminder::search($domain)->read(['id', 'created']);

if($paymentReminders->count() > 0) {
    $count = 0;
    $alerts = 0;
    $date_last = 0;
    foreach($paymentReminders as $paymentReminder) {
        ++$count;
        if($paymentReminder['created'] > $date_last) {
            $date_last = $paymentReminder['created'];
        }
        /*
        if($paymentReminder['alert'] && !in_array($paymentReminder['alert'], ['info', 'success'], true)) {
            ++$alerts;
        }
        */
    }

    $result[] = [
        'document_type_code'    => 'payment_reminder',
        'count'                 => $count,
        // 'count_alerts'          => $alerts,
        'count_alerts'          => 0,
        'date_last'             => date('c', $date_last)
    ];
}


$emails = Email::search([
        ['attachment_import_status', '<>', 'complete']
    ])
    ->read(['id', 'date']);

if($emails->count() > 0) {
    $count = 0;
    $date_last = 0;
    foreach($emails as $email) {
        ++$count;
        if($email['date'] > $date_last) {
            $date_last = $email['date'];
        }
    }

    $result[] = [
        'document_type_code'    => 'email',
        'count'                 => $count,
        'count_alerts'          => 0,
        'date_last'             => date('c', $date_last)
    ];
}


$context->httpResponse()
        ->header('X-Total-Count', count($result))
        ->body($result)
        ->send();
