<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace realestate\property;

use documents\navigation\Node;
use equal\data\DataGenerator;
use finance\accounting\AccountChart;
use finance\accounting\FiscalYear;
use finance\accounting\Journal;
use finance\bank\CondominiumBankAccount;
use fmt\setting\Setting;
use hr\role\Role;
use identity\Identity;
use purchase\supplier\Suppliership;
use sale\price\PriceList;

class Condominium extends Identity {

    /** @deprecated */
    public function getTable() {
        return self::getModelTable();
    }

    public static function getModelTable() {
        return 'realestate_property_condominium';
    }

    public static function constants() {
        return ['FMT_INSTANCE_TYPE'];
    }

    public static function getLink() {
        return "/app/#/condo/object.id";
    }

    public static function getColumns() {

        return [
            'object_class' => [
                'type'              => 'string',
                'description'       => 'Class of the current Identity.',
                'help'              => 'This is required in order to display the relational fields accordingly.',
                'default'           => 'realestate\property\Condominium'
            ],

            'uuid' => [
                'type'              => 'string',
                'usage'             => 'text/plain:36',
                // #memo - commented for testing because items are on the same instance
                // #todo - uncomment for PROD
                // 'unique'            => true,
                'description'       => 'Unique identifier from the Master instance.'
            ],

            'condo_id' => [
                'type'              => 'computed',
                'result_type'       => 'integer',
                'relation'          => ['id'],
                'description'       => "Alias of the `id` field.",
                'help'              => "This is used to comply with the logic used for Role assignments at Access Control level.",
                'instant'           => true,
                'store'             => true
            ],

            // #memo - when a Condominium is transferred, its UUID must be set to null.
            'is_active' => [
                'type'              => 'boolean',
                'description'       => "Is the Condominium actually managed on this instance.",
                'help'              => "In case the management of a Condominium passes from one managing agent to another (+ instance transfer), the previous managing agent might keep a copy.
                    In such case, the Condominium is marked as non-active not to be mixed up with its actual version on the new instance.
                    (This fields inherits from Identity).",
                'default'           => true
            ],

            'name' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'relation'          => ['legal_name'],
                'store'             => true,
                'instant'           => true,
                'description'       => 'The display name of the Condominium.',
            ],

// #todo - permettre la modif + vérfier que le code est unique
// -> canupdate
            'code' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'function'          => 'calcCode',
                'store'             => true,
                'description'       => 'The unique code of the Condominium, for global identification.',
            ],

