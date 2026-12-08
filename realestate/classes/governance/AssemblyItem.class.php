<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace realestate\governance;

use documents\DocumentSubtype;
use documents\DocumentType;
use Exception;
use realestate\ownership\Ownership;
use realestate\property\Apportionment;
use realestate\property\PropertyLotApportionmentShare;
use realestate\property\PropertyLotOwnership;

class AssemblyItem extends AssemblyItemTemplate {

    /** @deprecated */
    public function getTable() {
        return self::getModelTable();
    }

    public static function getModelTable() {
        return 'realestate_governance_assembly_item';
    }

    public static function getColumns() {

        return [
            'condo_id' => [
                'type'              => 'many2one',
                'description'       => "The condominium the property lot belongs to.",
                'foreign_object'    => 'realestate\property\Condominium',
                'required'          => true
            ],

            'assembly_id' => [
                'type'              => 'many2one',
                'description'       => "The assembly the invitation refers to.",
                'foreign_object'    => 'realestate\governance\Assembly',
                'required'          => true,
                'onupdate'          => 'onupdateAssemblyId',
                'dependents'        => ['assembly_parent_node_id']
            ],

            'order' => [
                'type'              => 'integer',
                'description'       => "Order of the item in the assembly agenda.",
                'default'           => 'defaultOrder'
            ],

            'assembly_status' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => "Status of the assembly.",
                'relation'          => ['assembly_id' => 'status'],
                'store'             => false
            ],

            'assembly_step' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => 'Assembly step in the agenda processing.',
                'relation'          => ['assembly_id' => 'step'],
                'store'             => false
            ],

            'assembly_template_id' => [
                'type'              => 'many2one',
                'description'       => "The assembly template this item come from.",
                'help'              => 'This field is not relevant here, and present only to override parent definition.',
                'foreign_object'    => 'realestate\governance\AssemblyTemplate',
            ],

            'parent_group_id' => [
                'type'              => 'many2one',
                'description'       => "Parent group item for this item, if it is a sub-item.",
                'foreign_object'    => 'realestate\governance\AssemblyItem',
                'order'             => 'order',
                'domain'            => [
                    ['assembly_id', '=', 'object.assembly_id'],
                    ['is_group', '=', true]
                ],
                'visible'           => [
                    ['is_group', '=', false],
                    ['has_parent_group', '=', true],
                    ['assembly_id', '=', 'object.assembly_id']
                ],
                'onupdate'          => 'onupdateParentGroupId'
            ],

            'children_items_ids' => [
                'type'              => 'one2many',
                'description'       => "Children items of the group, if any.",
                'foreign_object'    => 'realestate\governance\AssemblyItem',
                'foreign_field'     => 'parent_group_id',
                'order'             => 'order',
                'ondetach'          => 'delete',
                'domain'            => [
                    ['assembly_id', '=', 'object.assembly_id'],
                    ['has_parent_group', '=', true],
                    ['condo_id', '=', 'object.condo_id']
                ],
                'dependents'        => ['items_count'],
                'visible'           => ['is_group', '=', true],
            ],

            'has_vote_required' => [
                'type'              => 'boolean',
                'description'       => 'Flag indicating if a vote is required for this item.',
                'default'           => false,
                'visible'           => ['is_group', '=', false],
                'onupdate'          => 'onupdateHasVoteRequired'
            ],

            'has_subvote_required' => [
                'type'              => 'boolean',
                'description'       => 'Flag indicating if a vote is required for a child of this item.',
                'default'           => false
            ],

            'assembly_votes_ids' => [
                'type'              => 'one2many',
                'description'       => "Votes cast related to the assembly item.",
                'foreign_object'    => 'realestate\governance\AssemblyVote',
                'foreign_field'     => 'assembly_item_id',
                'visible'           => ['has_vote_required', '=', true]
            ],

            'votes_count' => [
                'type'              => 'computed',
                'result_type'       => 'integer',
                'function'          => 'calcVotesCount',
                'description'       => "Number of votes casted for the item (resolution).",
                'visible'           => ['has_vote_required', '=', true]
            ],

            'vote_result' => [
                'type'              => 'string',
                'selection'         => [
                    'approved',
                    'rejected'
                ],
                'description'       => "Result of the votes at closure time, once voting is completed.",
                'visible'           => [['has_vote_required', '=', true], ['has_choices', '=', false], ['status', '=', 'closed']],
            ],

            'vote_result_choice' => [
                'type'              => 'string',
                'description'       => 'Result of the votes at closure time, once voting is completed.',
                'help'              => 'This values should be amongst the names of the choices defined for the item.',
                'visible'           => [['has_vote_required', '=', true], ['has_choices', '=', true], ['status', '=', 'closed']],
            ],

            'has_choices' => [
                'type'              => 'boolean',
                'description'       => "Does the item relate to a series of possible choices to pick amongst.",
                'default'           => false,
                'visible'           => ['has_vote_required', '=', true]
            ],

            'assembly_item_choices_ids' => [
                'type'              => 'one2many',
                'description'       => "Choices that relate to the assembly item.",
                'foreign_object'    => 'realestate\governance\AssemblyItemChoice',
                'foreign_field'     => 'assembly_item_id',
                'domain'            => [ ['condo_id', '=', 'object.condo_id'], ['assembly_id', '=', 'object.assembly_id'] ],
                'visible'           => ['has_choices', '=', true]
            ],

            'apportionment_id' => [
                'type'              => 'many2one',
                'description'       => "The apportionment key used for the item (statutory or not).",
                'foreign_object'    => 'realestate\property\Apportionment',
                'domain'            => ['condo_id', '=', 'object.condo_id'],
                'visible'           => [['has_vote_required', '=', true], ['condo_id', '=', 'object.condo_id']],
                'help'              => "This field is mandatory in cas the item is subject to a vote."
            ],

