<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use documents\Document;
use documents\DocumentType;
use realestate\funding\ExpenseStatement;
use finance\accounting\FiscalPeriod;

[$params, $providers] = eQual::announce([
    'description'   => 'Generate a PDF preview of a given Expense Statement ("Décompte de charge").',
    'help'          => "This action generates a preview of the Expense Statement, with a PDF file merging all individual expense statements for all ownerships in the given fiscal period.",
    // #memo - this controller can take up a long time to generate document and should not be called in a context that might infer with temporary files
    'params'        => [

        'id' => [
            'type'              => 'many2one',
            'foreign_object'    => 'realestate\funding\ExpenseStatement',
            'description'       => "Identifier of the Expense statement to render.",
            'domain'            => ['condo_id', '=', 'object.condo_id']
        ],

        'debug' => [
            'type'        => 'boolean',
            'default'     => false
        ],

        'view_id' => [
            'description' => 'View id of the template to use.',
            'type'        => 'string',
            'default'     => 'print.default'
        ],

        'lang' =>  [
            'description' => 'Language in which labels and multilang field have to be returned (2 letters ISO 639-1).',
            'type'        => 'string',
            'default'     => constant('DEFAULT_LANG')
        ]
    ],
    'access'        => [
        'visibility' => 'protected'
    ],
    'response'      => [
        'content-type'  => 'application/pdf',
        'accept-origin' => '*'
    ],
    'providers'     => ['context'],
    'constants'     => ['L10N_TIMEZONE', 'L10N_LOCALE']
]);

/*

    This controller is never used to send a document,
    but only to preview a charge statement before confirming it.

    Therefore, when the statement is not yet posted,
    - the accounting entries integrating the statement into co-owner accounts are not present
    - and the funding entries have not yet been generated

*/

/** @var \equal\php\Context $context */
$context = $providers['context'];

$expenseStatement = ExpenseStatement::id($params['id'])
    ->read(['condo_id', 'fiscal_period_id', 'status', 'posting_date', 'is_cutoff_at_document_date', 'statement_owners_ids' => ['ownership_id']])
    ->first();

if(!$expenseStatement) {
    throw new Exception('unknown_expense_statement', EQ_ERROR_UNKNOWN_OBJECT);
}

if($expenseStatement['statement_owners_ids']->count() === 0) {
    throw new Exception('no_matching_owner_statements', EQ_ERROR_UNKNOWN_OBJECT);
}

$fiscalPeriod = FiscalPeriod::id($expenseStatement['fiscal_period_id'])
    ->read([
        'date_from',
        'date_to',
        'fiscal_year_id' => ['date_from'],
        'condo_id' => ['ownerships_ids' => ['date_to']]
    ])
    ->first();

if(!$fiscalPeriod) {
    throw new Exception('unknown_fiscal_year', EQ_ERROR_UNKNOWN_OBJECT);
}

// ensure qpdf compliance
$call_qpdf = shell_exec("qpdf --version 2>&1");
if(stripos($call_qpdf, 'qpdf version') === false) {
    trigger_error("APP::qpdf is not available or not in PATH. Output: " . $call_qpdf, EQ_REPORT_ERROR);
    throw new Exception('missing_mandatory_qpdf_library', EQ_ERROR_INVALID_CONFIG);
}


/*
    Generate statement annexes (present for each owner):
        - balanceSheet ("bilan")
        - ExpenseSummary ("dépenses courantes")
*/

// generate balance sheet PDF
$balanceSheetDocumentData = eQual::run('get', 'finance_accounting_balanceSheet_render-pdf', ['params' => [
        'date_from' => date('c', $fiscalPeriod['date_from']),
        'date_to'   => date('c', $fiscalPeriod['date_to']),
        'condo_id'  => $expenseStatement['condo_id']
    ]]);

// generate expense summary PDF
$expenseSummaryDocumentData = eQual::run('get', 'finance_accounting_expenseSummary_render-pdf', [ 'params' => [
        'date_from' => date('c', $fiscalPeriod['date_from']),
        'date_to'   => date('c', $fiscalPeriod['date_to']),
        'condo_id'  => $expenseStatement['condo_id']
    ]]);

