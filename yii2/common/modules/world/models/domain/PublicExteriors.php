<?php
namespace common\modules\world\models\domain;

use yii\db\{Connection, Query};

/** Unaddressable outdoor shapes. A public parent never grants access to its children's cards. */
final class PublicExteriors
{
    public function __construct(private readonly Connection $db) {}

    private function placed(array $parents, int $world): Query
    {
        return (new Query())->from(['n'=>'world_node'])
            ->innerJoin(['p'=>'world_node'], 'p.id=n.parent_id AND p.root_id=n.root_id')
            ->innerJoin(['c'=>'world_map_cell'], 'c.parent_id=p.id AND c.x=n.position_x AND c.y=n.position_y')
            ->innerJoin(['link'=>'world_node_closure'], 'link.descendant_id=n.id AND link.ancestor_id=p.id AND link.distance=1')
            ->innerJoin(['self'=>'world_node_closure'], 'self.descendant_id=n.id AND self.ancestor_id=n.id AND self.distance=0')
            ->innerJoin(['root'=>'world_node_closure'], 'root.descendant_id=n.id AND root.ancestor_id=n.root_id')
            ->where(['n.parent_id'=>$parents, 'n.root_id'=>$world, 'c.state'=>'open',
                'n.status'=>['active','planned','constructing'], 'n.visibility'=>['public','private']])
            ->andWhere(['<>','n.code',Casino::CODE])
            ->andWhere('n.position_x >= p.map_origin_x AND n.position_x < p.map_origin_x + p.map_width
                AND n.position_y >= p.map_origin_y AND n.position_y < p.map_origin_y + p.map_height')
            ->orderBy(['n.position_y'=>SORT_ASC, 'n.position_x'=>SORT_ASC])->limit(501);
    }

    public function at(array $parent): array
    {
        $world = (int)$parent['root_id'];
        $rows = $this->placed([(int)$parent['id']], $world)
            ->select(['n.id','n.node_type','n.status','n.plot_kind','n.position_x','n.position_y',
                'n.map_origin_x','n.map_origin_y','n.map_width','n.map_height'])
            ->andWhere(['or', ['n.node_type'=>['CHEST','BED']],
                ['n.visibility'=>'private', 'n.node_type'=>['PLOT','BUILDING','ROOM']]])
            ->all($this->db);
        if (count($rows) > 500) return [];
        $shapes = $sites = [];
        foreach ($rows as $row) {
            $shape = self::point($row);
            // One outdoor layer for a campsite on the settlement. Never recurse into buildings.
            if ($parent['node_type'] === 'SETTLEMENT' && $row['node_type'] === 'PLOT'
                && $row['status'] === 'active' && $row['plot_kind'] === 'campsite' && (int)$row['map_width'] === 5 && (int)$row['map_height'] === 5) {
                $sites[(int)$row['id']] = count($shapes);
                $shape['yard'] = ['bounds'=>NodeCardView::bounds($row), 'items'=>[]];
            }
            $shapes[] = $shape;
        }
        if (!$sites) return $shapes;

        $objects = $this->placed(array_keys($sites), $world)
            ->select(['n.parent_id','n.position_x','n.position_y','n.visibility','n.template_id'])
            ->andWhere(['n.node_type'=>['PLOT','BUILDING']])->all($this->db);
        if (count($objects) > 500) return array_map(static fn($row) => self::point($row), $rows);
        $kinds = (new WorldQuery($this->db, new WorldAccessPolicy(0)))->mapKinds(
            array_filter($objects, static fn($obj) => $obj['visibility'] === 'public'));
        foreach ($objects as $obj) {
            $shape = self::point($obj);
            if ($obj['visibility'] === 'public') $shape['kind'] = $kinds[$obj['template_id']] ?? 'building';
            $shapes[$sites[$obj['parent_id']]]['yard']['items'][] = $shape;
        }
        return $shapes;
    }

    private static function point(array $row): array
    {
        return ['x'=>(int)$row['position_x'], 'y'=>(int)$row['position_y']];
    }
}
