<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{BuildWork, Registry};
use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

/** One public level. Never hydrate player cards, owner, storage or survey data. */
final class PublicAtlas
{
    public function __construct(private readonly Connection $db) {}

    private function placed(int $root, bool $story = false): Query
    {
        // Every physical step must have both a recorded anchor and its actual
        // parent in this path. Only the active root has no parent placement.
        // Virtual survey tiles have no world_node and are never link targets.
        $blocked = (new Query())->select('path.descendant_id')->from(['path' => 'world_node_closure'])
            ->leftJoin(['a' => 'world_node'], 'a.id=path.ancestor_id')
            ->leftJoin(['up' => 'world_node_closure'],
                'up.descendant_id=path.descendant_id AND up.ancestor_id=a.parent_id AND up.distance=path.distance+1')
            ->leftJoin(['parent' => 'world_node'], 'parent.id=a.parent_id')
            ->leftJoin(['cell' => 'world_map_cell'], 'cell.parent_id=a.parent_id AND cell.x=a.position_x AND cell.y=a.position_y')
            ->where('path.descendant_id=n.id');
        $invalid = ['or',
                ['a.id'=>null], ['a.root_id'=>null], ['<>','a.root_id',$root],
                ['a.visibility'=>null], ['not in','a.visibility',['public','private']],
                ['a.status'=>null], ['not in','a.status',['active','planned','constructing']],
                ['and', ['a.id'=>$root], ['or', ['<>','a.node_type','WORLD'], ['not', ['a.parent_id'=>null]]]],
                ['and', ['<>','a.id',$root], ['or', ['up.ancestor_id'=>null], ['cell.state'=>null], ['not in','cell.state',['closed','discovered','open']],
                    ['parent.id'=>null], 'a.position_x < parent.map_origin_x OR a.position_x >= parent.map_origin_x + parent.map_width',
                    'a.position_y < parent.map_origin_y OR a.position_y >= parent.map_origin_y + parent.map_height']]];
        // Geometry is public. A location in the activity feed still needs its own
        // audience check, including on replay of an already published story.
        if ($story) {
            $invalid[] = ['<>','cell.state','open'];
            $invalid[] = ['a.visibility'=>'private'];
            $invalid[] = ['a.node_type'=>['CHEST','BED']];
            $invalid[] = ['a.code'=>Casino::CODE];
        }
        $blocked->andWhere($invalid);
        return (new Query())->from(['n'=>'world_node'])->where(['n.root_id'=>$root])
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
        if (!$ids || !$this->db->getTableSchema('world_map_cell')) return [];
        $columns = $this->db->getTableSchema('world_node')->columns;
        if (!isset($columns['position_x'], $columns['map_origin_x'], $columns['map_width'])) return [];
        return array_fill_keys($this->placed($root, true)->select('n.id')
            ->andWhere(['n.id'=>array_unique($ids)])->column($this->db), true);
    }

    /** Complete an authorised Atlas page with geometry only. The private tree
     * and its commands are never hydrated for visitors. */
    public function visualChildren(int $root, int $parent, int $viewer): array
    {
        $rows = $this->placed($root)->andWhere(['n.parent_id'=>$parent, 'n.visibility'=>'private'])
            ->andWhere(['or', ['n.owner_user_id'=>null], ['<>','n.owner_user_id',$viewer]])
            ->leftJoin(['t'=>'world_template'], 't.id=n.template_id')
            ->select(['n.id','n.node_type','n.status','n.position_x','n.position_y','n.map_width','n.map_height',
                'n.map_origin_x','n.map_origin_y','n.footprint_json','n.template_id','n.plot_kind','label'=>'t.name'])
            ->orderBy('n.id')->limit(500)->all($this->db);
        if (!$rows) return [];
        $kinds = (new WorldQuery($this->db,new WorldAccessPolicy(0)))->mapKinds($rows);
        return array_map(static function ($row) use ($kinds) {
            $row['label'] = $row['label'] ?: 'Объект';
            $card = self::card($row,$kinds[$row['template_id']] ?? null,0,false);
            unset($card['presence_count'], $card['working']);
            return $card;
        },$rows);
    }

    /** Internal post-commit hints, batched once for all viewers. Never send a personal identifier or an action. */
    public function changedCamps(array $nodes): array
    {
        if (!$nodes || !($root = Registry::worldId())) return [];
        $ids = $this->placed($root)->select('camp.id')->distinct()
            ->innerJoin(['d'=>'world_node_closure'], 'd.descendant_id=n.id')
            ->innerJoin(['camp'=>'world_node'], 'camp.id=d.ancestor_id')
            ->andWhere(['n.id'=>$nodes, 'd.distance'=>[0,1,2], 'camp.node_type'=>'PLOT', 'camp.plot_kind'=>'campsite'])
            ->column($this->db);
        return array_map('intval', $ids);
    }

    /** One visual campsite, independent of the personal presence and travel APIs. */
    public function figures(?int $id): array
    {
        $root = Registry::worldId();
        if (!$id || !$root) throw new GameError('NODE_NOT_FOUND', 'Карта недоступна.', 404);
        return (new PublicWalks($this->db))->frame($this->placed($root), $id);
    }