$temp_files = [];
$output_file = tempnam(sys_get_temp_dir(), 'merged_pdf_');

$output = '';

// merge all PDF documents for each Ownership
try {

    foreach($expenseStatement['statement_owners_ids'] as $statement_owner_id => $statementOwner) {
        try {
            $pdf = eQual::run('get', 'realestate_funding_fiscalperiod_expensestatement_single-pdf', [
                    'expense_statement_id'  => $expenseStatement['id'],
                    'ownership_id'          => $statementOwner['ownership_id']
                ]);
            $temp = tempnam(sys_get_temp_dir(), 'pdf_');
            file_put_contents($temp, $pdf);
            $temp_files[] = $temp;
        }
        catch(Exception $e) {
            // ignore (ownership with no expense ?)
        }
        // append Owner Statement sheet
        try {
            $pdf = eQual::run('get', 'finance_accounting_ownerAccountStatement_render-pdf', [
                    'ownership_id'      => $statementOwner['ownership_id'],
                    'date_from'         => $fiscalPeriod['fiscal_year_id']['date_from'],
                    'date_to'           => ($expenseStatement['is_cutoff_at_document_date']) ? time() : $fiscalPeriod['date_to']
                ]);
            $temp = tempnam(sys_get_temp_dir(), 'pdf_');
            file_put_contents($temp, $pdf);
            $temp_files[] = $temp;
        }
        catch(Exception $e) {
            // ignore (unexpected error during generation)
        }
        // append Balance Sheet & Expense Summary
        try {
            $temp = tempnam(sys_get_temp_dir(), 'pdf_');
            file_put_contents($temp, $balanceSheetDocumentData);
            $temp_files[] = $temp;

            $temp = tempnam(sys_get_temp_dir(), 'pdf_');
            file_put_contents($temp, $expenseSummaryDocumentData);
            $temp_files[] = $temp;
        }
        catch(Exception $e) {
            // merging error
        }
        // append Owner Consumption Statement details
        try {
            $pdf = eQual::run('get', 'realestate_utility_energy_ownerConsumptionStatement_render-pdf', [
                    'ownership_id'      => $statementOwner['ownership_id'],
                    'date_from'         => $fiscalPeriod['date_from'],
                    'date_to'           => $fiscalPeriod['date_to']
                ]);
            $temp = tempnam(sys_get_temp_dir(), 'pdf_');
            file_put_contents($temp, $pdf);
            $temp_files[] = $temp;
        }
        catch(Exception $e) {
            // ignore (unexpected error during generation)
        }
    }

    if(count($temp_files) > 0) {
        $escaped_files = array_map('escapeshellarg', $temp_files);
        $escaped_output = escapeshellarg($output_file);
        $cmd = 'qpdf --empty --pages ' . implode(' ', $escaped_files) . ' -- ' . $escaped_output . ' 2>&1';

        exec($cmd, $output_lines, $result_code);

        if ($result_code !== 0 || !file_exists($output_file)) {
            trigger_error("APP::qpdf merge failed:\n" . implode("\n", $output_lines), EQ_REPORT_ERROR);
            throw new Exception('pdf_merge_failed', EQ_ERROR_UNKNOWN);
        }

        $output = file_get_contents($output_file);
    }
}
catch(Exception $e) {
    trigger_error('APP::Error while rendering template: ' . $e->getMessage(), EQ_REPORT_ERROR);
    throw new Exception($e->getMessage(), EQ_ERROR_INVALID_CONFIG);
}
finally {
    foreach($temp_files as $file) {
        if($file && is_file($file)) {
            @unlink($file);
        }
    }
    if($output_file && is_file($output_file)) {
        @unlink($output_file);
    }
}

$context->httpResponse()
        ->header('Content-Disposition', 'inline; filename="document.pdf"')
        ->body($output)
        ->send();