            'involved_ownerships_ids' => [
                'type'              => 'computed',
                'result_type'       => 'one2many',
                'foreign_object'    => 'realestate\ownership\Ownership',
                'function'          => 'calcInvolvedOwnershipsIds',
                'store'             => false,
                'description'       => "Ownerships actually affected by the resolution, based on their property lots and the selected apportionment."
            ],

            'count_represented_shares' => [
                'type'              => 'computed',
                'result_type'       => 'integer',
                'description'       => "Number of shares represented in the assembly for the targeted apportionment.",
                'help'              => "This value might differ from the count_represented_shares in Assembly, depending on selected apportionment.",
                'function'          => 'calcCountRepresentedShares',
                'store'             => true,
                'readonly'          => true
            ],

            'documents_count' => [
                'type'              => 'computed',
                'result_type'       => 'integer',
                'description'       => 'Number of documents attached to the item.',
                'store'             => false,
                'function'          => 'calcDocumentsCount'
            ],

            'assembly_parent_node_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'documents\navigation\Node',
                'relation'          => ['assembly_id' => 'parent_node_id'],
                'store'             => true,
                'domain'            => [['condo_id', '=', 'object.condo_id'], ['condo_id', '<>', null]]
            ],

            'attachment_document_subtype_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'documents\DocumentSubtype',
                'description'       => 'Document subtype assigned to attachments uploaded for the assembly item.',
                'function'          => 'calcAttachmentDocumentSubtypeId',
                'store'             => false
            ],

            'attachment_document_type_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'foreign_object'    => 'documents\DocumentType',
                'description'       => 'Document type assigned to attachments uploaded for the assembly item.',
                'relation'          => ['attachment_document_subtype_id' => 'document_type_id'],
                'store'             => false
            ],

            'documents_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'documents\Document',
                'foreign_field'     => 'assembly_item_id',
                'description'       => "One or more documents that relate to the point.",
                'domain'            => [
                    ['condo_id', '=', 'object.condo_id'],
                    ['assembly_id', '=', 'object.assembly_id']
                ]
            ],

            'logs' => [
                'type'              => 'string',
                'usage'             => 'text/plain',
                'description'       => 'Logs of the vote result computation.'
            ],

            /**
             * Votes can be casted while the resolution is not closed
             * There should be only one resolution open (being discussed) at a time.
             */
            'status' => [
                'type'           => 'string',
                'description'    => "Workflow status of the assembly resolution.",
                'default'        => 'pending',
                'selection'      => [
                    'pending',
                    'open',
                    'adjourned',
                    'closed'
                ]
            ]
        ];
    }

    public function getIndexes(): array {
        return [
            ['assembly_id']
        ];
    }

    public static function getWorkflow() {
        return [
            'pending' => [
                'description' => '',
                'icon' => 'sent',
                'transitions' => [
                    'open' => [
                        'description'   => 'Marks the Assembly Item as open.',
                        'policies'      => ['can_open'],
                        'onafter'       => 'onafterOpen',
                        'status'        => 'open'
                    ]
                ]
            ],
            'open' => [
                'description'   => '',
                'icon'          => 'done',
                'transitions'   => [
                    'revert' => [
                        'description'   => 'Reverts the Assembly Item to pending status (undo \'open\').',
                        'policies'      => ['can_revert'],
                        'onafter'       => 'onafterRevert',
                        'status'        => 'pending'
                    ],
                    'adjourn' => [
                        'description'   => 'Marks the Resolution as adjourned.',
                        'policies'      => ['can_adjourn'],
                        'onafter'       => 'onafterAdjourn',
                        'status'        => 'adjourned'
                    ],
                    'close' => [
                        'description'   => 'Marks the Resolution as open.',
                        'policies'      => ['can_close'],
                        'onbefore'      => 'onbeforeClose',
                        'onafter'       => 'onafterClose',
                        'status'        => 'closed'
                    ]
                ]
            ]
        ];
    }
    public static function getActions() {
        return array_merge(parent::getActions(), [
            'refresh_order' => [
                'description'   => 'Refresh order according to parent assembly & group.',
                'policies'      => [],
                'function'      => 'doRefreshOrder'
            ],
            'refresh_subitems_order'  => [
                'description'   => 'Refresh sub-items count for parent groups.',
                'policies'      => [],
                'function'      => 'doRefreshSubitemsOrder'
            ],
            'refresh_items_count'  => [
                'description'   => 'Refresh sub-items count for parent groups.',
                'policies'      => [],
                'function'      => 'doRefreshItemsCount'
            ],
            'refresh_has_vote' => [
                'description'   => 'Only for groups (parent items), refresh has_vote based on sub-items.',
                'policies'      => [],
                'function'      => 'doRefreshHasVote'
            ],
            'refresh_vote_result' => [
                'description'   => 'Refresh the vote result based on casted votes.',
                'policies'      => [],
                'function'      => 'doRefreshVoteResult'
            ],
            'sync_votes' => [
                'description'   => 'Sync votes and votes intention for all representations.',
                'help'          => 'This action is idempotent and has only effects on open assembly items.',
                'policies'      => [],
                'function'      => 'doSyncVotes'
            ],
            'cast_vote' => [
                'description'   => 'Cast a vote for the assembly item (resolution).',
                'policies'      => ['can_vote'],
                'function'      => 'doCastVote'
            ],
            'reopen' => [
                'description'   => 'Reopen the assembly point. This will reset all existing votes.',
                'policies'      => ['can_reopen'],
                'function'      => 'doReopen'
            ]
        ]);
    }

    public static function getPolicies(): array {
        return [
            'can_open' => [
                'description' => 'Verifies that an assembly item can be opened.',
                'function'    => 'policyCanOpen'
            ],
            'can_revert' => [
                'description' => 'Verifies that an assembly item can be reverter to `pending`.',
                'function'    => 'policyCanRevert'
            ],
            'can_close' => [
                'description' => 'Verifies that an assembly item can be closed.',
                'help'        => 'A resolution can be closed even if some votes have not been casted.',
                'function'    => 'policyCanClose'
            ],
            'can_reopen' => [
                'description' => 'Verifies that an assembly item can be reopened.',
                'help'        => 'A resolution can be reopened if Assembly is not finished and if item has been already held.',
                'function'    => 'policyCanReopen'
            ],
            'can_adjourn' => [
                'description' => 'Verifies that an assembly item can be closed.',
                'help'        => 'A resolution can be closed even if some votes have not been casted.',
                'function'    => 'policyCanAdjourn'
            ],
            'can_vote' => [
                'description' => 'Verifies that a vote can be casted for the resolution.',
                'function'    => 'policyCanVote'
            ]
        ];
    }


    protected static function onupdateHasVoteRequired($self) {
        $self->read(['has_vote_required', 'has_parent_group', 'parent_group_id']);
        foreach($self as $id => $assemblyItem) {
            if($assemblyItem['has_parent_group'] && $assemblyItem['parent_group_id']) {
                self::id($assemblyItem['parent_group_id'])->do('refresh_has_vote');
            }
        }
    }

    /**
     * Create votes for all ownerships affected by the resolution.
     *
     * For each represented ownership:
     *  - create a vote with default value 'abstain' (pending status),
     *  - if the ownership is represented by proxy, ensure the mandate is validated and valid,
     *  - if a valid written vote intention exists, apply it and cast the vote,
     *    regardless of the proxy holder's presence at opening time,
     *  - if no vote intention exists and the proxy holder has left the assembly,
     *    automatically cast the vote as an abstention.
     *
     * Absence of a proxy holder without a written vote intention results in an abstention.
     *
     */
    protected static function onafterOpen($self) {
        $self->read(['has_parent_group', 'parent_group_id', 'has_vote_required', 'condo_id', 'assembly_id', 'involved_ownerships_ids']);

        foreach($self as $id => $assemblyItem) {
            // if item has a parent, force patent to "open"
            if($assemblyItem['has_parent_group'] && $assemblyItem['parent_group_id']) {
                self::id($assemblyItem['parent_group_id'])->update(['status' => 'open']);
            }

            if(!$assemblyItem['has_vote_required']) {
                // discard resolutions not subject to a vote
                continue;
            }
            self::id($id)->do('sync_votes');
            Assembly::id($assemblyItem['assembly_id'])->do('refresh_is_complete');
        }
    }


    protected static function doSyncVotes($self, $values) {
        $self->read(['status', 'has_vote_required', 'condo_id', 'assembly_id', 'involved_ownerships_ids']);

        foreach($self as $id => $assemblyItem) {
            if($assemblyItem['status'] !== 'open') {
                continue;
            }
            if(!$assemblyItem['has_vote_required']) {
                // discard resolutions not subject to a vote
                continue;
            }
            $map_ownerships_ids = array_fill_keys($assemblyItem['involved_ownerships_ids'], true);

            // #memo AssemblyRepresentation are created only for validated mandates or for attendees present in person
            $representations = AssemblyRepresentation::search(['assembly_id', '=', $assemblyItem['assembly_id']])
                ->read(['attendee_id' => ['id', 'has_early_departure', 'user_id'], 'ownership_id', 'representation_type', 'assembly_mandate_id' => ['id', 'status', 'is_valid']]);

            foreach($representations as $representation) {
                $ownership_id = $representation['ownership_id'];
                if(!isset($map_ownerships_ids[$ownership_id])) {
                    // discard ownerships not affected by the resolution
                    continue;
                }

                if($representation['representation_type'] === 'proxy') {
                    if($representation['assembly_mandate_id']['status'] !== 'validated' || !$representation['assembly_mandate_id']['is_valid']) {
                        // discard ownerships for which representation mandate is not valid
                        continue;
                    }
                }

                // #memo - do not delete votes when reopening (or resync-ing): only create the missing ones (an attendee may have joined in the meantime)
                $assemblyVote = AssemblyVote::search([
                        ['condo_id', '=', $assemblyItem['condo_id']],
                        ['assembly_id', '=', $assemblyItem['assembly_id']],
                        ['assembly_item_id', '=', $id],
                        ['ownership_id', '=', $ownership_id],
                        ['assembly_attendee_id', '=', $representation['attendee_id']['id']]
                    ])
                    ->read(['status', 'cast_by'])
                    ->first();

                // reset vote status (votes requires confirmation - except for votes already casted for which the attendee has left)
                if($assemblyVote) {
                     $keep_votes = isset($values['keep_votes']) && $values['keep_votes'] === true;
                    if(!$keep_votes) {
                        if($assemblyVote['status'] === 'casted' && $representation['attendee_id']['has_early_departure']) {
                            // if vote is casted and attendee has left, leave it as is (must maintain 'cast_by')
                        }
                        elseif($assemblyVote['status'] !== 'pending' || $assemblyVote['cast_by'] !== null) {
                            // #memo - all non casted votes will be validated to their current vote_value at AssemblyItem closing
                            AssemblyVote::id($assemblyVote['id'])
                                ->update([
                                    'status'        => 'pending',
                                    'cast_by'       => null
                                ]);
                        }
                    }
                }
                else {
                    // create an empty vote (`status` = 'pending', `vote_value`= 'abstain')
                    $assemblyVote = AssemblyVote::create([
                            'condo_id'              => $assemblyItem['condo_id'],
                            'assembly_id'           => $assemblyItem['assembly_id'],
                            'assembly_item_id'      => $id,
                            'ownership_id'          => $ownership_id,
                            'assembly_attendee_id'  => $representation['attendee_id']['id']
                        ])
                        ->first();
                }

                // search for a valid vote intention and, if it exists, assign values and cast the vote
                $assemblyVoteIntention = AssemblyVoteIntention::search([
                        ['condo_id', '=', $assemblyItem['condo_id']],
                        ['assembly_id', '=', $assemblyItem['assembly_id']],
                        ['assembly_item_id', '=', $id],
                        ['ownership_id', '=', $ownership_id]
                    ])
                    ->read([
                        'representation_type',
                        'assembly_mandate_id',
                        'assembly_item_choice_id',
                        'vote_value'
                    ])
                    ->first();

                if (
                    $assemblyVoteIntention
                    && $assemblyVoteIntention['representation_type'] === $representation['representation_type']
                    && (
                        $assemblyVoteIntention['representation_type'] === 'owner'
                        || $assemblyVoteIntention['assembly_mandate_id'] === ($representation['assembly_mandate_id']['id'] ?? null)
                    )
                ) {
                    // cast the Vote, according to Vote Intention
                    AssemblyVote::id($assemblyVote['id'])
                        ->update([
                            'vote_value'                => $assemblyVoteIntention['vote_value'],
                            // #memo - assembly_item_choice_id might be null
                            'assembly_item_choice_id'   => $assemblyVoteIntention['assembly_item_choice_id']
                        ])
                        // #memo - if attendee do not related to a user, cast_by will be set to current user id
                        ->do('cast', ['user_id' => $representation['attendee_id']['user_id']]);
                }
            }

        }
    }

    /**
     * Refresh the whole list (children) if a parent is updated
     */
    protected static function doRefreshOrder($self) {
        $self->read(['state', 'assembly_id', 'has_parent_group', 'parent_group_id']);
        foreach($self as $id => $item) {
            if(!$item['assembly_id']) {
                continue;
            }

            $conditions = [
                ['assembly_id', '=', $item['assembly_id']],
                ['id', '<>', $id]
            ];

            if($item['has_parent_group']) {
                $conditions[] = ['parent_group_id', '=', $item['parent_group_id']];
            }
            else {
                $conditions[] = ['parent_group_id', 'is', null];
            }

            $count = count(self::search($conditions)->ids());
            self::id($id)
                ->update([
                    'state' => $item['state'],
                    'order' => $count + 1
                ]);
        }
    }

    protected static function doRefreshItemsCount($self) {
        $self->read(['parent_group_id']);
        foreach($self as $id => $assemblyItem) {
            if(!$assemblyItem['parent_group_id']) {
                continue;
            }
            self::id($assemblyItem['parent_group_id'])->update(['items_count' => null]);

        }
        $self->update(['items_count' => null]);
    }

    protected static function doRefreshSubitemsOrder($self) {
        $self->read(['children_items_ids']);
        foreach($self as $id => $assemblyItem) {
            self::ids($assemblyItem['children_items_ids'])->do('refresh_order');
        }
    }

    protected static function doRefreshHasVote($self) {
        $self->read(['has_parent_group', 'children_items_ids' => ['has_vote_required']]);
        foreach($self as $id => $assemblyItem) {
            // applies only on parents items/groups
            if($assemblyItem['has_parent_group']) {
                continue;
            }
            $has_vote = false;
            foreach($assemblyItem['children_items_ids'] as $item) {
                if($item['has_vote_required']) {
                    $has_vote = true;
                    break;
                }
            }
            if($has_vote) {
                self::id($id)->update(['has_subvote_required' =>  true]);
            }
        }
    }

    protected static function defaultOrder($values) {
        $result = null;
        if(isset($values['assembly_id'])) {
            if(isset($values['parent_group_id'])) {
                $assemblyItem = AssemblyItem::id($values['parent_group_id'])->read(['children_items_ids'])->first();
                if($assemblyItem) {
                    $result = count($assemblyItem['children_items_ids']) + 1;
                }
            }
            else {
                $assembly = Assembly::id($values['assembly_id'])->read(['assembly_items_ids'])->first();
                if($assembly) {
                    $result = count($assembly['assembly_items_ids']) + 1;
                }
            }
        }
        return $result;
    }

    protected static function calcVotesCount($self) {
        $result = [];
        $self->read(['assembly_votes_ids']);
        foreach($self as $id => $assemblyItem) {
            $result[$id] = count($assemblyItem['assembly_votes_ids']);
        }
        return $result;
    }

    /**
     * #memo - local field `count_represented_shares` is taken under account in AssemblyVote::calcVoteWeight
     */
    protected static function doRefreshVoteResult($self) {
        $self->read([
                'has_choices',
                'majority',
                'count_represented_shares',
                'assembly_id' => ['count_owners', 'count_represented_owners', 'is_second_session'],
                'assembly_votes_ids' => ['status', 'vote_weight', 'vote_value', 'assembly_item_choice_id' => ['name']]
            ]);

        foreach($self as $id => $item) {
            $logs = [];

            if($item['has_choices']) {
                $logs[] = "Resolution {$item['name']} [$id] with multiple choices:";
                $result = '';
                $weights = [];
                $counts = [];
                $map_assembly_items = [];
                //#memo - multiple choices are not allowed for a voter attendee, and casting a vote implies that the choice is 'for'
                $count_votes = 0;
                foreach($item['assembly_votes_ids'] as $vote) {
                    if($vote['status'] === 'casted') {
                        ++$count_votes;
                    }
                }
                $logs[] = "Total ballots received: {$count_votes}";
                foreach($item['assembly_votes_ids'] as $vote) {
                    if($vote['status'] !== 'casted') {
                        // discard non casted votes
                        continue;
                    }
                    $assembly_item_choice_id = $vote['assembly_item_choice_id']['id'];
                    $map_assembly_items[$assembly_item_choice_id] = $vote['assembly_item_choice_id']['name'];
                    if(!isset($weights[$assembly_item_choice_id])) {
                        $weights[$assembly_item_choice_id] = 0.0;
                        $counts[$assembly_item_choice_id] = 0;
                    }
                    ++$counts[$assembly_item_choice_id];
                    $weights[$assembly_item_choice_id] += $vote['vote_weight'];
                }
                if(!empty($weights)) {
                    $selected_choice_id = array_keys($weights, max($weights))[0];
                    $result = $map_assembly_items[$selected_choice_id] ?? '';

                    $logs[] = "Votes weights by choice:";
                    foreach($weights as $choice_id => $sum_weight) {
                        $logs[] = sprintf("  - %s (%d votes): %.2f", $map_assembly_items[$choice_id] ?? "choice#{$choice_id}", $counts[$choice_id], $sum_weight);
                    }

                    $logs[] = "Selected choice: {$result}";
                }
                else {
                    $logs[] = "No valid votes recorded.";
                }
                self::id($id)->update(['vote_result_choice' => $result]);
            }
            else {
                $logs[] = "Resolution {$item['name']} [{$id}] without choices:";
                $result = '';

                $weights = ['for' => 0.0, 'against' => 0.0, 'abstain' => 0.0];
                $counts = ['for' => 0, 'against' => 0, 'abstain' => 0];

                $count_votes = 0;
                foreach($item['assembly_votes_ids'] as $vote) {
                    if($vote['status'] === 'casted') {
                        ++$count_votes;
                    }
                }
                $has_unanimity = true;

                foreach($item['assembly_votes_ids'] as $vote) {
                    if(!isset($vote['vote_value'], $vote['vote_weight'])) {
                        continue;
                    }
                    if($vote['vote_value'] !== 'for') {
                        $has_unanimity = false;
                    }
                    $weights[$vote['vote_value']] += $vote['vote_weight'];
                    ++$counts[$vote['vote_value']];
                }

                $logs[] = sprintf(
                        "Total ballots received: %d (for: %d, against: %d, abstain: %d)",
                        $count_votes,
                        $counts['for'],
                        $counts['against'],
                        $counts['abstain']
                    );

                $majority = $item['majority'] ?? null;

                // #memo - we have no guarantee that all concerned owners have taken part to the vote (abstention)
                // #memo - Art. 3.87 §8 - "Les décisions de l'assemblée générale sont prises à la majorité absolue des voix des copropriétaires présents ou représentés au moment du vote, sauf si la loi exige une majorité qualifiée. Les abstentions, les votes nuls et blancs ne sont pas considérés comme des voix émises pour le calcul de la majorité requise".
                // (abstentions are not taken in account for computation of the majority)
                $sum_votes = $weights['for'] + $weights['against'];
                $ratio = $sum_votes > 0 ? ($weights['for'] / $sum_votes) : 0.0;

                $epsilon = 1e-5;

                if($majority === 'absolute' && ($ratio - $epsilon) > 0.5 ) {
                    $result = 'approved';
                }
                elseif($majority === '2_3' && ($ratio + $epsilon) >= (2/3)) {
                    $result = 'approved';
                }
                elseif($majority === '4_5' && ($ratio + $epsilon) >= (4/5)) {
                    $result = 'approved';
                }
                // no vote against, nor abstention
                elseif($majority === 'unanimity' && $has_unanimity) {
                    // #memo - Art. 3.88 §4 Lorsque la loi exige l'unanimité de tous les copropriétaires et que celle-ci n'est pas atteinte à l'assemblée générale pour cause d'absence d'un ou plusieurs copropriétaires, une nouvelle assemblée générale sera réunie après un délai de trente jours au moins, lors de laquelle la décision en question pourra être prise à l'unanimité de tous les copropriétaires présents ou représentés.
                    if(
                        // assembly is a second session
                        $item['assembly_id']['is_second_session']
                        // a vote have been cast for each owner present or represented
                        && $count_votes == $item['assembly_id']['count_represented_owners']
                    ) {
                        $result = 'approved';
                    }
                    elseif(
                        // all owners are presents or represented
                        $item['assembly_id']['count_owners'] == $item['assembly_id']['count_represented_owners']
                        // a vote have been cast for each owner
                        && $count_votes == $item['assembly_id']['count_owners']
                    ) {
                        $result = 'approved';
                    }
                    else {
                        $result = 'rejected';
                    }
                }
                else {
                    $result = 'rejected';
                }

                $logs[] = "Vote weights summary:";
                foreach($weights as $vote_value => $sum_weight) {
                    $logs[] = sprintf("  - %s (%d votes): %.2f", ucfirst($vote_value), $counts[$vote_value], $sum_weight);
                }
                $logs[] = sprintf("  - ratio: %.2f%%", $ratio * 100);
                $logs[] = "Resolution result: {$result}";

                self::id($id)->update(['vote_result' => $result]);
            }
            self::id($id)->update(['logs' => implode("\n", $logs)]);
        }

    }

    protected static function onbeforeClose($self) {
        // validate all votes (cast)
        $self->read(['assembly_votes_ids' => ['status']]);
        foreach($self as $id => $assemblyItem) {
            foreach($assemblyItem['assembly_votes_ids'] as $assembly_vote_id => $assemblyVote) {
                if($assemblyVote['status'] === 'pending') {
                    // #memo - using the transition (and not the 'cast' action) will leave the cast_by to null
                    AssemblyVote::id($assembly_vote_id)->transition('cast');
                }
            }
        }
        $self->do('refresh_vote_result');
    }

    protected static function onafterClose($self) {
        $self->read(['assembly_id']);
        foreach($self as $id => $assemblyItem) {
            Assembly::id($assemblyItem['assembly_id'])->do('refresh_is_complete');
        }
    }

    protected static function onafterAdjourn($self) {
        $self->read(['assembly_id']);
        foreach($self as $id => $assemblyItem) {
            Assembly::id($assemblyItem['assembly_id'])->do('refresh_is_complete');
        }
    }

    protected static function onafterRevert($self) {
        $self->read([
            'assembly_id',
            'has_parent_group',
            'parent_group_id',
            'has_vote_required'
        ]);

        foreach($self as $id => $assemblyItem) {

            // #memo - if the item had already been voted, keep the existing votes
            // #memo - some attendee might have left in between
            /*
            1) Delete existing votes if any
            if($assemblyItem['has_vote_required']) {
                AssemblyVote::search([
                        ['assembly_item_id', '=', $id]
                    ])
                    ->delete(true);
            }
            */

            // 2) Revert parent group status if needed
            if($assemblyItem['has_parent_group'] && $assemblyItem['parent_group_id']) {
                self::id($assemblyItem['parent_group_id'])->update(['status' => 'pending']);
            }

            // 3) Refresh assembly completion status
            Assembly::id($assemblyItem['assembly_id'])->do('refresh_is_complete');
        }
    }

    protected static function onupdateAssemblyId($self) {
        $self->do('refresh_order');
    }

    protected static function onupdateParentGroupId($self) {
        $self->read(['assembly_id', 'parent_group_id']);
        foreach($self as $id => $assemblyItem) {
            Assembly::id($assemblyItem['assembly_id'])->do('refresh_items_order');
        }

        $self->do('refresh_order')
            // #memo - this also resets parent_group items_count
            ->do('refresh_items_count');
    }

    /**
     *  update  parent group items_count if parent_group_id is about to be set to null
     */
    protected static function onbeforeupdate($self, $values) {
        // matching_id is about to be reset to null
        if(array_key_exists('parent_group_id', $values) && $values['parent_group_id'] === null) {
            $self->read(['parent_group_id' => ['items_count']]);
            foreach($self as $id => $assemblyItem) {
                if($assemblyItem['parent_group_id']) {
                    $current_count = $assemblyItem['parent_group_id']['items_count'] ?? 0;
                    self::id($assemblyItem['parent_group_id']['id'])->update(['items_count' => max(0, $current_count - 1)]);
                }
            }
        }
    }

    /**
     * If a vote is required, it must have taken place.
     *
     */
    protected static function policyCanClose($self) {
        $result = [];
        $self->read(['status', 'has_vote_required', 'votes_count']);
        foreach($self as $id => $assemblyItem) {
            if($assemblyItem['status'] !== 'open') {
                $result[$id] = [
                        'not_open' => 'Assembly item must be open to be closed.'
                    ];
                continue;
            }
            if($assemblyItem['has_vote_required'] && $assemblyItem['votes_count'] <= 0) {
                $result[$id] = [
                        'no_votes' => 'Assembly item requires to be voted.'
                    ];
                continue;
            }
        }
        return $result;
    }

    /**
     * A resolution can be reopened only if it has already been closed or adjourned,
     * the assembly is still in progress, and no other resolution is currently open.
     * Reopening resets all previous votes and starts a new voting cycle.
     */
    protected static function policyCanReopen($self) {
        $result = [];

        $self->read([
            'status',
            'has_parent_group', 'parent_group_id',
            'assembly_id' => ['status', 'step']
        ]);

        foreach($self as $id => $assemblyItem) {

            // 1) Item must have already been processed
            if(!in_array($assemblyItem['status'], ['closed', 'adjourned'], true)) {
                $result[$id] = [
                    'item_not_reopenable' => 'Assembly item can only be reopened if it has been closed or adjourned.'
                ];
                continue;
            }

            // 2) Assembly must still be in progress
            if($assemblyItem['assembly_id']['status'] !== 'in_progress' || $assemblyItem['assembly_id']['step'] !== 'agenda_processing') {
                $result[$id] = [
                    'assembly_not_in_progress' => 'Assembly is not in progress.'
                ];
                continue;
            }

            // 3) No other item may be open (except parent)
            $openedItems = self::search([
                    ['assembly_id', '=', $assemblyItem['assembly_id']['id']],
                    ['status', '=', 'open']
                ]);

            foreach($openedItems as $openedItem) {
                // ignore parent - should be open
                if($assemblyItem['has_parent_group'] && $assemblyItem['parent_group_id'] === $openedItem['id']) {
                    continue;
                }
                $result[$id] = [
                    'other_item_opened' => 'Another assembly item is already open.'
                ];
                continue;
            }
        }

        return $result;
    }

    protected static function policyCanAdjourn($self) {
        $result = [];
        $self->read(['status']);
        foreach($self as $id => $assemblyItem) {
            if($assemblyItem['status'] !== 'open') {
                $result[$id] = [
                        'not_open' => 'Assembly item must be open to be marked as adjourned.'
                    ];
                continue;
            }
        }
        return $result;
    }

    protected static function policyCanRevert($self) {
        $result = [];
        $self->read(['status']);
        foreach($self as $id => $assemblyItem) {
            if($assemblyItem['status'] !== 'open') {
                $result[$id] = [
                        'item_closed' => 'Assembly item cannot be reverted.'
                    ];
                continue;
            }
        }
        return $result;
    }

    /**
     * An Assembly Item cannot be opened if:
     *   - the assembly is not open
     *   - the item is already open or closed
     *   - another item is still pending (not closed).
     *
     */
    protected static function policyCanOpen($self) {
        $result = [];
        $self->read(['status', 'has_parent_group', 'parent_group_id', 'assembly_id' => ['status']]);
        foreach($self as $id => $assemblyItem) {
            if($assemblyItem['status'] !== 'pending') {
                $result[$id] = [
                        'item_not_pending' => 'Assembly item cannot be opened (either closed or already opened).'
                    ];
                continue;
            }

            if($assemblyItem['assembly_id']['status'] !== 'in_progress') {
                $result[$id] = [
                        'assembly_not_in_progress' => 'Assembly is not in progress.'
                    ];
                continue;
            }

            $domain = [
                    ['assembly_id', '=', $assemblyItem['assembly_id']['id']],
                    ['status', '=', 'open'],
                    ['id', '<>', $id]
                ];

            if($assemblyItem['has_parent_group'] && $assemblyItem['parent_group_id']) {
                $domain[] = ['id', '<>', $assemblyItem['parent_group_id']];
            }

            $openedItem = self::search($domain)
                ->first();

            if($openedItem) {
                $result[$id] = [
                        'other_item_opened' => 'Another item is still opened.'
                    ];
                continue;
            }

        }
        return $result;
    }

    protected static function policyCanVote($self): array {
        $result = [];
        $self->read(['status', 'assembly_id' => ['status']]);
        foreach($self as $id => $assemblyItem) {
            if($assemblyItem['status'] === 'closed') {
                $result[$id] = [
                        'invalid_status' => 'Votes for assembly item are closed (already voted).'
                    ];
                continue;
            }
            if($assemblyItem['assembly_id']['status'] !== 'in_progress') {
                $result[$id] = [
                        'invalid_status' => 'Assembly is not in progress.'
                    ];
                continue;
            }
        }
        return $result;
    }

    /**
     * Expected args in $values map are:
     * - ownership_id
     * - vote_value
     */
    protected static function doCastVote($self, $values) {
        if(!isset($values['attendee_id'], $values['ownership_id'], $values['vote_value'])) {
            throw new \Exception('missing_param', EQ_ERROR_INVALID_PARAM);
        }

        $self->read(['condo_id', 'assembly_id']);

        foreach($self as $id => $assemblyItem) {
            if(!$assemblyItem['condo_id']) {
                continue;
            }
            $vote = AssemblyVote::search([
                    ['condo_id', '=', $assemblyItem['condo_id']],
                    ['assembly_item_id', '=', $id],
                    ['ownership_id', '=', $values['ownership_id']]
                ])
                ->read(['status'])
                ->first();

            if($vote && $vote['status'] === 'casted') {
                throw new \Exception('vote_already_casted', EQ_ERROR_NOT_ALLOWED);
            }

            $representation = AssemblyRepresentation::search([
                    ['assembly_id', '=', $assemblyItem['assembly_id']],
                    ['ownership_id', '=', $values['ownership_id']],
                    ['attendee_id', '=', $values['attendee_id']]
                ])
                ->first();

            if(!$representation) {
                throw new \Exception('attendee_not_allowed_to_vote', EQ_ERROR_NOT_ALLOWED);
            }

            if(!$vote) {
                $vote = AssemblyVote::create([
                        'condo_id'              => $assemblyItem['condo_id'],
                        'assembly_id'           => $assemblyItem['assembly_id'],
                        'assembly_item_id'      => $id,
                        'assembly_attendee_id'  => $values['attendee_id'],
                        'ownership_id'          => $values['ownership_id'],
                        'vote_value'            => $values['vote_value']
                    ])
                    ->first();
            }
            else {
                AssemblyVote::id($vote['id'])->update([
                    'vote_value' => $values['vote_value']
                ]);
            }
            // #memo - cast_by will be set to current user id
            AssemblyVote::id($vote['id'])->do('cast');
        }
    }

    protected static function doReopen($self) {
        $self
            ->update(['status' => 'open'])
            // set back to 'pending'
            ->transition('revert')
            ->transition('open');
    }

    protected static function calcCountRepresentedShares($self) {
        $result = [];
        $self->read(['has_vote_required', 'apportionment_id', 'assembly_id' => ['id', 'status', 'step', 'assembly_date']]);
        foreach($self as $id => $assemblyItem) {
            if(!$assemblyItem['has_vote_required']) {
                continue;
            }
            // make sure we compute value when all required data is known
            if($assemblyItem['assembly_id']['status'] !== 'in_progress' || $assemblyItem['assembly_id']['step'] !== 'agenda_processing') {
                continue;
            }

            // 1) identify the lots
            $property_lots_ids = [];

            $ownerships_ids = [];
            $representations = AssemblyRepresentation::search([
                    ['assembly_id', '=', $assemblyItem['assembly_id']['id']]
                ])
                ->read(['ownership_id']);
            foreach($representations as $representation) {
                $ownerships_ids[] = $representation['ownership_id'];
            }

            $ownerships = Ownership::ids($ownerships_ids)
                ->read(['property_lot_ownerships_ids' => ['property_lot_id', 'date_to']]);

            foreach($ownerships as $ownership) {
                foreach($ownership['property_lot_ownerships_ids'] as $propertyLotOwnership) {
                    if(!$propertyLotOwnership['date_to'] || $propertyLotOwnership['date_to'] > $assemblyItem['assembly_id']['assembly_date']) {
                        $property_lots_ids[] = $propertyLotOwnership['property_lot_id'];
                    }
                }
            }

            // 2) find the targeted apportionment
            if(!$assemblyItem['apportionment_id']) {
                continue;
            }
            $apportionment = Apportionment::id($assemblyItem['apportionment_id'])->first();

            // 3) get the total shares for the targeted lots
            if(!$apportionment) {
                continue;
            }

            $apportionmentShares = PropertyLotApportionmentShare::search([
                    ['apportionment_id', '=', $apportionment['id']],
                    ['property_lot_id', 'in', $property_lots_ids],
                ])
                ->read(['property_lot_shares']);

            $shares = 0;
            foreach($apportionmentShares as $apportionmentShare) {
                $shares += $apportionmentShare['property_lot_shares'];
            }

            $result[$id] = $shares;
        }
        return $result;
    }

    protected static function calcDocumentsCount($self) {
        $result = [];
        $self->read(['documents_ids']);
        foreach($self as $id => $item) {
            $result[$id] = count($item['documents_ids']);
        }
        return $result;
    }

    protected static function calcAttachmentDocumentSubtypeId($self) {
        $result = [];
        $document_subtype_id = null;

        $documentType = DocumentType::search(['code', '=', 'general_assembly_document'])->first();
        if($documentType) {
            $documentSubtype = DocumentSubtype::search([
                    ['document_type_id', '=', $documentType['id']],
                    ['code', '=', 'appendix']
                ])
                ->first();
            $document_subtype_id = $documentSubtype['id'] ?? null;
        }

        foreach($self as $id => $assemblyItem) {
            $result[$id] = $document_subtype_id;
        }

        return $result;
    }


    /**
     * Retrieve the ownerships that are affected by the Assembly Item (Resolution), no matter their represented or not.
     *
     */
    protected static function calcInvolvedOwnershipsIds($self) {
        $result = [];
        $self->read(['apportionment_id', 'assembly_id' => ['assembly_date']]);

        foreach($self as $id => $assemblyItem) {

            $map_ownerships_ids = [];

            // identify the lots
            $property_lots_ids = [];

            if(!$assemblyItem['apportionment_id']) {
                continue;
            }

            $apportionment = Apportionment::id($assemblyItem['apportionment_id'])
                ->read(['apportionment_shares_ids' => ['property_lot_id']])
                ->first();

            if(!$apportionment) {
                continue;
            }

            foreach($apportionment['apportionment_shares_ids'] as $apportionmentShare) {
                $property_lots_ids[] = $apportionmentShare['property_lot_id'];
            }

            $propertyLotOwnerships = PropertyLotOwnership::search(['property_lot_id', 'in', $property_lots_ids])
                ->read(['date_to', 'ownership_id']);

            foreach($propertyLotOwnerships as $propertyLotOwnership) {
                if(is_null($propertyLotOwnership['date_to']) || $propertyLotOwnership['date_to'] >= $assemblyItem['assembly_id']['assembly_date']) {
                    $map_ownerships_ids[$propertyLotOwnership['ownership_id']] = true;
                }
            }

            $result[$id] = array_keys($map_ownerships_ids);
        }
        return $result;
    }

    protected static function canupdate($self, $values) {
        $self->read(['has_vote_required', 'apportionment_id', 'assembly_id' => ['status', 'is_second_session']]);
        foreach($self as $id => $assemblyItem) {
            if($assemblyItem['has_vote_required'] || (isset($values['has_vote_required']) && $values['has_vote_required'])) {
                if(!isset($values['apportionment_id']) && !isset($assemblyItem['apportionment_id'])) {
                    return ['apportionment_id' => ['apportionment_required' => 'If vote is required, an apportionment must be defined.']];
                }
            }
            if($assemblyItem['assembly_id']['is_second_session']) {
                $allowed_fields = ['status', 'name', 'description_call', 'description_minutes', 'description_ballot', 'votes_ids', 'votes_count', 'vote_result', 'logs'];
                if(count(array_diff(array_keys($values), $allowed_fields)) > 0) {
                    return ['assembly_id' => ['second_session_assembly_cannot_be_changed' => 'Items from a second session assembly cannot be changed.']];
                }
            }
            if($assemblyItem['assembly_id']['status'] !== 'pending') {
                $allowed_fields = ['status', 'name', 'description_call', 'description_minutes', 'description_ballot', 'votes_ids', 'votes_count', 'vote_result', 'logs'];
                if(count(array_diff(array_keys($values), $allowed_fields)) > 0) {
                    return ['assembly_id' => ['published_assembly_cannot_be_changed' => 'Once published, assembly items cannot be changed.']];
                }
            }
            if(isset($values['has_parent_group']) && $values['has_parent_group']) {
                if(!isset($values['parent_group_id'])) {
                    return ['parent_group_id' => ['parent_must_be_defined_for_subgroup' => 'If subgroup, an item must target a parent group.']];
                }
            }
        }
        return parent::canupdate($self, $values);
    }

    public static function onchange($event, $values) {
        $result = [];
        if(isset($event['has_vote_required']) && $event['has_vote_required']) {
            if(isset($values['assembly_id'])) {
                $assembly = Assembly::id($values['assembly_id'])->read(['condo_id'])->first();
                $apportionment = Apportionment::search([['condo_id', '=', $assembly['condo_id']], ['is_statutory', '=', 'true']])->read(['id', 'name'])->first();
                if($apportionment) {
                    $result['apportionment_id'] = [
                        'id' => $apportionment['id'],
                        'name' => $apportionment['name']
                    ];
                }
            }
        }
        return array_merge(parent::onchange($event, $values), $result);
    }
}