            'lang_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'core\Lang',
                'description'       => 'Primary business language of the condominium.',
                'help'              => 'This language is used as the fallback language for multilingual business documents related to the condominium. This fields overrides `Identity::lang_id`.',
                'default'           => Setting::get_value('identity', 'organization', 'identity_lang_default', 1),
                'oncreate'          => 'oncreateLangId',
                'onupdate'          => 'onupdateLangId'
            ],

            'condo_langs_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\property\CondoLang',
                'foreign_field'     => 'condo_id',
                'description'       => 'Languages effectively used by co-owners of the condominium.',
                'order'             => 'is_primary',
                'sort'              => 'desc'
            ],

            'assemblies_ids' => [
                'type'              => 'one2many',
                'description'       => "List of assemblies related to the condominium.",
                'foreign_object'    => 'realestate\governance\Assembly',
                'foreign_field'     => 'condo_id'
            ],

            'instance_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'infra\server\Instance',
                'description'       => "The instance on which the condominium is currently managed."
            ],

            'managing_agent_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\management\ManagingAgent',
                'description'       => "The current Managing Agent contracted by the Condominium.",
                'help'              => "The Managing Agent ('Syndic') is in charge of the management of the condominium, and can be a single person or an agency."
            ],

            'managing_agent_contracts_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\management\ManagingAgentContract',
                'foreign_field'     => 'condo_id',
                'description'       => 'List of management contracts of the condominium.'
            ],

            'role_assignments_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'hr\role\RoleAssignment',
                'foreign_field'     => 'condo_id',
                'description'       => 'List of employees assigned to the management of the condominium.',
                'visible'           => ['managing_agent_id', 'is not', null]
            ],

            'council_members_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'realestate\property\Condominium',
                'foreign_field'     => 'condo_id',
                'description'       => "The Council Members of the Condominium.",
            ],

            'total_shares' => [
                'type'              => 'computed',
                'result_type'       => 'integer',
                'description'       => "Total number of statutory shares in the condominium.",
                'function'          => 'calcTotalShares',
                'store'             => true,
                'readonly'          => true
            ],

            'construction_permit_date' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Date at which the permit was issued.'
            ],

            'construction_start_date' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Date at which the construction started.'
            ],

            'construction_compliance_date' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Date at which the compliancy documentation was issued.'
            ],

            'construction_completion_date' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Date at which the construction finished.'
            ],

            'condo_creation_date' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Date at which the condominium was constituted.'
            ],

            'condo_regulations_date' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Date of the latest update of the condominium regulations.'
            ],

            'general_assembly_date' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Date of the next general assembly.',
                'help'              => 'This is the date of the first day of the period during which the next general assembly has to be scheduled.'
            ],

            'cadastral_number' => [
                'type'              => 'string',
                'description'       => 'Number of the cadastral register of the property.',
            ],

            'fiscal_year_start' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Date at which the first regular fiscal year started or is planned.',
                'help'              => 'In some cases, the first year might start earlier or after that date.'
            ],

            'fiscal_year_end' => [
                'type'              => 'date',
                'usage'             => 'date/plain',
                'description'       => 'Date at which the first fiscal year ends.',
                'help'              => 'This date reflects the initial notary deed but can be changed in general assembly (only day and month are considered).'
            ],

            'fiscal_period_frequency' => [
                'type'              => 'string',
                'selection'         => [
                    'Q' => 'Quarterly',
                    'T' => 'Tertially' ,
                    'S' => 'Semi-Annually',
                    'A' => 'Annually'
                ],
                'description'       => 'List of employees assigned to the management of the condominium.',
                'default'           => 'Q'
                /*
                Quarterly (3 months)	4	Q (Q1, Q2, Q3, Q4)
                Tertially (4 months)	3	T (T1, T2, T3)
                Semi-Annually (6 months)2	S (S1, S2)
                Annually (12 months)	1	A (A1)
                */
            ],

            'expense_management_mode' => [
                'type'               => 'string',
                'selection'          => [
                        'real_expenses',
                        'provisions'
                    ],
                'description'       => 'Management mode foc Condominium expenses.',
                'help'              => "Defines how common charges are handled within the condominium.
                    - In 'real_expenses' mode, no provisions are called in advance: charges are recorded as actual expenses and paid using the working capital, and settled during each period.
                    - In 'provisions' mode, regular fund calls are made in advance and settled at the end of the fiscal year through a global expense statement. The working capital is usually minimal.",
                'default'           => 'real_expenses'
            ],

            'account_chart_id' => [
                'type'              => 'many2one',
                'description'       => "The Chart of accounts assigned to the Condominium.",
                'foreign_object'    => 'finance\accounting\AccountChart',
                'domain'            => ['condo_id', '=', 'object.id']
                // 'readonly'          => true
            ],

            'fiscal_years_ids' => [
                'type'              => 'one2many',
                'description'       => "List of fiscal years related to the condominium.",
                'foreign_object'    => 'finance\accounting\FiscalYear',
                'foreign_field'     => 'condo_id'
            ],

            'current_fiscal_year_id' => [
                'type'              => 'many2one',
                'description'       => "Current `open` fiscal year assigned to the condominium.",
                'help'              => "This value is assigned at fiscal year opening.",
                'foreign_object'    => 'finance\accounting\FiscalYear',
                'onupdate'          => 'onupdateCurrentFiscalYearId',
            ],

            'common_areas_ids' => [
                'type'              => 'one2many',
                'description'       => "List of common areas in the condominium.",
                'foreign_object'    => 'realestate\property\CommonArea',
                'foreign_field'     => 'condo_id'
            ],

            'apportionments_ids' => [
                'type'              => 'one2many',
                'description'       => "The apportionment keys relating to the condominium.",
                'foreign_object'    => 'realestate\property\Apportionment',
                'foreign_field'     => 'condo_id'
            ],

            'setting_values_ids' => [
                'type'              => 'one2many',
                'description'       => "The apportionment keys relating to the condominium.",
                'foreign_object'    => 'fmt\setting\SettingValue',
                'foreign_field'     => 'condo_id'
            ],

            'setting_sequences_ids' => [
                'type'              => 'one2many',
                'description'       => "The apportionment keys relating to the condominium.",
                'foreign_object'    => 'fmt\setting\SettingSequence',
                'foreign_field'     => 'condo_id'
            ],

            'ownerships_ids' => [
                'type'              => 'one2many',
                'description'       => "The ownerships of the condominium.",
                'foreign_object'    => 'realestate\ownership\Ownership',
                'foreign_field'     => 'condo_id'
            ],

            'property_lots_ids' => [
                'type'              => 'one2many',
                'description'       => "The property lots of the condominium.",
                'foreign_object'    => 'realestate\property\PropertyLot',
                'foreign_field'     => 'condo_id'
            ],

            'property_entrances_ids' => [
                'type'              => 'one2many',
                'description'       => "The property lots of the condominium.",
                'foreign_object'    => 'realestate\property\PropertyEntrance',
                'foreign_field'     => 'condo_id'
            ],

            'bank_accounts_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'finance\bank\CondominiumBankAccount',
                'foreign_field'     => 'condo_id',
                'description'       => 'List of the bank account of the Condominium.',
                'domain'            => ['owner_identity_id', '=', 'object.identity_id'],
                'ondetach'          => 'delete',
                'order'             => 'id',
                'sort'              => 'asc'
            ],

            'suppliers_ids' => [
                'type'              => 'many2many',
                'description'       => "Suppliers with which Condominium has (or had) one or more contracted services.",
                'foreign_object'    => 'purchase\supplier\Supplier',
                'foreign_field'     => 'condominiums_ids',
                'rel_table'         => 'purchase_supplier_suppliership',
                'rel_foreign_key'   => 'supplier_id',
                'rel_local_key'     => 'condo_id'
            ],

            'condo_funds_ids' => [
                'type'              => 'one2many',
                'description'       => "Funds allocated by the condominium.",
                'foreign_object'    => 'realestate\finance\accounting\CondoFund',
                'foreign_field'     => 'condo_id'
            ],

            'status' => [
                'type'              => 'string',
                'description'       => 'Current status of the Condominium.',
                'selection'         => [
                    'pending',
                    'validated'
                ],
                'default'           => 'pending'
            ]
        ];
    }

    public static function getWorkflow() {
        return [
            'pending' => [
                'description' => 'Condominium with details being completed, waiting to be validated.',
                'icon'        => 'edit',
                'transitions' => [
                    'validate' => [
                        'description' => 'Update the Condominium to `validated`.',
                        'policies'    => ['is_valid'],
                        'onafter'     => 'onafterValidate',
                        'status'      => 'validated'
                    ]
                ]
            ],
            'validated' => [
                'description' => 'Validated Condominium.',
                'icon'        => 'done',
                'transitions' => [
                ]
            ]
        ];
    }

    /*
     * #todo - Replace this legacy guard with an EQ_R_CREATE rule in getOperationPolicies()
     * once create(), draft(), and instantiate() consistently enforce operation policies.
     * This currently protects create() and clone(), but not direct draft()/instantiate() flows.
     */
    protected static function cancreate($self, $values, $auth, $access): array {
        $user_id = $auth->userId();

        if(
            $user_id !== EQ_ROOT_USER_ID
            && !$access->userHasGroup($user_id, 'admins')
        ) {
            return [
                'id' => [
                    'not_allowed' => 'Only administrators can create condominiums.'
                ]
            ];
        }

        return parent::cancreate($self, $values);
    }

    public static function getPolicies(): array {
        return [
            'is_valid' => [
                'description' => 'Verifies that the mandatory values are present for Condominium validation.',
                'function'    => 'policyIsValid'
            ],

            'can_open_fiscal_year' => [
                'description' => 'Verifies that a fiscal year can be opened according to user roles.',
                'function'    => 'policyCanOpenFiscalYear'
            ],
            'can_create_draft_fiscal_year' => [
                'description' => 'Verifies that a fiscal year can be opened according to user roles.',
                'function'    => 'policyCanCreateDraftFiscalYear'
            ]
        ];
    }

    public static function getActions() {
        return array_merge(parent::getActions(), [
            'open_fiscal_year' => [
                'description'   => 'Open the fiscal year.',
                'policies'      => ['can_open_fiscal_year'],
                'function'      => 'doOpenFiscalYear'
            ],
            'create_draft_fiscal_year' => [
                'description'   => 'Create a new fiscal year draft, following the `preopen` one.',
                'policies'      => ['can_create_draft_fiscal_year'],
                'function'      => 'doCreateDraftFiscalYear'
            ],
            'generate_settings' => [
                'description'   => 'Generate mandatory sequences for Condominium (for related entities codes).',
                'policies'      => [],
                'function'      => 'doGenerateSettings'
            ],
            'generate_account_chart' => [
                'description'   => 'Generate mandatory default Chart of accounts for Condominium.',
                'policies'      => [],
                'function'      => 'doGenerateAccountChart'
            ],
            'generate_journals' => [
                'description'   => 'Generate mandatory default Chart of accounts for Condominium.',
                'policies'      => [],
                'function'      => 'doGenerateJournals'
            ],
            'generate_folders' => [
                'description'   => 'Generate default folders for Documents repository.',
                'policies'      => [],
                'function'      => 'doGenerateFolders'
            ],
            'generate_price_list' => [
                'description'   => 'Generate default Price List.',
                'policies'      => [],
                'function'      => 'doGeneratePriceList'
            ],
            'sync_from_identity' => [
                'description'   => 'Force sync values from related identity.',
                'function'      => 'doSyncFromIdentity'
            ],
            'sync_bank_suppliers' => [
                'description'   => 'Force sync values from related identity.',
                'function'      => 'doSyncBankSuppliers'
            ],
            'sync_primary_lang' => [
                'description'   => 'Synchronize the primary condominium language.',
                'policies'      => [],
                'function'      => 'doSyncPrimaryLang'
            ]
        ]);
    }

    protected static function calcTotalShares($self) {
        $result = [];
        $self->read(['status']);
        foreach($self as $id => $condominium) {
            if($condominium['status'] !== 'validated') {
                continue;
            }
            $apportionment = Apportionment::search([['condo_id', '=', $id], ['is_statutory', '=', true]])
                ->read(['total_shares'])
                ->first();
            if(!$apportionment) {
                continue;
            }
            $result[$id] = $apportionment['total_shares'];
        }
        return $result;
    }

    protected static function onupdateIdentityId($self) {
        $self->read(['identity_id']);
        foreach($self as $id => $condominium) {
            if($condominium['identity_id']) {
                Identity::id($condominium['identity_id'])->update(['condominium_id' => $id]);
            }
        }
    }

    protected static function oncreateLangId($self) {
        $self->do('sync_primary_lang');
    }

    protected static function onupdateLangId($self) {
        $self->do('sync_primary_lang');
    }

    protected static function doSyncPrimaryLang($self) {
        $self->read(['lang_id']);
        foreach($self as $id => $condominium) {
            if(!$condominium['lang_id']) {
                continue;
            }

            $condoLang = CondoLang::search([
                    ['condo_id', '=', $id],
                    ['lang_id', '=', $condominium['lang_id']]
                ])
                ->update(['is_primary' => true])
                ->first();

            if(!$condoLang) {
                $condoLang = CondoLang::create([
                        'condo_id'    => $id,
                        'lang_id'     => $condominium['lang_id'],
                        'is_primary'  => true
                    ])
                    ->first();
            }

            CondoLang::search([
                    ['condo_id', '=', $id],
                    ['id', '<>', $condoLang['id']],
                    ['is_primary', '=', true]
                ])
                ->update(['is_primary' => false]);
        }
    }

    protected static function doSyncBankSuppliers($self) {
        $self->read(['bank_accounts_ids' => ['bank_id']]);
        // #memo - Bank class inherits from Supplier
        foreach($self as $id => $condominium) {
            foreach($condominium['bank_accounts_ids'] as $bank_account_id => $bankAccount) {
                if(!$bankAccount['bank_id']) {
                    continue;
                }
                $supplierships = Suppliership::search([['condo_id', '=', $id], ['supplier_id', '=', $bankAccount['bank_id']]]);
                if($supplierships->count() <= 0) {
                    Suppliership::create(['condo_id' => $id, 'supplier_id' => $bankAccount['bank_id']]);
                }
            }
        }
    }

    protected static function doSyncFromIdentity($self, $orm) {
        // sync bank accounts
        $self->read(['identity_id' => ['bank_accounts_ids' => ['bank_account_bic']]]);
        foreach($self as $id => $condominium) {
            foreach($condominium['identity_id']['bank_accounts_ids'] as $bank_account_id => $bankAccount) {
                // make sure bank account is linked to condominium
                // #memo - this will trigger back action `sync_bank_suppliers`
                CondominiumBankAccount::id($bank_account_id)->update(['condo_id' => $id]);
            }
        }
        parent::doSyncFromIdentity($self, $orm);
    }

    protected static function doSyncUuidLinks($self) {
        $self->read(['identity_id', 'identity_uuid']);
        foreach($self as $id => $condo) {
            if(!empty($condo['identity_uuid'])) {
                $identity = Identity::search(['uuid', '=', $condo['identity_uuid']])
                    ->first();

                if($identity && $identity['identity_id'] !== $identity['id']) {
                    self::id($id)->update(['identity_id' => $identity['id']]);
                }
            }
        }
    }

    protected static function policyIsValid($self) {
        $result = [];
        $self->read(['code', 'managing_agent_id', 'role_assignments_ids' => ['role_id']]);
        foreach($self as $id => $condominium) {

            if(!$condominium['managing_agent_id']) {
                $result[$id] = [
                    'missing_managing_agent_id' => 'The managing agent must be provided.'
                ];
            }

            // verify that the code is unique
            $duplicate = self::search([
                    ['id', '<>', $id],
                    ['code', 'ilike', $condominium['code']]
                ])
                ->first();

            if($duplicate) {
                $result[$id] = [
                    'duplicate_code' => 'The condominium code is already in use.'
                ];
            }

            $mandatory_roles_ids = Role::search(['is_mandatory', '=', true])->ids();
            $map_mandatory_roles_ids = array_fill_keys($mandatory_roles_ids, true);

            foreach($condominium['role_assignments_ids'] as $roleAssignment) {
                if(isset($map_mandatory_roles_ids[$roleAssignment['role_id']])) {
                    unset($map_mandatory_roles_ids[$roleAssignment['role_id']]);
                }
            }

            if(count($map_mandatory_roles_ids)) {
                $result[$id] = [
                    'missing_mandatory_role' => 'At least one mandatory role is missing.'
                ];
            }

            // #todo - check which of these must be mandatory
            /*

            'construction_permit_date' => [
            'construction_start_date' => [
            'construction_compliance_date' => [
            'construction_completion_date' => [
            'condo_creation_date' => [
            'condo_regulations_date' => [
            'cadastral_number' => [
            'fiscal_year_start' => [
            'fiscal_year_end' => [

            */


        }
        return $result;
    }

    /**
     * @param \equal\orm\Collection             $self
     * @param \equal\auth\AuthenticationManager $auth
     * @param \fmt\access\AccessController      $access
     * @return array
     */
    protected static function policyCanOpenFiscalYear($self, $auth, $access) {
        $result = [];

        $user_id = $auth->userId();

        $self->read(['creator']);
        $authorized_roles = ['director', 'manager', 'accountant', 'condo_manager'];

        foreach($self as $id => $condominium) {
            if($condominium['creator'] === $user_id) {
                // #memo - this is to allow auto opening at Condo import from an XLS file
                continue;
            }

            if(!$access->userHasCondoRole($user_id, $authorized_roles, $id)) {
                $result[$id] = [
                    'not_allowed' => 'User missing mandatory role.'
                ];
            }
        }

        return $result;
    }

    /**
     * @param \equal\orm\Collection             $self
     * @param \equal\auth\AuthenticationManager $auth
     * @param \equal\access\AccessController    $access
     * @return array
     */
    protected static function policyCanCreateDraftFiscalYear($self, $auth, $access) {
        $result = [];
        /*
        // #todo - idem (see above)
        $user_id = $auth->userId();
        foreach($self as $id => $condominium) {
            if(!$access->userHasCondoRole($user_id, ['manager', 'accountant'], $id)) {
                trigger_error("APP::user {$user_id} has no role not amongst requested condo role for condo {$id}.", EQ_REPORT_WARNING);
                $result[$id] = [
                    'not_allowed' => "User missing mandatory role."
                ];
            }
        }
        */
        return $result;
    }

    protected static function calcCode($self) {
        $result = [];
        $self->read(['id']);
        foreach($self as $id => $condominium) {
            $result[$id] = str_pad((string) $id, 6, '0', STR_PAD_LEFT);
        }
        return $result;
    }

    /**
     * Attempt to open the preopen fiscal year of the Condominium.
     */
    protected static function doOpenFiscalYear($self) {
        $self->read(['fiscal_year_start']);

        foreach($self as $id => $condominium) {
            $fiscalYear = FiscalYear::search([
                    ['status', '=', 'preopen'],
                    ['condo_id', '=', $id]
                ])
                ->read(['date_from', 'date_to']);

            if($fiscalYear->count() <= 0) {
                throw new \Exception('missing_preopen_fiscal_year', EQ_ERROR_INVALID_CONFIG);
            }
            elseif($fiscalYear->count() > 1) {
                throw new \Exception('ambiguous_fiscal_year', EQ_ERROR_INVALID_CONFIG);
            }

            $fiscalYear->transition('open');
        }
    }

    /**
     * Create a new draft fiscal year that directly follows the farthest `preopen` one (there should be only one).
     * If a fiscal year already exist, it is overwritten (re-created).
     *
     */
    protected static function doCreateDraftFiscalYear($self) {
        $self->read([
                'fiscal_year_start', 'fiscal_year_end', 'fiscal_period_frequency',
                'construction_compliance_date',
                'condo_creation_date'
            ]);

        // find fiscal year based on current date
        foreach($self as $id => $condominium) {
            if($condominium['fiscal_year_end']) {
                $fiscal_year_end = $condominium['fiscal_year_end'];
            }
            else {
                if(!$condominium['fiscal_year_start']) {
                    throw new \Exception('undefined_fiscal_year_end', EQ_ERROR_INVALID_CONFIG);
                }
                $fiscal_year_end = strtotime('-1 day', strtotime('+1 year', $condominium['fiscal_year_start']));
            }

            $values = [
                'condo_id'                  => $id,
                'fiscal_period_frequency'   => $condominium['fiscal_period_frequency']
            ];

            // remove existing draft, if any
            FiscalYear::search([['status', '=', 'draft'], ['condo_id', '=', $id]])->delete(true);

            // find farthest preopen fiscal year
            $nextFiscalYear = FiscalYear::search([
                    ['condo_id', '=', $id],
                    ['status', '=', 'preopen']
                ],
                [
                    'sort'  => ['created' => 'desc'],
                    'limit' => 1
                ])
                ->read(['date_from', 'date_to'])
                ->first();

            // next fiscal year exists: compute date_from and date_to
            if($nextFiscalYear) {
                $fiscal_year_start = $nextFiscalYear['date_to'];
                $fiscal_year_start = strtotime('+1 day', $fiscal_year_start);

                $day_end   = intval(date('d', $fiscal_year_end));
                $month_end = intval(date('m', $fiscal_year_end));
                $year_end  = intval(date('Y', $fiscal_year_start));

                $fiscal_year_end = strtotime(sprintf("%d-%02d-%02d", $year_end, $month_end, $day_end));

                if($fiscal_year_end <= $fiscal_year_start) {
                    ++$year_end;
                    $fiscal_year_end = strtotime(sprintf("%d-%02d-%02d", $year_end, $month_end, $day_end));
                }

                $values['date_from'] = $fiscal_year_start;
                $values['date_to'] = $fiscal_year_end;
            }
            // first fiscal year
            else {
                /*
                    // Priority 1: If a start date has been chosen in the General Assembly, we take it
                    IF start_date_chosen IS DEFINED
                        RETURN start_date_chosen

                    // Priority 2: If the General Assembly has already taken place, we take that date
                    ELSE IF first_AG_date IS DEFINED
                        RETURN first_AG_date

                    // Priority 3: If a compliance certificate has been issued, we take that date
                    ELSE IF compliance_certificate_date IS DEFINED
                        RETURN compliance_certificate_date

                */
                if($condominium['fiscal_year_start']) {
                    $values['date_from'] = $condominium['fiscal_year_start'];
                }
                elseif($condominium['condo_creation_date']) {
                    $values['date_from'] = $condominium['condo_creation_date'];
                }
                elseif($condominium['construction_compliance_date']) {
                    $values['date_from'] = $condominium['construction_compliance_date'];
                }
                else {
                    $values['date_from'] = time();
                }
                $values['date_to'] = $fiscal_year_end;
                $values['is_first'] = true;
            }

            FiscalYear::create($values);
        }
    }


    // #todo - add support for city
    public static function onchange($self, $event, $values, $lang) {
        $result = [];

        if(isset($event['fiscal_year_end'])) {
            $date_from = strtotime('-1 year', $event['fiscal_year_end']);
            $result['fiscal_year_start'] = strtotime('+1 day', $date_from);
        }

        if(isset($event['fiscal_period_frequency'])) {
            if($event['fiscal_period_frequency'] !== 'A') {
                $result['expense_management_mode'] = 'real_expenses';
            }
            else {
                $result['expense_management_mode'] = 'provisions';
            }
        }

        return $result;
    }

    /**
     * This is a "private class": upon creation, assign a unique UUID if on GLOBAL instance
     */
    protected static function oncreate($self, $orm, $values) {
        $self->read(['state']);
        foreach($self as $id => $condominium) {
            if(constant('FMT_INSTANCE_TYPE') === 'global') {
                do {
                    $uuid = DataGenerator::uuid();
                    $existing = $orm->search(static::class, ['uuid', '=', $uuid]);
                } while( $existing > 0 && count($existing) > 0 );
                $state = isset($values['state']) ? $values['state'] : $condominium['state'];
                self::id($id)->update([
                    'state' => $state,
                    'uuid'  => $uuid
                ]);
            }
        }

        $self->do('sync_primary_lang');
    }

    /**
     * Upon validation of a condominium, it is necessary to create sequences for:
     * - owners:            realestate.organization.ownership.sequence           [condo_id]
     * - lots:              realestate.organization.property_lot.sequence        [condo_id]
     * - apportionments:    realestate.organization.apportionment.sequence       [condo_id]
     * - suppliers:         realestate.organization.suppliership.sequence        [condo_id]
     * - entrances:         realestate.organization.property_entrance.sequence   [condo_id]
     * - purchase invoice:  purchase.accounting.invoice.sequence                 [condo_id]
     */
    protected static function doGenerateSettings($self) {
        foreach($self as $id => $condominium) {
            Setting::assert_sequence('realestate', 'organization', 'ownership.sequence', 1, ['condo_id' => $id]);
            Setting::assert_sequence('realestate', 'organization', 'property_lot.sequence', 1, ['condo_id' => $id]);
            Setting::assert_sequence('realestate', 'organization', 'property_entrance.sequence', 1, ['condo_id' => $id]);
            Setting::assert_sequence('realestate', 'organization', 'apportionment.sequence', 1, ['condo_id' => $id]);
            Setting::assert_sequence('realestate', 'organization', 'suppliership.sequence', 1, ['condo_id' => $id]);
            Setting::assert_value('finance', 'accounting', 'fiscal_year', date('Y'), ['condo_id' => $id]);
            Setting::assert_value('sale', 'accounting', 'invoice.sequence_format', '%2d{year}/%02d{period}/%05d{sequence}', ['condo_id' => $id]);
            Setting::assert_value('purchase', 'accounting', 'invoice.sequence_format', '%2d{year}/%02d{period}/%05d{sequence}', ['condo_id' => $id]);
            Setting::assert_value('finance', 'accounting', 'misc_operation.sequence_format', '%2d{year}/%02d{period}/%05d{sequence}', ['condo_id' => $id]);
            // #memo - sequences for sale and purchase invoices & accounting entries are set in FiscalYear (since they rely on year and period)
        }
    }

    protected static function doGenerateAccountChart($self) {
        foreach($self as $id => $condominium) {
            $accountChart = AccountChart::create([
                    'condo_id'  => $id,
                    'name'      => 'Plan comptable'
                ])
                ->first();
            self::id($id)->update(['account_chart_id' => $accountChart['id']]);
        }
    }

    protected static function doGenerateJournals($self) {
        foreach($self as $id => $condominium) {
            // read 'default' journals (not assigned to any condominium)
            $journals = Journal::search(['condo_id', '=', null])
                ->read([
                    'name',
                    'description',
                    'mnemo',
                    'code',
                    'journal_type',
                    'is_visible'
                ]);

            // duplicate each journal
            foreach($journals as $journal_id => $journal) {
                Journal::create([
                        'condo_id'      => $id,
                        'name'          => $journal['name'],
                        'description'   => $journal['description'],
                        'mnemo'         => $journal['mnemo'],
                        'code'          => $journal['code'],
                        'journal_type'  => $journal['journal_type'],
                        'is_visible'    => $journal['is_visible']
                    ]);
            }
        }
    }

    protected static function doGenerateFolders($self) {
        foreach($self as $id => $condominium) {
            // read 'default' journals (not assigned to any condominium)
            $folders = Node::search(['condo_id', '=', null])
                ->read([
                    'name',
                    'code',
                    'description'
                ]);

            // duplicate each folder/node
            foreach($folders as $folder_id => $folder) {
                Node::create([
                        'condo_id'      => $id,
                        "node_type"     => 'folder',
                        'name'          => $folder['name'],
                        'code'          => $folder['code'],
                        'description'   => $folder['description']
                    ]);
            }
        }
    }

    protected static function doGeneratePriceList($self) {
        $year = date('Y');

        $date_from = mktime(0, 0, 0, 1, 1, $year);
        $date_to = mktime(23, 59, 59, 12, 31, $year);

        $default_price_list = PriceList::search([
            ['condo_id', '=', null],
            ['date_from', '=', $date_from],
            ['date_to', '=', $date_to]
        ])
            ->first();

        $self->read(['name']);
        foreach($self as $id => $condominium) {
            if($default_price_list) {
                \eQual::run('do', 'sale_price_PriceList_clone', [
                    'id'                => $default_price_list['id'],
                    'condo_id'          => $condominium['id'],
                    'target_year'       => $year
                ]);
            }
            else {
                // If no price list is configured, then create a price list without any price.
                PriceList::create([
                    'condo_id'      => $id,
                    'name'          => "Default $year",
                    'description'   => "Default $year price list for condominium {$condominium['name']}.",
                    'date_from'     => $date_from,
                    'date_to'       => $date_to
                ]);
            }
        }
    }

    /**
     * Create mandatory dependencies for new Condominium
     * This is meant to be done only once, at the Condominium validation.
     */
    protected static function onafterValidate($self) {
        $self
            // create specific sequences for accounting entries, invoices, lots, owners, ...
            ->do('generate_settings')
            // create (empty) account chart
            ->do('generate_account_chart')
            // create journals
            ->do('generate_journals')
            // create folders
            ->do('generate_folders')
            // create price list
            ->do('generate_price_list');
    }

    protected static function onupdateCurrentFiscalYearId($self) {
        $self->read(['current_fiscal_year_id']);
        foreach($self as $id => $condominium) {
            if(!$condominium['current_fiscal_year_id']) {
                continue;
            }

            $fiscalYear = FiscalYear::id($condominium['current_fiscal_year_id'])
                ->read(['date_from', 'date_to'])
                ->first();

            if($fiscalYear) {
                self::id($id)->update(['fiscal_year_start' => $fiscalYear['date_from'], 'fiscal_year_end' => $fiscalYear['date_to']]);
            }
        }
    }

}
