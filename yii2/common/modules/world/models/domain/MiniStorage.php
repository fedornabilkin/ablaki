<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use yii\db\{Connection, Query};

/** Resource stockpiles are distinct from portable chests and full warehouse buildings. */
final class MiniStorage
{
    public const CAPACITY = 5;
    public const STACK_LIMIT = 100;

    public static function slotLimit(Connection $db, array $storage): ?int
    {
        if ($storage['kind'] !== 'stockpile' || empty($storage['node_id']) || !$db->schema->getTableSchema('world_node')->getColumn('hierarchy_level')) return null;
        return (new Query())->from('world_node')->where(['id' => $storage['node_id'], 'node_type' => 'CHEST'])->exists($db) ? self::STACK_LIMIT : null;
    }
    public static function permitsParent(Node $parent): bool
    {
        $settings = json_decode($parent->settings_json ?: '{}', true) ?: [];
        // Historical implicit warehouses have no capacity setting and must retain their upgrade path.
        return $parent->node_type !== 'CHEST' && empty($settings['storage_capacity']);
    }

    /** Check all stacks before the deposit, under the inventory writer's locks. */
    public static function missingMineResource(Connection $db, array $storage, array $item): bool
    {
        if ($storage['kind'] !== 'stockpile' || empty($storage['node_id']) || ($item['kind'] ?? '') !== 'material') return false;
        if ((new Query())->from('craft_inventory')->where(['storage_id' => $storage['id'], 'item_id' => $item['id']])
            ->andWhere(['>', 'item_quantity', 0])->exists($db)) return false;
        if (!$db->schema->getTableSchema('world_node')?->getColumn('template_id')) return false;
        return (new Query())->from(['s' => 'world_node'])->innerJoin(['m' => 'world_node'], '(m.id = s.parent_id OR m.id = s.id)')
            ->innerJoin(['t' => 'world_template'], 't.id = m.template_id')
            ->where(['s.id' => $storage['node_id'], 's.status' => 'active', 'm.status' => 'active', 't.code' => 'mine'])->exists($db);
    }
}
