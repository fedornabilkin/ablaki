<?php
namespace common\modules\world\modules\economy\models\domain;

use common\modules\world\domain\NodeStructure;
use common\modules\world\models\domain\WorldAccessPolicy;
use common\modules\world\support\GameError;
use yii\db\Connection;
use yii\db\Query;

/** Use current placement, never the levy recipient, to decide where a budget belongs. */
final class BudgetTree
{
    private function __construct(public readonly ?BudgetNode $root, public readonly array $otherRecipients = []) {}

    public static function load(Connection $db, int $user, array $place, bool $withRecipients = false): self
    {
        if (!$place['permissions']['storage']) throw new GameError('FINANCE_OWNER_REQUIRED', 'Сбор доступен владельцу объекта.', 403);
        if (!$place['has_finances']) throw new GameError('PARENT_BUDGET_REQUIRED', 'Откройте бюджет родительского объекта.', 422);
        if ($place['status'] !== 'active') return new self(null);
        $source = $place['id'];
        $inactive = (new Query())->select('c.descendant_id')->from(['c' => 'world_node_closure'])
            ->innerJoin(['ancestor' => 'world_node'], '[[ancestor.id]]=[[c.ancestor_id]]')->where(['<>', 'ancestor.status', 'active']);
        $columns = $db->schema->getTableSchema('world_node')->columns;
        $common = isset($columns['hierarchy_level']);
        $query = (new Query())->from(['n' => 'world_node'])
            ->select(['n.id', 'n.name', 'n.parent_id', 'n.node_type', 'path.distance', 'account_id' => 'a.id',
                'account_revision' => 'a.revision', 'a.amount', 'a.reserved'])
            ->leftJoin(['path' => 'world_node_closure'], '[[path.descendant_id]]=[[n.id]] AND [[path.ancestor_id]]=:source', [':source' => $source])
            ->leftJoin(['s' => 'economy_subject'], '[[s.node_id]]=[[n.id]]')
            ->leftJoin(['a' => 'economy_account'], ['and', '[[a.subject_id]]=[[s.id]]', ['a.role' => 'budget', 'a.currency' => 'Cr']])
            ->where(['n.root_id' => $place['root_id'], 'n.owner_user_id' => $user, 'n.status' => 'active'])
            ->andWhere(['not in', 'n.id', $inactive]);
        if (isset($columns['settings_json'])) $query->addSelect('n.settings_json');
        if (!$common) $query->leftJoin(['b' => 'world_building'], '[[b.node_id]]=[[n.id]]')->addSelect('b.building_kind');

        $scope = ['or', ['not', ['path.distance' => null]]];
        if ($withRecipients) {
            // Gardens and relocated financial children may still receive grants outside this branch.
            $query->leftJoin(['r' => 'economy_parent_rule'], '[[r.subject_id]]=[[s.id]]')
                ->leftJoin(['h' => 'economy_parent_history'], '[[h.id]]=[[r.history_id]] AND [[h.subject_id]]=[[s.id]] AND [[h.revision]]=[[r.revision]]')
                ->leftJoin(['parent' => 'economy_subject'], '[[parent.id]]=[[h.parent_subject_id]]')
                ->addSelect(['history_id' => 'h.id']);
            $scope[] = ['parent.node_id' => $source];
            if ($db->schema->getTableSchema('world_garden_purchase')) {
                $scope[] = ['n.id' => (new Query())->select('p.node_id')->from(['p' => 'world_garden_purchase'])
                    ->innerJoin(['m' => 'world_membership'], '[[m.id]]=[[p.membership_id]]')
                    ->where(['m.starter_site_id' => $source, 'm.user_id' => $user])];
            }
        }
        $rows = (new WorldAccessPolicy($user))->filter($query)->andWhere($scope)
            ->orderBy(['n.name' => SORT_ASC, 'n.id' => SORT_ASC])->all($db);
        $nodes = $children = $other = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            if (isset($nodes[$id])) throw self::invalid();
            $leaf = $common ? NodeStructure::isLeaf($row)
                : in_array($row['node_type'], ['ROOM', 'BED'], true) || $row['building_kind'] === 'warehouse';
            if ($leaf) continue; // Structural leaves share their parent's account.
            if ($row['distance'] === null) {
                if (isset($row['history_id'], $row['account_id'])) $other[] = ['id' => $id, 'name' => $row['name'], 'parent_id' => null];
                continue;
            }
            $nodes[$id] = $row;
            $children[(int)$row['parent_id']][] = $id;
        }
        if (!isset($nodes[$source])) return new self(null);
        // Only children connected all the way to the owned root can be reached.
        return new self(self::assemble($source, $nodes, $children, 0), $other);
    }

    private static function assemble(int $id, array &$nodes, array &$children, int $depth): BudgetNode
    {
        if (!isset($nodes[$id]) || $depth > OwnedFinanceHierarchy::MAX_DEPTH) throw self::invalid();
        $row = $nodes[$id];
        unset($nodes[$id]);
        $branch = [];
        foreach ($children[$id] ?? [] as $child) {
            $branch[] = self::assemble($child, $nodes, $children, $depth + 1);
        }
        $balance = AccountBalanceView::fromRow($row);
        return new BudgetNode($id, $row['name'], isset($row['account_id']) ? (int)$row['account_id'] : null,
            isset($row['account_revision']) ? (int)$row['account_revision'] : null,
            $balance->amount, $balance->available(), isset($row['history_id'], $row['account_id']), $branch);
    }

    private static function invalid(): GameError
    {
        return new GameError('FINANCE_HIERARCHY_INVALID', 'Проверьте связи объектов и их бюджетов.', 503);
    }
}
