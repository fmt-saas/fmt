<?php
/*
    Developed by Yesbabylon - https://yesbabylon.com
    (c) 2025-2026 Yesbabylon SA
    Licensed under the GNU AGPL v3 License - https://www.gnu.org/licenses/agpl-3.0.html
*/

namespace sale\catalog;

use equal\orm\Model;

class Family extends Model {

	public static function getName(): string {
        return "Product Family";
    }

    public static function getDescription(): string {
        return "A Product Family is a group of goods produced under the same brand. Families support hierarchy.";
    }

    public static function getColumns(): array {
        return [

            'name' => [
                'type'              => 'string',
                'description'       => "Name of the product family. A family is a group of goods produced under the same brand.",
                'required'          => true,
                'multilang'         => true,
                'unique'            => true,
                'dependents'        => ['path']
            ],

            'children_ids' => [ 
                'type'              => 'one2many', 
                'foreign_object'    => 'sale\catalog\Family', 
                'foreign_field'     => 'parent_id',
                'description'       => "Product families that belongs to current family, if any."
            ],

            'parent_id' => [
                'type'              => 'many2one',
                'foreign_object'    => 'sale\catalog\Family',
                'description'       => "Product Family which current family belongs to, if any.",
                'dependents'        => ['path'],
                'domain'            => ['id', '<>', 'object.id']
            ],

            'path' => [
                'type'              => 'computed',
                'result_type'       => 'string',
                'description'       => "Full path of the family with ancestors.",
                'store'             => true,
                'function'          => 'calcPath',
                'dependents'        => ['children_ids' => ['path']]
            ],

            'product_models_ids' => [
                'type'              => 'one2many',
                'foreign_object'    => 'sale\catalog\ProductModel',
                'foreign_field'     => 'family_id',
                'description'       => "Product models which current product belongs to the family."
            ]

        ];
    }

    protected static function calcPath($self): array {
        $result = [];
        $self->read(['name', 'parent_id']);
        foreach($self as $id => $family) {
            $result[$id] = self::addParentPath($family['name'], $family['parent_id']);
        }

        return $result;
    }

    public static function addParentPath($path, $parent_id = null): string {
        if(is_null($parent_id)) {
            return $path;
        }

        $parent_family = self::id($parent_id)
            ->read(['name', 'parent_id'])
            ->first();

        return self::addParentPath(
            $parent_family['name'].'/'.$path,
            $parent_family['parent_id']
        );
    }

    public static function canupdate($self, $values): array {
        if(isset($values['parent_id'])) {
            $value_parent_ids = self::getParentIds($values['parent_id']);

            $self->read(['parent_id']);
            foreach($self as $id => $family) {
                if($values['parent_id'] === $id || in_array($id, $value_parent_ids)) {
                    return ['parent_id' => ['invalid' => "A family cannot be parent of itself."]];
                }
            }
        }

        if(isset($values['name']) && preg_match('/[#$%^&*()+=\-\[\]\';,.\/{}|":<>?~\\\\]/', $values['name'])) {
            return ['name' => ['invalid' => 'Special characters not allowed in name.']];
        }

        return parent::canupdate($self, $values);
    }

    public static function getParentIds($id, $ids = []): array {
        $family = self::id($id)
            ->read(['parent_id'])
            ->first();

        if(!is_null($family['parent_id'])) {
            return self::getParentIds(
                $family['parent_id'],
                array_merge([$family['parent_id']], $ids)
            );
        }

        return $ids;
    }
}
