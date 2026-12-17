<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

use fmt\import\DataImport;

[$params, $providers] = eQual::announce([
    'description'   => "Imports the specified data import.",
    'params'        => [
        'id' =>  [
            'type'              => 'many2one',
            'description'       => "Identifier of the targeted DataImport object.",
            'foreign_object'    => 'fmt\import\DataImport',
            'required'          => true
        ]
    ],
    'access'        => [
        'visibility'    => 'protected'
    ],
    'response'      => [
        'accept-origin' => '*',
        'content-type'  => 'application/json'
    ],
    'providers'     => ['context', 'orm', 'auth']
]);

['context' => $context] = $providers;

$dataImport = DataImport::id($params['id'])
    ->read(['import_type'])
    ->first();

if(!$dataImport) {
    throw new Exception('unknown_data_import', EQ_ERROR_UNKNOWN_OBJECT);
}

$controllers = [
    'banks_import'       => 'fmt_import_DataImport_process_banks',
    'suppliers_import'   => 'fmt_import_DataImport_process_suppliers',
    'ownership_import'   => 'fmt_import_DataImport_process_ownership',
    'condominium_import' => 'fmt_import_DataImport_process_condominium',
    'tenancy_import'     => 'fmt_import_DataImport_process_tenancy',
    'tenant_import'      => 'fmt_import_DataImport_process_tenant'
];

$controller = $controllers[$dataImport['import_type']] ?? null;
if(!$controller) {
    throw new Exception('unknown_data_import_type', EQ_ERROR_INVALID_PARAM);
}

eQual::run('do', $controller, ['id' => $params['id']]);

$context->httpResponse()
        ->status(201)
        ->send();