    public function page(?int $id, bool $stalls = false, bool $ground = false, bool $space = false): array
    {
        $root = Registry::worldId();
        $empty = ['path' => [], 'items' => [], 'cells' => []];
        if (!$root && !$id) return $empty;
        $id ??= $root;
        $visible = $root ? $this->placed($root) : null;
        if (!$visible || !(clone $visible)->andWhere(['n.id' => $id])->exists($this->db)) {
            throw new GameError('NODE_NOT_FOUND', 'Карта недоступна.', 404);
        }
        $path = (clone $visible)->select('n.*')->innerJoin(['trail' => 'world_node_closure'], 'trail.ancestor_id=n.id')
            ->andWhere(['trail.descendant_id' => $id])->orderBy(['trail.distance' => SORT_DESC])->all($this->db);
        if (!$path || (int)$path[0]['id'] !== $root || (int)end($path)['id'] !== $id) {
            throw new GameError('NODE_NOT_FOUND', 'Карта недоступна.', 404);
        }
        if ($ground) {
            // Opt-in guest summary only. Never expose a lot handle, owner, position, finds or accidental losses.
            foreach ($path as $ancestor) {
                if ($ancestor['visibility'] !== 'public' || $ancestor['status'] !== 'active') return ['items'=>[]];
            }
            if (!$this->db->schema->getTableSchema('world_ground_item')?->getColumn('voluntary')) return ['items'=>[]];
            $rows = (new Query())->select(['d.name', 'quantity'=>'SUM(i.item_quantity)'])
                ->from(['g'=>'world_ground_item'])->innerJoin(['i'=>'craft_inventory'],'i.id=g.inventory_id')
                ->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')
                ->where(['g.node_id'=>$id,'g.voluntary'=>1,'i.user_id'=>null])->andWhere(['>','i.item_quantity',0])
                ->groupBy('d.name')->orderBy('d.name')->limit(20)->all($this->db);
            return ['items'=>array_map(static fn($row) => ['name'=>$row['name'],'quantity'=>(int)$row['quantity']], $rows)];
        }
        if ($stalls) {
            foreach ($path as $ancestor) {
                if ($ancestor['visibility'] !== 'public' || $ancestor['status'] !== 'active') {
                    throw new GameError('NODE_NOT_FOUND', 'Карта недоступна.', 404);
                }
            }
            return (new NpcMarket($this->db))->showcase($id);
        }
        $items = (clone $visible)->andWhere(['n.parent_id' => $id])->orderBy('n.id')->limit(501)->all($this->db);
        $cells = (new Query())->select(['x', 'y', 'state'])->from('world_map_cell')
            ->where(['parent_id' => $id, 'state' => 'open'])->orderBy(['x'=>SORT_ASC, 'y'=>SORT_ASC])->limit(2501)->all($this->db);
        if (count($items) > 500 || count($cells) > 2500) {
            throw new GameError('MAP_LIMIT', 'Карта слишком велика для просмотра.', 422);
        }
        // An occupied tile is drawable even without a purchase. Do not expose
        // which recorded placements were closed or discovered to the visitor.
        $drawn = [];
        foreach ($cells as $cell) $drawn[$cell['x'].':'.$cell['y']] = $cell;
        foreach ($items as $item) {
            $drawn[$item['position_x'].':'.$item['position_y']] ??= [
                'x'=>$item['position_x'], 'y'=>$item['position_y'], 'state'=>'open',
            ];
        }
        if (count($drawn)>2500) throw new GameError('MAP_LIMIT', 'Карта слишком велика для просмотра.', 422);
        $cells = array_values($drawn);
        $rows = [...$path, ...$items];
        $ids = array_column($rows, 'id');
        // A private branch contributes its actual template and geometry, never
        // an owner's custom room name or any content of the building.
        $aliases = (new Query())->select(['n.id', 't.name'])->distinct()->from(['n'=>'world_node'])
            ->innerJoin(['l'=>'world_node_closure'], 'l.descendant_id=n.id')
            ->innerJoin(['p'=>'world_node'], 'p.id=l.ancestor_id')
            ->leftJoin(['t'=>'world_template'], 't.id=n.template_id')
            ->where(['n.id'=>$ids, 'p.visibility'=>'private'])->indexBy('id')->all($this->db);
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
        $card = static function (array $row) use ($aliases, $kinds, $counts, $work) {
            $id = $row['id'];
            if (isset($aliases[$id])) $row['label'] = $aliases[$id]['name'] ?: 'Объект';
            $kind = $kinds[$row['template_id']] ?? null;
            // The original public market has a building kind but no template.
            if (!isset($aliases[$id]) && ($row['building_kind'] ?? null) === 'market') $kind = 'market';
            return self::card($row, $kind,
                (int)($counts[$id]['count'] ?? 0), in_array($id, $work));
        };
        $page = ['path' => array_map($card, $path), 'items' => array_map($card, $items),
            'cells' => array_map(NodeCardView::cell(...), $cells), 'terrain' => WorldTerrain::focus($path)];
        if ($space) $page['space'] = CampSpace::read($this->db,$path,$items,$aliases,$page);
        return $page;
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
