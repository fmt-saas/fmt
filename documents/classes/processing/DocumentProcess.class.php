<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace documents\processing;
use equal\orm\Model;
use documents\Document;
use documents\recording\RecordingRule;
use documents\recording\RecordingRuleLine;
use equal\text\TextTransformer;
use finance\accounting\Account;
use finance\bank\Bank;
use finance\bank\BankStatement;
use finance\bank\BankStatementLine;
use finance\bank\CondominiumBankAccount;
use finance\bank\SuppliershipBankAccount;
use hr\role\Role;
use hr\role\RoleAssignment;
use identity\Identity;
use purchase\supplier\Supplier;
use purchase\supplier\Suppliership;
use purchase\supplier\SuppliershipReference;
use realestate\property\Condominium;
use realestate\purchase\accounting\invoice\PurchaseInvoice;
use realestate\purchase\accounting\invoice\PurchaseInvoiceLine;

class DocumentProcess extends Model {

    public static function getName() {
        return "Document Process";
    }

    public static function getDescription() {
        return "Represents the lifecycle of a document processed through an Intelligent Document Processing (IDP) pipeline,
            managing steps such as identification, extraction, matching, drafting of target objects, validation, and integration.";
    }

    public static function getColumns() {

        return [
            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the document belongs to.",
                'foreign_object'    => 'realestate\property\Condominium',
                'onupdate'          => 'onupdateCondoId'
            ],

            'name' => [
                'type'              => 'string',
                'description'       => "Name of the processed document.",
                'required'          => true
            ],

            'description' => [
                'type'              => 'string',
                'description'       => "Short description of the rule to serve as memo."
            ],

            'assigned_employee_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'hr\employee\Employee',
                'description'       => 'Employee currently in charge of the processing.',
                'help'              => 'Assigned employee can evolve over time, and might depend on Role.',
                'onupdate'          => 'onupdateAssignedEmployeeId'
            ],

