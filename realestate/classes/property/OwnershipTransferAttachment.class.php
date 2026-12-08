<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/
namespace realestate\property;

class OwnershipTransferAttachment extends \equal\orm\Model {

    public static function getColumns() {
        return [

            'condo_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\property\Condominium',
                'description'       => 'Condominium the attachment relates to.',
                'required'          => true
            ],

            'ownership_transfer_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'realestate\property\OwnershipTransfer',
                'description'       => 'Ownership transfer the attachment relates to.',
                'required'          => true,
                'ondelete'          => 'cascade'
            ],

            'document_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'documents\Document',
                'description'       => 'EDMS document attached to the ownership transfer.',
                'required'          => true,
                'domain'            => [
                    [ ['condo_id', '=', 'object.condo_id'] ]
                ]
            ],

            'attachment_section' => [
                'type'              => 'string',
                'description'       => 'Pseudo type (type+subtype) of target document.',
                'selection'         => [
                    'all',
                    'general_assembly_minutes',
                    'expense_statement',
                    'balance_sheet'
                ],
                'default'           => 'all'
            ],

            'attachment_target' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'selection'         => [
                    'paragraph_1',
                    'paragraph_2'
                ],
                'description'       => 'Role of the document in the ownership transfer process.',
                'function'          => 'calcAttachmentTarget',
                'store'             => true,
                'instant'           => true
            ],

            'old_ownership_id' => [
                'type'              => 'computed',
                'result_type'       => 'many2one',
                'description'       => "The condominium the property lot belongs to.",
                'foreign_object'    => 'realestate\ownership\Ownership',
                'relation'          => ['ownership_transfer_id' => 'old_ownership_id'],
                'store'             => true,
                'instant'           => true
            ]

        ];
    }

    protected static function calcAttachmentTarget($self) {
        $result = [];
        $self->read(['ownership_transfer_id' => ['status']]);
        foreach($self as $id => $ownershipTransferAttachment) {
            if(!isset($ownershipTransferAttachment['ownership_transfer_id'], $ownershipTransferAttachment['ownership_transfer_id']['status'])) {
                continue;
            }
            $result[$id] =
                in_array($ownershipTransferAttachment['ownership_transfer_id']['status'], ['pending', 'open'], true)
                ? 'paragraph_1'
                : 'paragraph_2';
        }
        return $result;
    }

    protected static function onupdateGeneralAssemblyMinutesDocumentId($self) {
        $self->read(['general_assembly_minutes_document_id']);
        foreach($self as $id => $ownershipTransferAttachment) {
            self::id($id)->update(['document_id' => $ownershipTransferAttachment['general_assembly_minutes_document_id']]);
        }
    }

    protected static function onupdateExpenseStatementDocumentId($self) {
        $self->read(['expense_statement_document_id']);
        foreach($self as $id => $ownershipTransferAttachment) {
            self::id($id)->update(['document_id' => $ownershipTransferAttachment['expense_statement_document_id']]);
        }
    }

    protected static function onupdateBalanceSheetDocumentId($self) {
        $self->read(['balance_sheet_document_id']);
        foreach($self as $id => $ownershipTransferAttachment) {
            self::id($id)->update(['document_id' => $ownershipTransferAttachment['balance_sheet_document_id']]);
        }
    }

}