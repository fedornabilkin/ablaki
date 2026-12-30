<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{BuildWork, Registry};
use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

/** One public level. Never hydrate player cards, owner, storage or survey data. */
final class PublicAtlas
{
    public function __construct(private readonly Connection $db) {}

    private function visible(int $root): Query
    {
        // Every physical step must have both an open anchor and its actual
        // parent in this path. Only the active root has no parent placement.
        // Virtual survey tiles have no world_node and are never link targets.
        $blocked = (new Query())->select('path.descendant_id')->from(['path' => 'world_node_closure'])
            ->leftJoin(['a' => 'world_node'], 'a.id=path.ancestor_id')
            ->leftJoin(['up' => 'world_node_closure'],
                'up.descendant_id=path.descendant_id AND up.ancestor_id=a.parent_id AND up.distance=path.distance+1')
            ->leftJoin(['cell' => 'world_map_cell'], 'cell.parent_id=a.parent_id AND cell.x=a.position_x AND cell.y=a.position_y')
            ->where('path.descendant_id=n.id')
            ->andWhere(['or', ['a.id'=>null], ['a.root_id'=>null], ['<>','a.root_id',$root],
                ['a.visibility'=>null], ['<>','a.visibility','public'], ['a.status'=>null], ['a.status'=>'archived'],
                ['a.node_type'=>['CHEST','BED']], ['a.code'=>Casino::CODE],
                ['and', ['a.id'=>$root], ['or', ['<>','a.node_type','WORLD'], ['not', ['a.parent_id'=>null]]]],
                ['and', ['<>','a.id',$root], ['or', ['up.ancestor_id'=>null], ['cell.state'=>null], ['<>','cell.state','open']]]]);
        return (new WorldAccessPolicy(0))->filter((new Query())->from(['n' => 'world_node']))
            ->andWhere(['n.root_id' => $root, 'n.visibility' => 'public'])
            ->andWhere(['not exists', $blocked])
            ->andWhere(['exists', (new Query())->select('ancestor_id')->from('world_node_closure')
                ->where('ancestor_id=n.id AND descendant_id=n.id AND distance=0')])
            ->andWhere(['exists', (new Query())->select('descendant_id')->from('world_node_closure')
                ->where(['ancestor_id' => $root])->andWhere('descendant_id=n.id')]);
    }

    /** Re-evaluate a page of public stories at read time, including socket replay. */
    public function storyTargets(int $root, array $ids): array
    {
        // An older journal-only schema may still serve text, never map links.
        if (!$ids || !$this->db->getTableSchema('world_map_cell')
            || !isset($this->db->getTableSchema('world_node')->columns['position_x'])) return [];
        return array_fill_keys($this->visible($root)->select('n.id')
            ->andWhere(['n.id'=>array_unique($ids)])->column($this->db), true);
    }

    public function page(?int $id): array
    {
        $root = Registry::worldId();
        $empty = ['path' => [], 'items' => [], 'cells' => []];
        if (!$root && !$id) return $empty;
        $id ??= $root;
        $visible = $root ? $this->visible($root) : null;
        if (!$visible || !(clone $visible)->andWhere(['n.id' => $id])->exists($this->db)) {
            throw new GameError('NODE_NOT_FOUND', 'Карта недоступна.', 404);
        }
        $path = (clone $visible)->select('n.*')->innerJoin(['trail' => 'world_node_closure'], 'trail.ancestor_id=n.id')
            ->andWhere(['trail.descendant_id' => $id])->orderBy(['trail.distance' => SORT_DESC])->all($this->db);
        if (!$path || (int)$path[0]['id'] !== $root || (int)end($path)['id'] !== $id) {
            throw new GameError('NODE_NOT_FOUND', 'Карта недоступна.', 404);
        }
        $items = (clone $visible)->andWhere(['n.parent_id' => $id])->orderBy('n.id')->limit(501)->all($this->db);
        $cells = (new Query())->select(['x', 'y', 'state'])->from('world_map_cell')
            ->where(['parent_id' => $id, 'state' => 'open'])->orderBy(['x'=>SORT_ASC, 'y'=>SORT_ASC])->limit(2501)->all($this->db);
        if (count($items) > 500 || count($cells) > 2500) {
            throw new GameError('MAP_LIMIT', 'Карта слишком велика для просмотра.', 422);
        }
        $rows = [...$path, ...$items];
        $ids = array_column($rows, 'id');
        $presence = new WorldPresence($this->db);
        // Aggregate occupied public destinations in SQL. Never materialise the
        // world's node tree or the identities of residents in the controller.
        $counts = $presence->ready() ? (clone $visible)
            ->innerJoin(['occupied' => $presence->occupancy()], 'occupied.node_id=n.id')
            ->innerJoin(['branch' => 'world_node_closure'], 'branch.descendant_id=n.id')
            ->andWhere(['branch.ancestor_id' => $ids])
            ->select(['branch.ancestor_id', 'count' => new \yii\db\Expression('SUM([[occupied.count]])')])
            ->groupBy('branch.ancestor_id')->indexBy('ancestor_id')->all($this->db) : [];
        $work = (new Query())->select('b.node_id')->from(['b' => 'world_build'])
            ->innerJoin(['w' => 'world_build_work'], 'w.build_id=b.id')
            ->where(['b.node_id' => $ids, 'b.status' => 'building', 'w.ended_at' => null])
            ->andWhere(['>', 'w.last_seen_at', time() - BuildWork::HEARTBEAT_SECONDS])->distinct()->column($this->db);
        $kinds = (new WorldQuery($this->db, new WorldAccessPolicy(0)))->mapKinds($rows);
        $card = static fn(array $row) => self::card($row, $kinds[$row['template_id']] ?? null,
            (int)($counts[$row['id']]['count'] ?? 0), in_array($row['id'], $work));
        return ['path' => array_map($card, $path), 'items' => array_map($card, $items),
            'cells' => array_map(NodeCardView::cell(...), $cells),
            'exteriors' => (new PublicExteriors($this->db))->at(end($path))];
    }

    public static function card(array $row, ?string $kind, int $count, bool $working): array
    {
        $geometry = NodeCardView::geometry($row);
        $footprint = $geometry['footprint'];
        return [
            'id' => (int)$row['id'], 'type' => $row['node_type'], 'label' => $row['label'] ?: $row['name'],
            'status' => $row['status'], 'coordinates' => $geometry['coordinates'], 'map' => NodeCardView::bounds($row),
            'footprint' => $footprint ? array_map(static fn($p) => ['x'=>(int)$p['x'], 'y'=>(int)$p['y']], $footprint) : null,
            'plot_kind' => $row['plot_kind'] ?? null, 'map_kind' => $kind,
            'presence_count' => $count, 'working' => $working,
        ];
    }
}