            'document_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'documents\Document',
                'description'       => 'Targeted document of the job.',
                'domain'            => [['condo_id', '=', 'object.condo_id'], ['condo_id', '<>', null]],
                'onupdate'          => 'onupdateDocumentId'
            ],

            'document_link' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'usage'             => 'uri/url.relative',
                'description'       => 'URL for visualizing the document.',
                'function'          => 'calcDocumentLink',
            ],

            'document_type_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'documents\DocumentType',
                'description'       => 'Document type associated with the document.',
                'onupdate'          => 'onupdateDocumentTypeId',
                'dependents'        => ['document_type_code'],
                'default'           => 1
            ],

            'document_subtype_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'documents\DocumentSubtype',
                'description'       => 'Document subtype associated with the document.',
                'domain'            => ['document_type_id', '=', 'object.document_type_id'],
                'onupdate'          => 'onupdateDocumentSubtypeId',
            ],

            'document_type_code' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'relation'          => ['document_type_id' => 'code'],
                'store'             => true,
                'instant'           => true
            ],

            'has_document_json' => [
                'type'              => 'computed',
                'result_type'       => 'boolean',
                'relation'          => ['document_id' => 'has_document_json'],
                'store'             => false
            ],

            'supplier_id' => [
                'type'              => 'many2one',
                'description'       => "The supplier the document originates from.",
                'foreign_object'    => 'purchase\supplier\Supplier',
                'onupdate'          => 'onupdateSupplierId',
            ],

            'ownership_id' => [
                'type'              => 'many2one',
                'description'       => "The ownership that the owner refers to.",
                'foreign_object'    => 'realestate\ownership\Ownership',
                'domain'            => ['condo_id', '=', 'object.condo_id'],
                'onupdate'          => 'onupdateOwnershipId'
            ],

            'data' => [
                'type'              => 'binary',
                'description'       => 'Raw binary data of the uploaded document',
                'help'              => 'This field is meant to be used for the subsequent document creation, and is emptied once the document creation is confirmed.',
                'onupdate'          => 'onupdateData'
            ],

            'report_html' => [
                'type'              => 'string',
                'usage'             => 'text/html.medium',
                'description'       => 'Human readable descriptor of the processing result.'
            ],

            'is_rejected' => [
                'type'              => 'boolean',
                'description'       => 'Flag marking the document as rejected (invalid, incomplete, ...).',
                'default'           => false
            ],

            'has_warning' => [
                'type'              => 'boolean',
                'description'       => 'Flag marking the processing job with warning(s).',
                'default'           => false
            ],

            'has_analysis' => [
                'type'              => 'boolean',
                'description'       => 'Does the document have a JSON version of its content.',
                'default'           => false
            ],

            'has_target_object' => [
                'type'              => 'boolean',
                'description'       => 'Has the target entity been created (drafted).',
                'help'              => 'When the target entity is created (document_invoice_id, document_bank_statement_id, ...), this flag is automatically set to true.',
                'default'           => false
            ],

            // #todo - make a computed filed from a document_origin_id
            'document_origin_code' => [
                'type'              => 'string',
                'description'       => 'The channel the document originates from.',
                'selection'         => [
                    'manual_import',
                    'email',
                    'peppol',
                    'case_file'
                    //#todo - to complete
                ],
                'default'           => 'manual_import'
            ],

            'document_origin' => [
                'type'              => 'string',
                'description'       => 'The channel category the document originates from.',
                'selection'         => [
                    'manual',           // manual creation of the accounting document
                    'import',           // upload, email digestor, external source
                    // #todo - is this relevant (internal document do not require validation process / document will be directly created)
                    'internal'          // document produced by the software
                ],
                'default'           => 'import'
            ],

            'status' => [
                'type'              => 'string',
                'description'       => 'Current status of the job.',
                'selection'         => [
                    'created',
                    'assigned',
                    'completed',
                    'validated',
                    'integrated',
                    'cancelled',
                    'removed'
                ],
                'default'           => 'created'
            ],

            /*
                Fields below are links to possible documents being processed, depending on DocumentTypes (associated to a valid JSON schema)
                The information contained in document_json is used to complete these objects.
                In cases where they are not present, the user can add them manually.
            */

            'document_invoice_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\purchase\accounting\invoice\PurchaseInvoice',
                'visible'           => [['has_target_object', '=', true], ['document_type_code', '=', 'supplier_invoice']],
                'domain'            => [['condo_id', '=', 'object.condo_id'], ['supplier_id', '=', 'object.supplier_id']],
                'ondelete'          => 'null',
                'onupdate'          => 'onupdateDocumentInvoiceId'
            ],

            'document_bank_statement_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'finance\bank\BankStatement',
                'visible'           => [['has_target_object', '=', true], ['document_type_code', '=', 'bank_statement']],
                'domain'            => [['condo_id', '=', 'object.condo_id']],
                'ondelete'          => 'null',
                'onupdate'          => 'onupdateDocumentBankStatementId'
            ],

            // #todo - [...] to be completed according to document types that are supported by the DocumentProcess workflow

            // consumption_statement_id

            'alert' => [
                'type'              => 'computed',
                'usage'             => 'icon',
                'result_type'       => 'string',
                'description'       => 'Alert flag for the invoice.',
                'help'              => "Indicates if there is an issue with the invoice that needs attention, by providing an icon: info, warn, major, error.",
                'function'          => 'calcAlert',
                'store'             => true
            ]

        ];
    }

    public static function getWorkflow() {
        return [
            'created' => [
                'description' => 'Just imported document, waiting to be completed (manually or auto-analysis).',
                'icon'        => 'draw',
                'transitions' => [
                    'assign' => [
                        'description' => 'Mark the document as `assigned`.',
                        'onafter'     => 'onafterAssign',
                        'policies'    => ['can_assign'],
                        'status'      => 'assigned'
                    ],
                    /*
                    'cancel' => [
                        'description' => 'Cancel the processing (duplicate, invalid, complaint, ...).',
                        'policies'    => [],
                        'status'      => 'cancelled'
                    ]
                    */
                ]
            ],
            'assigned' => [
                'description' => 'Created and assigned document, waiting to be completed.',
                'icon'        => 'assignment_turned_in',
                'transitions' => [
                    'revert' => [
                        'description' => 'Revert the document to `created`.',
                        'onafter'     => 'onafterRevertFromAssigned',
                        'status'      => 'created'
                    ],
                    'complete' => [
                        'description' => 'Update the document to `completed`.',
                        'policies'    => ['is_complete', 'can_complete'],
                        'onafter'     => 'onafterCompleteFromAssigned',
                        'status'      => 'completed'
                    ],
                    'cancel' => [
                        'description' => 'Cancel the processing (duplicate, invalid, complaint, ...).',
                        'policies'    => ['can_cancel'],
                        'status'      => 'cancelled'
                    ]
                ]
            ],
            'completed' => [
                'description' => 'Completed document, waiting to be validated.',
                'icon'        => 'assignment',
                'transitions' => [
                    'revert' => [
                        'description' => 'Revert the document to `assigned`.',
                        'onafter'     => 'onafterRevertFromCompleted',
                        'status'      => 'assigned'
                    ],
                    'validate' => [
                        'description' => 'Update the document to `validated`.',
                        'policies'    => ['is_valid', 'can_validate'],
                        'onafter'     => 'onafterValidateFromCompleted',
                        'status'      => 'validated'
                    ],
                    'cancel' => [
                        'description' => 'Cancel the processing (duplicate, invalid, complaint, ...).',
                        'policies'    => ['can_cancel'],
                        'status'      => 'cancelled'
                    ]
                ]
            ],
            'validated' => [
                'description' => 'Validated document, waiting to be processed.',
                'icon'        => 'done',
                'transitions' => [
                    'revert' => [
                        'description' => 'Revert the document to `completed`.',
                        'onafter'     => 'onafterRevertFromValidated',
                        'status'      => 'completed'
                    ],
                    'cancel' => [
                        'description' => 'Cancel the processing (duplicate, invalid, complaint, ...).',
                        'policies'    => ['can_cancel'],
                        'status'      => 'cancelled'
                    ],
                    'integrate' => [
                        'description' => 'Update the document to `integrated`.',
                        'help'        => 'Integration is meant to be made automatically at the end of the workflow.',
                        'policies'    => [],
                        'onbefore'    => 'onbeforeIntegrate',
                        'onafter'     => 'onafterIntegrateFromValidated',
                        'status'      => 'integrated'
                    ]
                ]
            ],
            'integrated' => [
                'description' => 'Finalized document.',
                'icon'        => 'check_circle',
                'transitions' => [
                    'revert' => [
                        'description' => 'Revert the document to `validated`.',
                        'status'      => 'validated'
                    ]
                ]
            ],
            'cancelled' => [
                'description' => 'Document processing has been cancelled (manually or auto-analysis).',
                'icon'        => 'cancel',
                'transitions' => []
            ]
        ];
    }

    public static function getPolicies(): array {
        return [
            'can_perform_identification' => [
                'description' => 'Verifies that the state of the processing allows identification.',
                'function'    => 'policyCanPerformIdentification'
            ],
            'can_perform_extraction' => [
                'description' => 'Verifies that the state of the processing allows extraction.',
                'function'    => 'policyCanPerformExtraction'
            ],
            'can_perform_matching' => [
                'description' => 'Verifies that the state of the processing allows matching.',
                'function'    => 'policyCanPerformMatching'
            ],
            'can_perform_drafting' => [
                'description' => 'Verifies that the state of the processing allows drafting.',
                'function'    => 'policyCanPerformDrafting'
            ],
            'is_complete' => [
                'description' => 'Verifies that all requested information are present.',
                'function'    => 'policyIsComplete'
            ],
            'is_valid' => [
                'description' => 'Verifies that the document is valid, according to rules linked to document type.',
                'function'    => 'policyIsValid'
            ],
            'can_assign' => [
                'description' => 'Checks if the document can be switched to `assigned` status.',
                'function'    => 'policyCanAssign'
            ],
            'can_complete' => [
                'description' => 'Checks if the current user is permitted to confirm the document based on their roles.',
                'function'    => 'policyCanComplete'
            ],
            'can_validate' => [
                'description' => 'Checks if the current user is permitted to validate the document based on their roles.',
                'function'    => 'policyCanValidate'
            ],
            'can_remove' => [
                'description' => 'Checks if processing can be removed and if the current user is permitted to do it, based on their roles.',
                'function'    => 'policyCanRemove'
            ],
            'can_cancel' => [
                'description' => 'Checks if processing can be cancelled according to related accounting document.',
                'function'    => 'policyCanCancel'
            ]
        ];
    }

    public static function getActions() {
        return array_merge(parent::getActions(), [
            'perform_identification' => [
                'description'   => 'Attempt to identity document type and subtype.',
                'policies'      => ['can_perform_identification'],
                'function'      => 'doPerformIdentification'
            ],
            'perform_extraction' => [
                'description'   => 'Attempt to retrieve meta info of the document (based on document type).',
                'policies'      => ['can_perform_extraction'],
                'function'      => 'doPerformExtraction'
            ],
            'perform_matching' => [
                'description'   => 'Attempt to auto-link to other entities according to document meta data (cond_id, supplier_id).',
                'policies'      => ['can_perform_matching'],
                'function'      => 'doPerformMatching'
            ],
            'perform_drafting' => [
                'description'   => 'Attempt to populate the target Entity with the retrieved data.',
                'policies'      => ['can_perform_drafting'],
                'function'      => 'doPerformDrafting'
            ],
            'attempt_auto_draft' => [
                'description'   => 'Attempt to automatically retrieve info from the origin document (auto-completion).',
                'policies'      => [/*'can_attempt_auto_draft'*/],
                'function'      => 'doAttemptAutoDraft'
            ],
            'attempt_auto_assign' => [
                'description'   => 'Attempt to automatically assign the document process to an employee based on Role assignments.',
                'policies'      => [/*'can_attempt_auto_draft'*/],
                'function'      => 'doAttemptAutoAssign'
            ],
            'update_document_json' => [
                'description'   => 'Update the JSON representation of the target document.',
                'help'          => 'This is used for handling arbitrary changes to one or more fields (according to JSON schema) when encoding targeted documents (e.g. purchase invoice).',
                // #todo - add policy - can only be performed while document is at 'completion' stage (created, assigned, completed)
                'policies'      => [],
                'function'      => 'doUpdateDocumentJson'
            ],
            'remove' => [
                'description'   => 'Remove the document processing.',
                'policies'      => ['can_remove'],
                'function'      => 'doRemove'
            ],
        ]);
    }

    protected static function onupdateDocumentInvoiceId($self) {
        $self->read(['document_invoice_id']);
        foreach($self as $id => $documentProcess) {
            self::id($id)->update(['has_target_object' => (bool) $documentProcess['document_invoice_id']]);
        }
    }

    protected static function onupdateDocumentBankStatementId($self) {
        $self->read(['document_bank_statement_id']);
        foreach($self as $id => $documentProcess) {
            self::id($id)->update(['has_target_object' => (bool) $documentProcess['document_bank_statement_id']]);
        }
    }

    /**
     * Sync assigned employee id and document processing status towards targeted objects
     */
    protected static function onupdateAssignedEmployeeId($self) {
        $self->read(['status', 'has_target_object', 'assigned_employee_id', 'document_bank_statement_id', 'document_invoice_id']);
        foreach($self as $id => $documentProcess) {
            if(!$documentProcess['has_target_object']) {
                continue;
            }
            if($documentProcess['document_bank_statement_id']) {
                BankStatement::id($documentProcess['document_bank_statement_id'])
                    ->update([
                            'assigned_employee_id'      => $documentProcess['assigned_employee_id'],
                            'document_process_status'   => $documentProcess['status']
                        ]);
            }
            if($documentProcess['document_invoice_id']) {
                PurchaseInvoice::id($documentProcess['document_invoice_id'])
                    ->update([
                            'assigned_employee_id'      => $documentProcess['assigned_employee_id'],
                            'document_process_status'   => $documentProcess['status']
                        ]);
            }
        }
    }

    protected static function onupdateDocumentId($self) {
        $self->read(['document_id']);
        foreach($self as $id => $documentProcess) {
            if(!$documentProcess['document_id']) {
                continue;
            }

            // assign back document to the process
            Document::id($documentProcess['document_id'])->update(['document_process_id' => $id]);

            // attempt to auto complete the processing
            $self
                ->do('attempt_auto_assign')
                ->do('attempt_auto_draft');
        }
    }

    protected static function policyCanAssign($self) {
        $result = [];
        $self->read(['condo_id', 'document_type_id']);

        foreach($self as $id => $documentProcess) {
            if(!isset($documentProcess['condo_id'])) {
                $result[$id] = [
                    'missing_condo' => 'Missing condominium for this document process.'
                ];
            }
            if(!isset($documentProcess['document_type_id'])) {
                $result[$id] = [
                    'missing_document_type' => 'Missing document type for this document process.'
                ];
            }
        }
        return $result;
    }


    protected static function policyCanRemove($self, $auth): array {
        $result = [];
        $self->read([
            'has_target_object',
            'document_type_code',
            'document_invoice_id' => ['status'],
            'document_bank_statement_id' => ['status']
        ]);
        foreach($self as $id => $documentProcess) {

            // no target object: removal always allowed
            if(!$documentProcess['has_target_object']) {
                continue;
            }

            switch($documentProcess['document_type_code']) {

                case 'supplier_invoice':

                    if($documentProcess['document_invoice_id']) {
                        $result[$id] = [
                            'existing_target_invoice' =>
                            'Document Processing cannot be removed while linked invoice still exists.'
                        ];
                    }

                    break;

                case 'bank_statement':

                    if($documentProcess['document_bank_statement_id']) {
                        $result[$id] = [
                            'existing_target_statement' =>
                            'Document Processing cannot be removed while linked bank statement still exists.'
                        ];
                    }

                    break;

                default:
                    // other document types: safe fallback
                    $result[$id] = [
                        'existing_target_unknown' =>
                        "Document type '{$documentProcess['document_type_code']}' does not support removal yet."
                    ];

            }

        }
        return $result;
    }

    /**
     * #memo - target accounting document must always be cancelled first
     */
    protected static function policyCanCancel($self): array {
        $result = [];

        $self->read([
            'has_target_object',
            'document_type_code',
            'document_invoice_id' => ['status'],
            'document_bank_statement_id' => ['status']
        ]);

        foreach($self as $id => $documentProcess) {

            // no target object: cancellation always allowed
            if(!$documentProcess['has_target_object']) {
                continue;
            }

            switch($documentProcess['document_type_code']) {

                case 'supplier_invoice':

                    if($documentProcess['document_invoice_id'] && !in_array($documentProcess['document_invoice_id']['status'], ['proforma', 'cancelled'], true)) {
                        $result[$id] = [
                            'invalid_target_status' =>
                            'Processing cannot be cancelled while linked invoice is not cancelled.'
                        ];
                    }

                    break;

                case 'bank_statement':

                    if($documentProcess['document_bank_statement_id'] && !in_array($documentProcess['document_bank_statement_id']['status'], ['proforma', 'cancelled'], true)) {
                        $result[$id] = [
                            'invalid_target_status' =>
                            'Processing cannot be cancelled while linked bank statement is not cancelled.'
                        ];
                    }

                    break;

                default:
                    // other document types: safe fallback
                    $result[$id] = [
                        'unsupported_document_type' =>
                        "Document type '{$documentProcess['document_type_code']}' does not support cancellation yet."
                    ];

            }
        }

        return $result;
    }

    /**
     * #todo - vérifier que l'utilisateur a le rôle requis (basé sur
     * les rôles définis pour le DocumentType) pour l'étape "validation"
     *
     */
    protected static function policyCanValidate($self, $auth): array {
        $result = [];
        $user_id = $auth->userId();

        $authorized_roles = ['director', 'manager', 'accountant', 'condo_manager'];
        $roles_ids = Role::search(['code', 'in', $authorized_roles])->ids();

        $self->read(['condo_id']);

        foreach($self as $id => $documentProcess) {
            // check if user has an assignment for this role on the targeted condo_id
            // #memo - if $condo_id is null, it will fetch global entry, if any (i.e. the user has the role for any condo)
            $assignments_ids = RoleAssignment::search([
                    [
                        ['user_id', '=', $user_id],
                        ['role_id', 'in', $roles_ids],
                        ['condo_id', '=', $documentProcess['condo_id']]
                    ],
                    [
                        ['user_id', '=', $user_id],
                        ['role_id', 'in', $roles_ids],
                        ['condo_id', '=', null]
                    ]
                ])
                ->ids();
            if(!count($assignments_ids)) {
                $result[$id] = [
                    'not_allowed' => 'User has none of allowed roles.'
                ];
            }
        }
        return $result;
    }

    /**
     * #todo - verifier que l'utilisateur a un rôle qui permet de marquer le DOC comme completed
     */
    protected static function policyCanComplete($self): array {
        $result = [];
        $authorized_roles = ['director', 'accountant', 'condo_manager'];

        return $result;
    }

    public static function candelete($self) {
        $self->read(['status', 'has_target_object', 'document_id']);
        foreach($self as $documentProcess) {
            if(!in_array($documentProcess['status'], ['created', 'assigned'])) {
                return ['status' => ['non_removable' => 'Non-draft document processing cannot be deleted.']];
            }
            if($documentProcess['document_id']) {
                return ['document_id' => ['non_removable' => 'Document processing linked to an origin document cannot be deleted.']];
            }
            if($documentProcess['has_target_object']) {
                return ['has_target_object' => ['non_removable' => 'Document processing with target object cannot be deleted.']];
            }
        }
        return parent::candelete($self);
    }

    protected static function policyCanPerformIdentification($self): array {
        $result = [];
        $self->read(['status']);
        foreach($self as $id => $documentProcess) {
            // #memo - we must allow assigning document_type_id manually
            if($documentProcess['status'] != 'created') {
                $result[$id] = [
                    'invalid_status' => 'Document type has already been identified.'
                ];
                continue;
            }
        }
        return $result;
    }

    protected static function policyCanPerformExtraction($self): array {
        $result = [];
        $self->read(['status', 'document_id' => ['has_document_json']]);
        foreach($self as $id => $documentProcess) {
            if(!in_array($documentProcess['status'], ['created', 'assigned'])) {
                $result[$id] = [
                    'invalid_status_step' => 'Document has cannot be automatically modified anymore.'
                ];
                continue;
            }
            if($documentProcess['document_id']['has_document_json']) {
                $result[$id] = [
                    'document_has_json' => 'Document has already been extracted.'
                ];
                continue;
            }

        }
        return $result;
    }

    protected static function policyCanPerformMatching($self): array {
        $result = [];
        $self->read(['status']);
        foreach($self as $id => $documentProcess) {
            if(!in_array($documentProcess['status'], ['created', 'assigned'])) {
                $result[$id] = [
                    'invalid_status' => 'Document has cannot be automatically modified anymore.'
                ];
                continue;
            }
        }
        return $result;
    }

    protected static function policyCanPerformDrafting($self): array {
        $result = [];
        $self->read(['condo_id', 'supplier_id', 'document_type_code', 'document_type_id', 'document_subtype_id', 'has_target_object']);

        foreach($self as $id => $documentProcess) {

            if($documentProcess['has_target_object']) {
                $result[$id] = [
                    'existing_target' => 'Target document has already been created.'
                ];
                continue;
            }
            if(!isset($documentProcess['condo_id'])) {
                $result[$id] = [
                    'missing_condo_id' => 'Condominium is not provided.'
                ];
                continue;
            }
            if(!isset($documentProcess['supplier_id'])) {
                $result[$id] = [
                    'missing_supplier_id' => 'Supplier is not provided.'
                ];
                continue;
            }
            if(!isset($documentProcess['document_type_id'])) {
                $result[$id] = [
                    'missing_document_type_id' => 'Document type is unknown.'
                ];
                continue;
            }

            $suppliership = Suppliership::search([['condo_id', '=', $documentProcess['condo_id']], ['supplier_id', '=', $documentProcess['supplier_id']]])->first();
            if(!$suppliership) {
                $result[$id] = [
                    'missing_suppliership' => 'No Suppliership set for condominium with assigned supplier.'
                ];
                continue;
            }

            // #todo - to complete
            $is_recording_rule_mandatory = in_array($documentProcess['document_type_code'], ['supplier_invoice']);

            // #memo - recording rules might not be mandatory
            /*
            // #todo - a recording rule might be missing
            if($is_recording_rule_mandatory) {
                $rules_ids = RecordingRule::search([
                        ['condo_id', '=', $documentProcess['condo_id']],
                        ['document_type_id', '=', $documentProcess['document_type_id']]
                    ])
                    ->ids();
                if(count($rules_ids) <= 0) {
                    $result[$id] = [
                        'no_rule_match' => 'No rule are available for the document type.'
                    ];
                    continue;
                }
            }
            */

        }
        return $result;
    }

    /**
     * Check that all required information in order to apply recording rules are present.
     * We use the JSON schema associated with the document to validate data consistency and completeness.
     *
     * #memo - this still does not guarantee that information is accurate
     *
     */
    protected static function policyIsComplete($self): array {
        $result = [];
        $self->read(['status', 'document_type_id' => ['json_schema'], 'document_subtype_id', 'document_id' => ['document_json']]);
        foreach($self as $id => $documentProcess) {
            if(!isset($documentProcess['document_id'])) {
                // missing document
                $result[$id] = [
                    'missing_document' => 'Missing document.'
                ];
            }
            if(!isset($documentProcess['document_type_id'])) {
                // missing document type
                $result[$id] = [
                    'missing_document_type' => 'Missing document type.'
                ];
                continue;
            }
            if(!isset($documentProcess['document_type_id']['json_schema'])) {
                // missing document schema
                $result[$id] = [
                    'invalid_document_type' => 'Missing document schema.'
                ];
                continue;
            }
            if(!isset($documentProcess['document_id']['document_json'])) {
                // missing document json
                $result[$id] = [
                    'missing_document_json' => 'Missing document JSON payload.'
                ];
                continue;
            }
            try {
                // validate the document JSON using the schema associated to the document type, including values format and requested properties
                $data = \eQual::run('get', 'json-validate', ['json' => $documentProcess['document_id']['document_json'], 'schema_id' => $documentProcess['document_type_id']['json_schema']]);
                if(isset($data['errors']) && count($data['errors'])) {
                    $result[$id] = [
                        'invalid_document' => $data['errors']
                    ];
                    continue;
                }
            }
            catch(\Exception $e) {
                trigger_error("APP::unable to validate JSON :" . $e->getMessage(), EQ_REPORT_WARNING);
                $result[$id] = [
                    'document_validation_error' => 'Unable to validate document.'
                ];
            }
        }
        return $result;
    }


    /**
     * Check that all information required in order to perform the "recording" (i.e. creation of a proforma resource)
     * are present and consistent with the logic associated to the document type.
     */
    protected static function policyIsValid($self): array {
        $result = [];
        $self->read(['status', 'document_type_id' => ['json_schema'], 'document_subtype_id', 'document_id' => ['document_json']]);
        // #todo - use ValidationRule based on document_type
        // as a first draft, we use the same check as for completeness (`policyIsComplete`)
        foreach($self as $id => $documentProcess) {
            if(!isset($documentProcess['document_id'])) {
                // missing document
                $result[$id] = [
                    'invalid_document' => 'Missing document'
                ];
            }
            if(!isset($documentProcess['document_type_id'])) {
                // missing document type
                $result[$id] = [
                    'invalid_document' => 'Missing document type'
                ];
                continue;
            }
            if(!isset($documentProcess['document_type_id']['json_schema'])) {
                // missing document schema
                $result[$id] = [
                    'invalid_document' => 'Missing document schema'
                ];
                continue;
            }
            if(!isset($documentProcess['document_id']['document_json'])) {
                // missing document json
                $result[$id] = [
                    'invalid_document' => 'Missing document json payload'
                ];
                continue;
            }
            try {
                $data = \eQual::run('get', 'json-validate', ['json' => $documentProcess['document_id']['document_json'], 'schema_id' => $documentProcess['document_type_id']['json_schema']]);
                if(isset($data['errors']) && count($data['errors'])) {
                    $result[$id] = [
                        'invalid_document' => $data['errors_string']
                    ];
                    // #todo - append errors to log
                    continue;
                }
            }
            catch(\Exception $e) {
                trigger_error("APP::unable to validate JSON :" . $e->getMessage(), EQ_REPORT_WARNING);
            }
        }
        return $result;
    }

    public static function onbeforeRecord($self) {
    }

    /**
     * Create accounting entries according to linked document
     */
    public static function onbeforeIntegrate($self) {
        // #todo - to complete according to document types
        $self->read(['document_type_code', 'document_invoice_id' => ['status'], 'document_bank_statement_id' => ['status']]);
        foreach($self as $id => $documentProcess) {
            switch($documentProcess['document_type_code']) {
                case 'supplier_invoice':
                    if($documentProcess['document_invoice_id']['status'] === 'proforma') {
                        PurchaseInvoice::id($documentProcess['document_invoice_id']['id'])->transition('post');
                    }
                    break;
                case 'bank_statement':
                    if($documentProcess['document_bank_statement_id']['status'] === 'proforma') {
                        BankStatement::id($documentProcess['document_bank_statement_id']['id'])->transition('post');
                    }
                    break;
                // #todo - add other document types
                default:
                    trigger_error("APP::onbeforeIntegrate - Document type {$documentProcess['document_type_code']} is not supported for integration.", EQ_REPORT_WARNING);
                    break;
            }
        }
    }

    /**
     * Handle data update (i.e. file upload).
     * This method is used to:
     *  - create the document based on received data
     *  - and initiate the processing.
     */
    protected static function onupdateData($self) {
        $self->read(['name', 'data', 'document_type_id', 'document_subtype_id']);
        foreach($self as $id => $documentProcess) {
            // create a new document
            // #memo - at this stage the Document remains local (no UUID), an attempt to push to EDMS instance will be performed after assignment of condo_id, if matching succeeds
            $document = Document::create([
                    'name'                  => $documentProcess['name'],
                    'data'                  => $documentProcess['data'],
                    'is_origin'             => true,
                    'is_source'             => true,
                    'document_type_id'      => $documentProcess['document_type_id'],
                    'document_subtype_id'   => $documentProcess['document_subtype_id'],
                ])
                ->first();
            // remove data from current object (to avoid data redundancy)
            self::id($id)
                ->update([
                    // #memo - this will trigger onupdateDocumentId, and subsequent auto-completion process
                    'document_id' => $document['id'],
                    'data'        => null
                ]);
        }

    }


    /**
    * This is normally done upon creation: thereafter (except in special cases), condo_id is typically updated via the target object.
     * When condo_id is changed, attempt to auto-assign the assigned_employee_id
     */
    protected static function onupdateCondoId($self) {
        $self->read(['condo_id', 'document_id']);
        foreach($self as $id => $documentProcess) {
            if(isset($documentProcess['document_id'])) {
                Document::id($documentProcess['document_id'])->update(['condo_id' => $documentProcess['condo_id']]);
            }
        }
    }

    protected static function onupdateDocumentTypeId($self) {
        $self->read(['document_type_id', 'document_id']);
        foreach($self as $id => $documentProcess) {
            if(isset($documentProcess['document_id'])) {
                Document::id($documentProcess['document_id'])
                    ->update(['document_type_id' => $documentProcess['document_type_id']]);
            }
        }

        // #memo - for now we leave this as manual action
        /*
        try {
            // document_type has changed, re-attempt to extract data
            $self->do('perform_extraction');
        }
        catch(\Exception $d) {
        }
        */
    }

    protected static function onupdateDocumentSubtypeId($self) {
        $self->read(['document_subtype_id', 'document_id']);
        foreach($self as $id => $documentProcess) {
            if(isset($documentProcess['document_id'])) {
                Document::id($documentProcess['document_id'])->update(['document_subtype_id' => $documentProcess['document_subtype_id']]);
            }
        }
    }

    protected static function onupdateSupplierId($self) {
        $self->read(['supplier_id', 'document_id']);
        foreach($self as $id => $documentProcess) {
            if(isset($documentProcess['document_id'])) {
                Document::id($documentProcess['document_id'])->update(['supplier_id' => $documentProcess['supplier_id']]);
            }
        }
    }

    protected static function onupdateOwnershipId($self) {
        $self->read(['ownership_id', 'document_id']);
        foreach($self as $id => $documentProcess) {
            if(isset($documentProcess['document_id'])) {
                Document::id($documentProcess['document_id'])->update(['ownership_id' => $documentProcess['ownership_id']]);
            }
        }
    }

    /**
     * DocumentProcess is used to upload and create a new Document.
     * We rely on the same strategy than regular Document upload, by receiving document meta from UI with onchange event.
     */
    public static function onchange($event, $values) {
        $result = [];

        if(isset($event['data']['name'])) {
            $result['name'] = $event['data']['name'];
        }

        return $result;
    }

    protected static function doAttemptAutoAssign($self) {
        $self->read([
                'status', 'report_html',
                'condo_id' => ['id', 'name'],
                'document_type_id' => ['id', 'name'],
                'document_id' => ['creator']
            ]);

        foreach($self as $id => $documentProcess) {
            if(!$documentProcess['document_id']) {
                continue;
            }
            $logs = [];

            if(strlen($documentProcess['report_html']) > 0) {
                $logs[] = "";
            }

            $logs[] = "<b>Employee Assignment</b>";

            // attempt to retrieve the employee the Document Processing must be assigned to
            $employee_id = null;

            if($documentProcess['document_type_id']) {

                $documentAssignmentRule = DocumentAssignmentRule::search([
                        ['process_step', '=', $documentProcess['status']],
                        ['document_type_id', '=', $documentProcess['document_type_id']['id']]
                    ])
                    ->read(['role_id' => ['id', 'name']])
                    ->first();

                if($documentAssignmentRule && $documentProcess['condo_id']) {
                    $roleAssignment = RoleAssignment::search([
                            ['condo_id', '=', $documentProcess['condo_id']['id']],
                            ['role_id', '=', $documentAssignmentRule['role_id']['id']]
                        ])
                        ->read(['employee_id' => ['id', 'name']])
                        ->first();

                    if($roleAssignment) {
                        $employee_id = $roleAssignment['employee_id']['id'];
                        $logs[] = "Role Assignment retrieved for step `" . htmlspecialchars((string) $documentProcess['status']) . "` on doc type `" . htmlspecialchars((string) $documentProcess['document_type_id']['name']) . "` with role `" . htmlspecialchars((string) $documentAssignmentRule['role_id']['name']) . "` on condo `" . htmlspecialchars((string) $documentProcess['condo_id']['name']) . "`";
                    }
                }
            }

            if(!$employee_id) {
                // by default use `document_dispatch_officer`, if set
                $roleAssignment = RoleAssignment::search([
                        ['condo_id', '=', null],
                        ['role_code', '=', 'document_dispatch_officer']
                    ])
                    ->read(['employee_id' => ['id', 'name']])
                    ->first();
                if($roleAssignment && $roleAssignment['employee_id']) {
                    $employee_id = $roleAssignment['employee_id']['id'];
                    $logs[] = "Global Role Assignment retrieved for `document_dispatch_officer`: " . htmlspecialchars((string) $roleAssignment['employee_id']['name']);
                }
                // fallback to employee relating to current user (if set)
                else {
                    $identity = Identity::search(['user_id', '=', $documentProcess['document_id']['creator']])
                        ->read(['employee_id' => ['id', 'name']])
                        ->first();
                    if($identity && $identity['employee_id']) {
                        $employee_id = $identity['employee_id']['id'];
                        $logs[] = "No Assignment retrieved, fallback to `creator` of the document: " . htmlspecialchars((string) $identity['employee_id']['name']);
                    }
                }
            }

            if($employee_id) {
                $report_html = $documentProcess['report_html'] . implode("<br />", $logs);
                // #memo - this will update assigned_employee_id on target objects via onupdateAssignedEmployeeId
                self::id($id)->update([
                        'assigned_employee_id'  => $employee_id,
                        'report_html'           => $report_html
                    ]);
            }
        }
    }

    protected static function doAttemptAutoDraft($self, $dispatch) {
        // #todo - check if completion.auto enabled
        $self->read(['status', 'report_html', 'document_id' => ['id', 'hash_sha256']]);

        $processable_ids = [];
        foreach($self as $id => $documentProcess) {
            $has_duplicate = false;

            if($documentProcess['status'] !== 'created') {
                $processable_ids[] = $id;
                continue;
            }

            if($documentProcess['document_id'] && $documentProcess['document_id']['hash_sha256']) {
                $existingDocuments = Document::search([
                        ['id', '<>', $documentProcess['document_id']['id']],
                        ['hash_sha256', '=', $documentProcess['document_id']['hash_sha256']]
                    ])
                    ->read(['document_process_id' => ['status']]);

                foreach($existingDocuments as $existingDocument) {
                    if(
                        isset($existingDocument['document_process_id']['status'])
                        && !in_array($existingDocument['document_process_id']['status'], ['cancelled', 'removed'], true)
                    ) {
                        $has_duplicate = true;
                        break;
                    }
                }
            }

            if(!$has_duplicate) {
                $dispatch->cancel('documents.import.duplicate_document', 'documents\processing\DocumentProcess', $id);
                $processable_ids[] = $id;
                continue;
            }

            $dispatch->dispatch('documents.import.duplicate_document', 'documents\processing\DocumentProcess', $id, 'important');

            $report_html = $documentProcess['report_html'] ?? '';
            if(strlen($report_html) > 0) {
                $report_html .= '<br />';
            }
            $report_html .= '<b>Interruption</b><br />Process interrupted: duplicate document already imported.';

            self::id($id)
                ->update(['report_html' => $report_html])
                ->do('remove', ['delete_document' => true]);
        }

        if(count($processable_ids) <= 0) {
            return;
        }

        $self = self::ids($processable_ids);

        try {
            $self
                ->do('perform_identification')
                ->do('perform_extraction')
                ->do('perform_matching');
        }
        catch(\Exception $e) {
            // do not interrupt - Documents might not be automatically analyzed
            // at early stage, user is allowed to manually encode data
            trigger_error("APP::issue in doAttemptAutoDraft preliminary tasks (might be normal)" . $e->getMessage(), EQ_REPORT_INFO);
        }

        try {
            foreach($self as $id => $documentProcess) {
                $dispatch->cancel('documents.import.existing_target', 'documents\processing\DocumentProcess', $id);
                $dispatch->cancel('documents.import.missing_condo_id', 'documents\processing\DocumentProcess', $id);
                $dispatch->cancel('documents.import.missing_supplier_id', 'documents\processing\DocumentProcess', $id);
                $dispatch->cancel('documents.import.missing_document_type_id', 'documents\processing\DocumentProcess', $id);
                $dispatch->cancel('documents.import.missing_suppliership', 'documents\processing\DocumentProcess', $id);
            }

            $self
                ->do('perform_drafting');
        }
        catch(\Exception $e) {
            // do not interrupt - Documents might not be automatically analyzed
            // at early stage, user is allowed to manually encode data
            trigger_error("APP::issue in doAttemptAutoDraft tasks" . $e->getMessage(), EQ_REPORT_WARNING);

            // one of the required constraint was not met
            $errors = unserialize($e->getMessage());

            // logs specific errors to ease debugging
            if(isset($errors['can_perform_drafting'])) {
                foreach($errors['can_perform_drafting'] as $error_id => $error_message) {
                    foreach($self as $id => $documentProcess) {
                        switch($error_id) {
                            case 'existing_target':
                                $dispatch->dispatch('documents.import.existing_target', 'documents\processing\DocumentProcess', $id, 'important');
                                break;
                            case 'missing_condo_id':
                                $dispatch->dispatch('documents.import.missing_condo_id', 'documents\processing\DocumentProcess', $id, 'important');
                                break;
                            case 'missing_supplier_id':
                                $dispatch->dispatch('documents.import.missing_supplier_id', 'documents\processing\DocumentProcess', $id, 'important');
                                break;
                            case 'missing_document_type_id':
                                $dispatch->dispatch('documents.import.missing_document_type_id', 'documents\processing\DocumentProcess', $id, 'important');
                                break;
                            case 'missing_suppliership':
                                $dispatch->dispatch('documents.import.missing_suppliership', 'documents\processing\DocumentProcess', $id, 'important');
                                break;
                                // compte bancaire fournisseur
                        }
                    }
                }
            }
        }
    }

    protected static function doRemove($self, $values = []) {
        $self->read(['has_target_object', 'document_id']);
        foreach($self as $id => $documentProcess) {
            if($documentProcess['has_target_object']) {
                continue;
            }
            self::id($id)->update(['status' => 'removed']);

            if(($values['delete_document'] ?? false) && $documentProcess['document_id']) {
                Document::id($documentProcess['document_id'])->delete(true);
                self::id($id)->update(['document_id' => null]);
            }
        }
    }

    /**
     * This method is called from the targeted objects, providing a map of values updates.
     * No consistency check is performed here.
     */
    protected static function doUpdateDocumentJson($self, $values) {
        $self->read(['status', 'document_id' => ['has_document_json', 'document_json']]);

        $isList = function (array $array): bool {
            if ($array === []) {
                return true;
            }
            return array_keys($array) === range(0, count($array) - 1);
        };

        $recursiveUpdate = function(array &$data, array $updates) use (&$recursiveUpdate, $isList) {
            foreach($updates as $key => $value) {
                // #memo - we don't check validity at this point
                /*
                if(!array_key_exists($key, $data)) {
                    trigger_error("APP::property $key does not exist in document JSON", E_USER_WARNING);
                    throw new \Exception('invalid_document_json_field', EQ_ERROR_INVALID_PARAM);
                }
                */

                // Both sides are arrays
                if(
                    is_array($value)
                    && isset($data[$key])
                    && is_array($data[$key])
                ) {
                    // JSON array (numeric keys) -> replace
                    if($isList($value)) {
                        $data[$key] = $value;
                    }
                    // JSON object (string keys) -> recursive merge
                    else {
                        $recursiveUpdate($data[$key], $value);
                    }
                }
                // Scalar or new key
                else {
                    $data[$key] = $value;
                }

                if(is_array($value) && is_array($data[$key])) {
                    $recursiveUpdate($data[$key], $value);
                }
                else {
                    $data[$key] = $value;
                }
            }
        };

        foreach($self as $id => $documentProcess) {
            if(!in_array($documentProcess['status'], ['created', 'assigned'])) {
                trigger_error("APP::Update skipped for document process already encoded.", EQ_REPORT_INFO);
                continue;
            }
            if(!$documentProcess['document_id']) {
                throw new \Exception('missing_document_id', EQ_ERROR_INVALID_PARAM);
            }
            if(!$documentProcess['document_id']['has_document_json']) {
                throw new \Exception('missing_document_json', EQ_ERROR_INVALID_PARAM);
            }
            $data = json_decode($documentProcess['document_id']['document_json'], true);

            if(!is_array($data)) {
                throw new \Exception('invalid_document_json', EQ_ERROR_INVALID_PARAM);
            }

            $recursiveUpdate($data, $values);

            Document::id($documentProcess['document_id']['id'])->update(['document_json' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)]);
        }
    }

    protected static function doPerformIdentification($self) {
        $self->read(['document_id', 'report_html']);
        foreach($self as $id => $documentProcess) {
            $values = [];
            $logs = [];

            if(strlen($documentProcess['report_html']) > 0) {
                $logs[] = "";
            }

            $logs[] = "<b>Identification</b>";

            $report_html = $documentProcess['report_html'];

            $identification = \eQual::run('get', 'documents_processing_identify', ['id' => $documentProcess['document_id']]);

            if(isset($identification['document_type']['id'])) {
                $values['document_type_id'] = $identification['document_type']['id'];
                $logs[] = "Retrieved document type: " . htmlspecialchars((string) $identification['document_type']['code']);

                if(isset($identification['document_subtype']['id'])) {
                    $values['document_subtype_id'] = $identification['document_subtype']['id'];
                    $logs[] = "Retrieved document sub-type: " . htmlspecialchars((string) $identification['document_subtype']['code']);
                }
            }

            if(isset($identification['condominium']['id'])) {
                $values['condo_id'] = $identification['condominium']['id'];
                $logs[] = "Retrieved condominium: " . htmlspecialchars((string) $identification['condominium']['name']);
            }

            if(strlen($report_html) > 0) {
                $logs[] = "";
            }

            $values['report_html'] = $report_html . implode("<br />", $logs);

            self::id($id)->update($values);
        }
    }

    protected static function doPerformExtraction($self) {
        $self->read(['document_type_id' => ['code', 'json_schema'], 'document_id', 'report_html']);

        foreach($self as $id => $documentProcess) {
            if(!$documentProcess['document_id']) {
                continue;
            }

            if(!$documentProcess['document_type_id']) {
                continue;
            }

            $values = [];
            $logs = [];
            $logs[] = "<b>Extraction</b>";

            // extract data based on document type
            try {
                switch($documentProcess['document_type_id']['code']) {
                    case 'supplier_invoice':
                        $data = \eQual::run('get', 'documents_processing_PurchaseInvoice_extract', ['document_id' => $documentProcess['document_id']]);
                        break;
                    case 'bank_statement':
                        $data = \eQual::run('get', 'documents_processing_BankStatement_extract', ['document_id' => $documentProcess['document_id']]);
                        if(!is_array($data)) {
                            trigger_error("APP::unexpected bank statement returned as a non-array for process {$id} ({$documentProcess['document_type_id']['code']})", EQ_REPORT_WARNING);
                            throw new \Exception('invalid_document', EQ_ERROR_INVALID_PARAM);
                        }
                        if(count($data) > 1) {
                            trigger_error("APP::unexpected bank statement returned with more than one statement for process {$id} ({$documentProcess['document_type_id']['code']})", EQ_REPORT_WARNING);
                            // #memo - file holding several bank statements
                            throw new \Exception('invalid_document', EQ_ERROR_INVALID_PARAM);
                        }
                        $data = current($data);
                        break;
                    default:
                        throw new \Exception('unsupported_document_type', EQ_ERROR_INVALID_PARAM);
                }

                if(!empty($data)) {
                    // #memo - we don't need strict validation here:
                    //     at this stage we're only interested in raw data, but we must ensure structure is consistent
                    $validation = \eQual::run('get', 'json-validate', [
                            'json'      => json_encode($data),
                            'schema_id' => $documentProcess['document_type_id']['json_schema'],
                            'strict'    => false
                        ]);

                    if(isset($validation['errors']) && count($validation['errors'])) {
                        foreach((array) $validation['errors'] as $section => $errors) {
                            foreach($errors as $error) {
                                $logs[] = htmlspecialchars((string) $error);
                            }
                        }
                        ob_start();
                        print_r($validation['errors']);
                        $out = ob_get_clean();
                        trigger_error("APP::received validation errors for process {$id} ({$documentProcess['document_type_id']['code']}): " . $out, EQ_REPORT_WARNING);
                        throw new \Exception('invalid_document_data', EQ_ERROR_INVALID_PARAM);
                    }

                    // log extraction result
                    $schema = \eQual::run('get', 'json-schema', ['id' => $documentProcess['document_type_id']['json_schema']]);
                    $logs = array_merge($logs, ['Data retrieved from document descriptor:'], self::computeLogsFromSchema($schema['properties'] ?? [], $data));

                    // #memo - document_json is meant to receive a JSON representation of the content, according to schema, and independent from origin (ex.: parsed Mindee, parsed UBL, ...)
                    $doc_values = [
                            'document_json' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                        ];

                    Document::id($documentProcess['document_id'])->update($doc_values);
                }
                else {
                    throw new \Exception('empty_document_descriptor', EQ_ERROR_UNKNOWN);
                }
            }
            catch(\Exception $e) {
                // unexpected error
                $message = $e->getMessage();

                if(strlen($message) > 200) {
                    $message = substr($message, 0, 197) . '...';
                }

                $logs[] = "Extraction error : " . htmlspecialchars((string) $message);
                $logs[] = "Non supported document type (`" . htmlspecialchars((string) $documentProcess['document_type_id']['code']) . "`) or Document does not match expected format.";
                trigger_error("APP::unable to extract document for process {$id} ({$documentProcess['document_type_id']['code']}): " . $e->getMessage(), EQ_REPORT_WARNING);
                $logs[] = "Attempting to fall back to default document descriptor.";

                $data = [];

                // extraction failed : populate with empty document_json descriptor
                switch($documentProcess['document_type_id']['code']) {
                    case 'supplier_invoice':
                        $data = \eQual::run('get', 'documents_processing_PurchaseInvoice_empty');
                        break;
                    case 'bank_statement':
                        $data = \eQual::run('get', 'documents_processing_BankStatement_empty');
                }

                // #memo - document_json is meant to receive a JSON representation of the content, according to schema, and independent from origin (ex.: parsed Mindee, parsed UBL, ...)
                $doc_values = [
                        'document_json' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
                    ];

                Document::id($documentProcess['document_id'])->update($doc_values);
            }

            $report_html = $documentProcess['report_html'];
            if(strlen($report_html) > 0) {
                $logs [] = "";
            }

            $values['report_html'] = $report_html . implode("<br />", $logs);

            self::id($id)->update($values);
        }

    }

    /**
     * Attempts auto-linking to other entities according to document meta data.
     *
     *
     * For Document         -> condo_id
     * For DocumentProcess  -> condo_id, supplier_id
     *
     */
    protected static function doPerformMatching($self) {
        $self->read(['condo_id', 'supplier_id', 'report_html', 'document_type_code', 'document_id' => ['id', 'content_type', 'document_json']]);

        foreach($self as $id => $documentProcess) {
            if(!$documentProcess['document_id']) {
                continue;
            }

            $logs = [];
            $logs[] = "<b>Matching</b>";
            $values = [
                    'condo_id'          => $documentProcess['condo_id'],
                    'supplier_id'       => $documentProcess['supplier_id'],
                    'has_analysis'      => true
                ];

            try {

                // updates for the Document
                $doc_values = [];

                $data = json_decode($documentProcess['document_id']['document_json'], true);

                switch($documentProcess['document_type_code']) {
                    case 'supplier_invoice':
                        $logs[] = "attempting to match invoice data";

                        // attempt to retrieve supplier
                        if(!$values['supplier_id']) {
                            if(isset($data['supplier']['vat_id']) && strlen($data['supplier']['vat_id']) > 0) {
                                $suppliers_ids = Supplier::search(['vat_number', '=', $data['supplier']['vat_id']])->ids();
                                if(count($suppliers_ids)) {
                                    $values['supplier_id'] = current($suppliers_ids);
                                    $logs[] = "supplier_id retrieved from VAT ID '" . htmlspecialchars((string) $data['supplier']['vat_id']) . "'";
                                }
                            }
                        }
                        if(!$values['supplier_id']) {
                            if(isset($data['supplier']['name']) && strlen($data['supplier']['name']) > 0) {
                                // #memo - allow only 1 exact match, if any
                                $suppliers_ids = Supplier::search(['legal_name', 'ilike', $data['supplier']['name']])->ids();
                                if(count($suppliers_ids) === 1) {
                                    $values['supplier_id'] = current($suppliers_ids);
                                    $logs[] = "supplier_id retrieved from NAME '" . htmlspecialchars((string) $data['supplier']['name']) . "'";
                                }
                            }
                        }

                        if(!$values['condo_id']) {
                            if(isset($data['customer']['vat_id']) && strlen($data['customer']['vat_id']) > 0) {
                                $condominiums_ids = Condominium::search([
                                        [
                                            ['vat_number', '=', $data['customer']['vat_id']]
                                        ],
                                        [
                                            ['registration_number', '=', substr($data['customer']['vat_id'], 2)]
                                        ]
                                    ])
                                    ->ids();
                                if(count($condominiums_ids) === 1) {
                                    $values['condo_id'] = current($condominiums_ids);
                                    $logs[] = "condo_id retrieved from VAT ID '" . htmlspecialchars((string) $data['customer']['vat_id']) . "'";
                                }
                            }
                        }

                        // attempt to retrieve condominium by number
                        if(!$values['condo_id']) {
                            if($values['supplier_id']) {
                                // lookup into SuppliershipReference to identify the Condominium
                                $customer_refs = ['ean_number', 'customer_number', 'contract_number', 'installation_number', 'meter_number'];
                                foreach($customer_refs as $ref) {
                                    if(!isset($data['customer'][$ref])) {
                                        continue;
                                    }
                                    $supplierReference = SuppliershipReference::search([
                                            ['supplier_id', '=', $values['supplier_id']],
                                            ['reference_type', '=', $ref],
                                            ['reference_value', '=', $data['buyer_reference']]
                                        ])
                                        ->read(['condo_id'])
                                        ->first();

                                    if($supplierReference) {
                                        $values['condo_id'] = $supplierReference['condo_id'];
                                        $doc_values['condo_id'] = $values['condo_id'];
                                        $logs[] = "condo_id retrieved from " . htmlspecialchars((string) $ref) . " '" . htmlspecialchars((string) $data['customer'][$ref]) . "'";
                                        break;
                                    }
                                }
                            }
                        }

                        // attempt to retrieve condominium by suppliership
                        if(!$values['condo_id']) {
                            // #memo - this could lead to unintended condo_id assignment (if suppliership has not been created yet)
                            /*
                            if($values['supplier_id']) {
                                $supplierships = Suppliership::search(['supplier_id', '=', $values['supplier_id']])
                                    ->read(['condo_id']);
                                if($supplierships->count() === 1) {
                                    $suppliership = $supplierships->first();
                                    $values['condo_id'] = $suppliership['condo_id'];
                                    $doc_values['condo_id'] = $values['condo_id'];
                                    $logs[] = "condo_id retrieved from single suppliership";
                                }
                            }
                            */
                        }

                        // attempt to retrieve condominium by name
                        if(!isset($values['condo_id'])) {
                            if(isset($data['customer']['name']) && strlen($data['customer']['name']) > 0) {
                                $parts = explode(' ', trim($data['customer']['name'], " \n\r\t\v\0-_\/"));
                                $customer_name = implode(' ', array_filter($parts, function($a, $k) { return $k < 3 && !preg_match('/[^\p{L}\p{N}]/iu', $a); }, ARRAY_FILTER_USE_BOTH));
                                // #memo - allow only 1 exact match, if any
                                $condominiums_ids = Condominium::search(['legal_name', 'ilike', $customer_name])->ids();
                                if(count($condominiums_ids) === 1) {
                                    $values['condo_id'] = current($condominiums_ids);
                                    $doc_values['condo_id'] = $values['condo_id'];
                                    $logs[] = "condo_id retrieved from NAME '" . htmlspecialchars((string) $customer_name) . "'";
                                }
                            }
                        }
                        break;
                    case 'bank_statement':
                        $logs[] = "attempting to match bank statement data";
                        if(!$values['condo_id']) {
                            if(isset($data['account_iban']) && strlen($data['account_iban'])) {
                                $bankAccount = CondominiumBankAccount::search(['bank_account_iban', '=', $data['account_iban']])
                                    ->read(['condo_id'])
                                    ->first();
                                if($bankAccount && $bankAccount['condo_id']) {
                                    $values['condo_id'] = $bankAccount['condo_id'];
                                    $doc_values['condo_id'] = $values['condo_id'];
                                    $logs[] = "condo_id retrieved from '" . htmlspecialchars((string) $data['account_iban']) . "'";
                                }
                            }
                        }
                        if(isset($data['bank_bic']) && strlen($data['bank_bic']) > 0) {
                            // #memo - Bank inherits from `purchase\supplier\Supplier`
                            $bank = Bank::search(['bic', '=', $data['bank_bic']])->first();
                            if($bank) {
                                $values['supplier_id'] = $bank['id'];
                                $logs[] = "supplier_id retrieved from BIC '" . htmlspecialchars((string) $data['bank_bic']) . "'";
                            }
                        }
                        break;
                }

                if(count($doc_values)) {
                    Document::id($documentProcess['document_id']['id'])->update($doc_values);
                }
            }
            catch(\Exception $e) {
                // unexpected error
                // unable to extract or confidence level too low
                $logs[] = "Extraction error : " . htmlspecialchars((string) $e->getMessage());
                $logs[] = "Unable to extract from given data.";
                trigger_error("APP::unable to extract document, or confidence level too low." . $e->getMessage(), EQ_REPORT_WARNING);
            }

            $report_html = $documentProcess['report_html'];
            if(strlen($report_html) > 0) {
                $report_html .= "<br />";
            }

            $values['report_html'] = $report_html . implode("<br />", $logs);

            self::id($id)->update($values);

        }

    }

    /**
     * Create the proforma target resource based on Document type and JSON data.
     *
     */
    protected static function doPerformDrafting($self) {
        $self->read([
                'condo_id',
                'status',
                'report_html',
                'has_target_object',
                'document_type_code',
                'document_type_id',
                'document_subtype_id',
                'supplier_id' => ['supplier_types_ids'],
                'document_id' => ['name', 'document_json']
            ]);
        foreach($self as $id => $documentProcess) {
            // ignore if mandatory info is missing
            if(!$documentProcess['document_type_code']) {
                continue;
            }
            // ignore if draft already exists
            if($documentProcess['has_target_object']) {
                continue;
            }

            $values = [];
            $logs = [];
            $logs[] = "<b>Drafting</b>";

            try {
                $data = json_decode($documentProcess['document_id']['document_json'], true);
                if(json_last_error() !== JSON_ERROR_NONE) {
                    trigger_error('APP::unexpected JSON decoding error: ' . json_last_error_msg(), EQ_REPORT_WARNING);
                    throw new \Exception('invalid_json', EQ_ERROR_INVALID_PARAM);
                }

                // find suppliership
                $suppliership = Suppliership::search([
                        ['condo_id', '=', $documentProcess['condo_id']],
                        ['supplier_id', '=',  $documentProcess['supplier_id']['id']]
                    ])
                    ->first();

                if(!$suppliership) {
                    throw new \Exception('missing_suppliership', EQ_ERROR_INVALID_CONFIG);
                }

                $recordingRule = RecordingRule::search([
                        ['condo_id', '=', $documentProcess['condo_id']],
                        ['document_type_id', '=', $documentProcess['document_type_id']],
                        ['document_subtype_id', '=', $documentProcess['document_subtype_id']],
                        ['supplier_type_id', 'in', $documentProcess['supplier_id']['supplier_types_ids']]
                    ])
                    ->first();

                if(!$recordingRule) {
                    $recordingRule = RecordingRule::search([
                            ['condo_id', '=', $documentProcess['condo_id']],
                            ['document_type_id', '=', $documentProcess['document_type_id']],
                            ['supplier_type_id', 'in', $documentProcess['supplier_id']['supplier_types_ids']]
                        ])
                        ->first();
                }

                if($recordingRule) {
                    $recordingRuleLines = RecordingRuleLine::search(['recording_rule_id', '=', $recordingRule['id']])
                        ->read([
                            'account_id', 'apportionment_id', 'owner_share', 'tenant_share', 'share'
                        ]);
                }
                else {
                    $recordingRuleLines = [];
                    // #memo - recording rules might not apply on specific documents (e.g. bank statements)
                    trigger_error("APP::No matching Recording Rule found for Process {$documentProcess['id']} - Document {$documentProcess['document_id']['name']} ({$documentProcess['document_id']['id']}) of type {$documentProcess['document_type_code']}/{$documentProcess['document_subtype_id']}", EQ_REPORT_INFO);
                }

                if($documentProcess['document_type_code'] === 'supplier_invoice') {
                    $bankAccount = SuppliershipBankAccount::search([['suppliership_id', '=', $suppliership['id']], ['bank_account_iban', '=', $data['payment']['iban']]])->first();

                    $condoBankAccount = CondominiumBankAccount::search([
                            ['condo_id', '=', $documentProcess['condo_id']],
                            ['is_primary', '=', true],
                            ['status', '=', 'validated'],
                            ['bank_account_type', '=', 'bank_current']
                        ])
                        ->first();

                    $invoice_issue_date = !empty($data['issue_date']) ? (strtotime($data['issue_date']) ?: null) : null;
                    $invoice_due_date = !empty($data['due_date']) ? (strtotime($data['due_date']) ?: null) : null;

                    // create invoice
                    $invoice = PurchaseInvoice::create([
                            'condo_id'                      => $documentProcess['condo_id'],
                            'suppliership_id'               => $suppliership['id'],
                            'supplier_invoice_number'       => $data['invoice_number'] ?? '',
                            'suppliership_bank_account_id'  => $bankAccount['id'] ?? null,
                            'condo_bank_account_id'         => $condoBankAccount['id'] ?? null,
                            'payment_reference'             => str_replace(['+', '/', ' '], '', $data['payment']['payment_id'] ?? ''),
                            'payable_amount'                => $data['totals']['payable_amount'] ?? '',
                            'emission_date'                 => $invoice_issue_date,
                            'due_date'                      => $invoice_due_date,
                            'has_fund_usage'                => false,
                            'has_instant_reinvoice'         => false,
                            'document_process_id'           => $id,
                            'document_id'                   => $documentProcess['document_id']['id'],
                            'document_process_status'       => $documentProcess['status']
                        ])
                        // posting_date triggers sync with fiscal year & period (computed fields), and date_from & date_to (if has_date_range is set to true)
                        ->update([
                            'posting_date'                  => $invoice_issue_date
                        ])
                        ->first();

                    Document::id($documentProcess['document_id']['id'])->update(['purchase_invoice_id' => $invoice['id']]);

                    Document::search(['origin_document_id', '=', $documentProcess['document_id']['id']])->update(['purchase_invoice_id' => $invoice['id']]);

                    if(isset($data['invoice_period'], $data['invoice_period']['start_date'], $data['invoice_period']['end_date'])) {
                        PurchaseInvoice::id($invoice['id'])
                            ->update([
                                'has_date_range'    => true,
                                'date_from'         => strtotime($data['invoice_period']['start_date']),
                                'date_to'           => strtotime($data['invoice_period']['end_date'])
                            ]);
                    }

                    foreach($recordingRuleLines as $recordingRuleLine) {
                        // add invoice lines
                        foreach($data['lines'] as $line) {
                            $vat_rate = 0.0;

                            if(!empty($line['tax']['percent'])) {
                                $vat_rate = round(floatval($line['tax']['percent']) / 100, 2);
                            }

                            PurchaseInvoiceLine::create([
                                    'condo_id'              => $documentProcess['condo_id'],
                                    'invoice_id'            => $invoice['id'],
                                    // #todo - use LabelingRule
                                    'description'           => $line['description'] ?? '',
                                    'is_private_expense'    => false,
                                    'has_instant_reinvoice' => false,
                                    'expense_account_id'    => $recordingRuleLine['account_id'],
                                    'apportionment_id'      => $recordingRuleLine['apportionment_id'],
                                    'owner_share'           => $recordingRuleLine['owner_share'],
                                    'tenant_share'          => $recordingRuleLine['tenant_share'],
                                    'price'                 => round(floatval($line['amount']) * $recordingRuleLine['share'] * (1 + $vat_rate), 2),
                                    'vat_rate'              => $vat_rate
                                ]);
                        }
                    }

                    $logs[] = "Drafted purchase invoice " . htmlspecialchars((string) $invoice['id']);
                    self::id($id)->update(['document_invoice_id' => $invoice['id'], 'has_target_object' => true]);
                }
                elseif($documentProcess['document_type_code'] === 'bank_statement') {
                    $bankAccount = CondominiumBankAccount::search([['condo_id', '=', $documentProcess['condo_id']], ['bank_account_iban', '=', $data['account_iban']]])->first();

                    /*
                    // theoretical strict list of bank fees
                    [
                        'transfer_fee',
                        'cheque_fee',
                        'card_fee',
                        'direct_debit_fee',
                        'bill_fee',
                        'cash_fee',
                        'securities_fee',
                        'loan_fee',
                        'misc_fee',
                        'account_settlement_fee',
                        'bank_fee',
                    ]
                    */
                    $map_bank_fee_transaction_types = [
                        'transfer_fee',
                        'transfer_fee_reimbursement',

                        'cheque_fee',
                        'cheque_fee_reimbursement',

                        'card_fee',
                        'card_fee_reimbursement',

                        'direct_debit_fee',
                        'direct_debit_fee_reimbursement',

                        'bill_fee',
                        'bill_fee_reimbursement',

                        'cash_fee',
                        'cash_fee_reimbursement',

                        'securities_fee',
                        'securities_fee_reimbursement',

                        'loan_fee',
                        'loan_fee_reimbursement',

                        'misc_fee',
                        'misc_fee_reimbursement',

                        'account_settlement',
                        'account_settlement_fee',
                        'account_settlement_fee_reimbursement',

                        'bank_fee',
                        'bank_fee_reimbursement',
                        'bank_fee_correction'
                    ];

                    $bankFeeAccount = Account::search([
                            ['condo_id', '=', $documentProcess['condo_id']],
                            ['code', '=', '6500000']
                        ])
                        ->first();

                    // create the BankStatement
                    // #memo - by convention new statements have their status set to 'pending'
                    $bankStatement = BankStatement::create([
                            'condo_id'                  => $documentProcess['condo_id'],
                            'date'                      => strtotime($data['closing_date']),
                            'opening_date'              => strtotime($data['opening_date']),
                            'closing_date'              => strtotime($data['closing_date']),
                            'opening_balance'           => round(floatval($data['opening_balance']), 2),
                            'closing_balance'           => round(floatval($data['closing_balance']), 2),
                            'statement_currency'        => $data['statement_currency'],
                            'statement_number'          => sprintf("%03d", intval($data['statement_number'])),
                            'bank_account_id'           => $bankAccount['id'] ?? null,
                            'bank_account_iban'         => $data['account_iban'],
                            'bank_account_bic'          => $data['bank_bic'],
                            'document_process_id'       => $id,
                            'document_id'               => $documentProcess['document_id']['id'],
                            'document_process_status'   => $documentProcess['status']
                        ])
                        ->first();

                    Document::id($documentProcess['document_id']['id'])->update(['bank_statement_id' => $bankStatement['id']]);

                    // create statement lines
                    foreach($data['transactions'] as $txn) {

                        $amount = round(floatval($txn['amount']), 2);
                        $transaction_type = $txn['transaction_type'] ?? null;

                        $communication = '';
                        $communication_type = 'free';

                        // when present, structured reference always prevails as communication
                        if(!empty($txn['structured_reference'])) {
                            $communication = $txn['structured_reference'];
                            if(preg_match('/^RF\d{2}[A-Z0-9]{1,21}$/', str_replace(' ', '', $communication))) {
                                $communication_type = 'RF';
                            }
                            elseif(preg_match('/^\+{3}\d{3}\/\d{4}\/\d{5}\+{3}$/', $communication)) {
                                $communication_type = 'VCS';
                            }
                            else {
                                $communication_type = 'SCOR';
                            }
                        }
                        elseif(!empty($txn['unstructured_reference'])) {
                            // #memo - some banks provide structured communication in
                            $communication_candidate = null;
                            if(preg_match('/^\+{3}(\d{3})\/(\d{4})\/(\d{5})\+{3}$/', $txn['unstructured_reference'], $m)) {
                                $communication_candidate = str_replace(['/', '+'], '', $m[0]);
                            }
                            elseif(preg_match('/^(\d{3})\/(\d{4})\/(\d{5})$/', $txn['unstructured_reference'], $m)) {
                                $communication_candidate = str_replace('/', '', $m[0]);
                            }
                            elseif(preg_match('/^(\d{12})$/', $txn['unstructured_reference'], $m)) {
                                $communication_candidate = $m[0];
                            }

                            if($communication_candidate && strlen($communication_candidate) === 12) {
                                $mod = intval(substr($communication_candidate, 0, 10)) % 97 ?: 97;
                                if(intval(substr($communication_candidate, -2)) === $mod) {
                                    $communication = $communication_candidate;
                                    $communication_type = 'VCS';
                                }
                            }
                            else {
                                $communication = substr($txn['unstructured_reference'], 0, 255);
                                $communication_type = 'free';
                            }
                        }
                        elseif(!empty($txn['transaction_message'])) {
                            // #memo - some banks provide structured communication in transaction message
                            $communication_candidate = '';
                            if(preg_match('/\+{3}(\d{3})\/(\d{4})\/(\d{5})\+{3}/', $txn['transaction_message'], $m)) {
                                $communication_candidate = str_replace(['/', '+'], '', $m[0]);
                            }
                            elseif(preg_match('/\*{3}(\d{3})\/(\d{4})\/(\d{5})\*{3}/', $txn['transaction_message'], $m)) {
                                $communication_candidate = str_replace(['/', '*'], '', $m[0]);
                            }
                            elseif(preg_match('/(\d{3})\/(\d{4})\/(\d{5})/', $txn['transaction_message'], $m)) {
                                $communication_candidate = str_replace('/', '', $m[0]);
                            }
                            elseif(preg_match('/^\s*(\d{12})\s*$/', $txn['transaction_message'], $m)) {
                                $communication_candidate = $m[1];
                            }

                            $mod = intval(substr($communication_candidate, 0, 10)) % 97 ?: 97;
                            if($communication_candidate
                                && strlen($communication_candidate) === 12
                                && intval(substr($communication_candidate, -2)) === $mod
                            ) {
                                $communication = $communication_candidate;
                                $communication_type = 'VCS';
                            }
                            else {
                                $communication = self::computeCleanedCommunication($data, $txn);
                                $communication_type = 'free';
                            }
                        }

                        $counterpart_iban = $txn['counterparty_iban'];

                        if(!$counterpart_iban && $data['bank_bic']) {
                            $clue = strtolower(TextTransformer::toAscii($communication));
                            if(in_array($clue, ['frais', 'commission', 'interet', 'agios', 'cotisation', 'retenue'])
                                || in_array($clue, ['kost', 'rente', 'intrest', 'commissie', 'inhouding'])
                                || in_array($clue, ['fee', 'interest', 'overdraft', 'commission'])
                            ) {
                                // attempt to assign Bank IBAN (as supplier)
                                $bank = Bank::search(['bic', '=', $data['bank_bic']])->first();

                                $suppliership = Suppliership::search([['condo_id', '=', $documentProcess['condo_id']], ['supplier_id', '=', $bank['id']]])->first();
                                if($suppliership) {
                                    $bankAccount = SuppliershipBankAccount::search([['suppliership_id', '=', $suppliership['id']], ['is_primary', '=', true]])->read(['bank_account_iban'])->first();
                                    $counterpart_iban = $bankAccount['bank_account_iban'] ?? null;
                                }
                            }
                        }

                        $bankStatementLine = BankStatementLine::create([
                                'condo_id'                => $documentProcess['condo_id'],
                                'bank_statement_id'       => $bankStatement['id'],
                                'sequence_number'         => $txn['sequence_number'],
                                'date'                    => strtotime($txn['value_date']),
                                'amount'                  => $amount,
                                'account_holder'          => $txn['counterparty_name'] ?? null,
                                'communication'           => $communication,
                                'communication_type'      => $communication_type,
                                'transaction_type'        => $transaction_type,
                                'status'                  => 'pending'
                            ])
                            ->update([
                                'account_iban'            => $counterpart_iban
                            ]);

                        if($amount < 0 && in_array($transaction_type, $map_bank_fee_transaction_types, true)) {
                            $bankStatementLine->update(['accounting_account_id' => $bankFeeAccount['id'] ?? null]);
                        }
                    }

                    $logs[] = "Drafted bank statement " . htmlspecialchars((string) $bankStatement['id']);
                    self::id($id)->update(['document_bank_statement_id' => $bankStatement['id'], 'has_target_object' => true]);
                }

            }
            catch(\Exception $e) {
                // unexpected error
                // unable to extract or confidence level too low
                $logs[] = "Drafting error : " . htmlspecialchars((string) $e->getMessage());
                trigger_error("APP::unable to draft target object for DocumentProcess ({$id}) from document ({$documentProcess['document_id']['id']})." . $e->getMessage(), EQ_REPORT_WARNING);
            }

            $report_html = $documentProcess['report_html'];
            if(strlen($report_html) > 0) {
                $report_html .= "<br />";
            }

            $values['report_html'] = $report_html . implode("<br />", $logs);

            self::id($id)->update($values);
        }
    }

    private static function computeCleanedCommunication(array $statement, array $transaction): string {
        $transaction_message = preg_replace(
            '/\s+/u',
            ' ',
            trim((string) ($transaction['transaction_message'] ?? ''))
        );

        if($transaction_message === '') {
            return '';
        }

        $cleaned_communication = $transaction_message;
        $known_values = [
            $statement['account_holder'] ?? null,
            $statement['bank_bic'] ?? null,
            $transaction['client_reference'] ?? null,
            $transaction['bank_reference'] ?? null,
            $transaction['counterparty_name'] ?? null,
            $transaction['counterparty_bic'] ?? null,
            $transaction['counterparty_details'] ?? null
        ];

        foreach($known_values as $known_value) {
            $known_value = preg_replace(
                '/\s+/u',
                ' ',
                trim((string) $known_value)
            );

            if(strlen($known_value) < 4) {
                continue;
            }

            $cleaned_communication = preg_replace(
                '/' . preg_quote($known_value, '/') . '/iu',
                ' ',
                $cleaned_communication
            );
        }

        $known_ibans = [
            $statement['account_iban'] ?? null,
            $transaction['counterparty_iban'] ?? null
        ];

        foreach($known_ibans as $known_iban) {
            $known_iban = preg_replace('/[^A-Z0-9]/i', '', (string) $known_iban);
            if($known_iban === '') {
                continue;
            }

            $iban_pattern = implode(
                '\s*',
                array_map(
                    static fn($char) => preg_quote($char, '/'),
                    str_split($known_iban)
                )
            );

            $cleaned_communication = preg_replace(
                '/' . $iban_pattern . '/iu',
                ' ',
                $cleaned_communication
            );
        }

        $cleaned_communication = preg_replace('/\s+/u', ' ', $cleaned_communication);
        $cleaned_communication = trim($cleaned_communication, " \t\n\r\0\x0B-:;,|");

        if($cleaned_communication === '') {
            $cleaned_communication = $transaction_message;
        }

        return substr($cleaned_communication, 0, 255);
    }

    private static function computeLogsFromSchema(array $schema, array $data, string $prefix = '') {
        $logs = [];
        foreach($schema as $key => $definition) {
            $full_key = $prefix . $key;

            if(isset($definition['type']) && $definition['type'] === 'object' && isset($definition['properties'])) {
                if(isset($data[$key]) && is_array($data[$key])) {
                    $logs = array_merge($logs, self::computeLogsFromSchema($definition['properties'], $data[$key], $full_key . '.'));
                }
            }
            elseif(isset($definition['type']) && $definition['type'] === 'array') {
                if(!empty($data[$key]) && is_array($data[$key]) && isset($definition['items']['properties'])) {
                    foreach($data[$key] as $index => $item) {
                        if(is_array($item)) {
                            $logs = array_merge($logs, self::computeLogsFromSchema($definition['items']['properties'], $item, $full_key . "[$index]."));
                        }
                    }
                }
            }
            else {
                if(isset($data[$key]) && $data[$key] !== '') {
                    $depth = substr_count($full_key, '.');
                    $pad = str_repeat('-', 4 * $depth);
                    $logs[] = $pad . htmlspecialchars((string) $full_key) . ": '" . htmlspecialchars((string) $data[$key]) . "'";
                }
            }
        }
        return $logs;
    }

    protected static function calcAlert($self, $orm) {
        $result = [];
        $self->read(['document_invoice_id', 'document_bank_statement_id']);
        foreach($self as $id => $documentProcess) {

            $object_class = null;

            if($documentProcess['document_invoice_id']) {
                $object_id = $documentProcess['document_invoice_id'];
                $object_class = 'realestate\purchase\accounting\invoice\PurchaseInvoice';
            }
            elseif($documentProcess['document_bank_statement_id']) {
                $object_id = $documentProcess['document_bank_statement_id'];
                $object_class = 'finance\bank\BankStatement';
            }
            // #todo - continue for other document types
            // elseif()

            if(!$object_class) {
                $result[$id] = 'success';
                continue;
            }


            $messages_ids = $orm->search('core\alert\Message',[ ['object_class', '=', $object_class], ['object_id', '=', $object_id]]);
            if($messages_ids > 0 && count($messages_ids)) {
                $max_alert = 0;
                $map_alert = array_flip([
                    'notice',           // weight = 1, might lead to a warning
                    'warning',          // weight = 2, might be important, might require an action
                    'important',        // weight = 3, requires an action
                    'error'             // weight = 4, requires immediate action
                ]);
                $messages = $orm->read(\core\alert\Message::getType(), $messages_ids, ['severity']);
                foreach($messages as $mid => $message){
                    $weight = $map_alert[$message['severity']];
                    if($weight > $max_alert) {
                        $max_alert = $weight;
                    }
                }
                switch($max_alert) {
                    case 0:
                        $result[$id] = 'info';
                        break;
                    case 1:
                        $result[$id] = 'warn';
                        break;
                    case 2:
                        $result[$id] = 'major';
                        break;
                    case 3:
                    default:
                        $result[$id] = 'error';
                        break;
                }
            }
            else {
                $result[$id] = 'success';
            }
        }
        return $result;
    }

    protected static function calcDocumentLink($self) {
        $result = [];
        $self->read(['document_id' => ['content_type', 'hash']]);
        foreach($self as $id => $documentProcess) {
            $document_link = null;
            if($documentProcess['document_id']['content_type'] === 'application/pdf') {
                $document_link = '/document/' . $documentProcess['document_id']['hash'];
            }
            else {
                $displayDocuments = Document::search([
                        ['origin_document_id', '=', $documentProcess['document_id']['id']],
                        ['origin_relation_type', '=', 'rendering']
                    ])
                    ->read(['content_type', 'hash'])
                    ->get();

                // Keep legacy documents usable: records created before roles were
                // introduced only have origin_document_id set.
                if(empty($displayDocuments)) {
                    $displayDocuments = Document::search(['origin_document_id', '=', $documentProcess['document_id']['id']])
                        ->read(['content_type', 'hash'])
                        ->get();
                }
                
                foreach($displayDocuments as $displayDocument) {
                    if($displayDocument['content_type'] === 'application/pdf') {
                        $document_link = '/document/' . $displayDocument['hash'];
                        break;
                    }
                }
            }

            if(!$document_link) {
                $document_link = '/document/' . $documentProcess['document_id']['hash'];
            }
            
            $result[$id] = $document_link;
        }

        return $result;
    }

    public static function canupdate($self, $values) {
        $self->read(['status']);
        $allowed_fields = ['assigned_employee_id', 'alert', 'report_html'];
        foreach($self as $id => $documentProcess) {
            if(count(array_diff(array_keys($values), $allowed_fields)) > 0) {
                if($documentProcess['status'] === 'integrated') {
                    ob_start();
                    print_r($values);
                    $out = ob_get_clean();
                    trigger_error("APP::non allowed field for DocumentProcess update: ". $out, EQ_REPORT_ERROR);
                    return ['status' => ['not_allowed' => 'Integrated document cannot be modified.']];
                }
            }
        }
        return parent::canupdate($self);
    }

    protected static function onafterupdate($self) {
        $self->read(['status', 'document_type_id', 'condo_id']);
        foreach($self as $id => $documentProcess) {
            if($documentProcess['status'] === 'created'
                && $documentProcess['document_type_id']
                && $documentProcess['condo_id']
            ) {
                // auto mark assigned
                self::id($id)->transition('assign');
            }
        }
    }

    protected static function onafterAssign($self) {
        $self->do('attempt_auto_assign');
    }

    protected static function onafterRevertFromAssigned($self) {
        $self->do('attempt_auto_assign');
    }

    protected static function onafterCompleteFromAssigned($self) {
        $self->do('attempt_auto_assign');
    }

    protected static function onafterRevertFromCompleted($self) {
        $self->do('attempt_auto_assign');
    }

    protected static function onafterRevertFromValidated($self) {
        $self->do('attempt_auto_assign');
    }

    protected static function onafterValidateFromCompleted($self) {
        $self->do('attempt_auto_assign');
    }

    protected static function onafterIntegrateFromValidated($self) {
        $self->do('attempt_auto_assign');
    }

}
