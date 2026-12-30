<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use yii\db\{Connection, Query};

/** Per-reader snapshot. Only the paths to this player's signals are needed, even at world scale. */
final readonly class MapAttention
{
    private const SALE_WINDOW = 86400;
    public function __construct(private Connection $db) {}

    public function read(int $root, int $user, int $now): array
    {
        $db = $this->db;
        if ($user <= 0 || !isset($db->schema->getTableSchema('world_node')->columns['hierarchy_level'])) return [];
        $visible = Node::visibleTo($user)->select('id');
        $branch = (new Query())->select('descendant_id')->from('world_node_closure')->where(['ancestor_id'=>$root]);
        $owned = (new Query())->select('id')->from('world_node')
            ->where(['owner_user_id'=>$user, 'status'=>'active', 'id'=>$branch])->andWhere(['id'=>$visible]);
        $own = [];
        // A sale to a public market is personal to the seller. Never light it for other visitors.
        if ($db->schema->getTableSchema('world_market_trade') && $db->schema->getTableSchema('world_npc_market')) {
            $sales = (new Query())->select('market_id')->from('world_market_trade')
                ->where(['user_id'=>$user,'direction'=>'sell'])->andWhere(['between','created_at',$now-self::SALE_WINDOW,$now]);
            // Resolve the seller's distinct, open counters before joining both visibility trees.
            $sold = NpcMarket::locations(true)->select('n.id')->andWhere(['m.id'=>$sales])->distinct();
            $markets = (new Query())->select('sold.id')->from(['sold'=>$sold])
                ->where(['sold.id'=>$branch])->andWhere(['sold.id'=>$visible]);
            foreach ($markets->column($db) as $id) $own[$id]['sold'] = true;
        }
        $ids = $owned->column($db);
        if (!$ids && !$own) return [];
        $damage = (new Query())->select('id')->from('world_node')->where(['id'=>$ids])->andWhere('[[condition]] < [[max_condition]]');
        if ($db->schema->getTableSchema('world_build')) {
            $damage->andWhere(['not in', 'id', (new Query())->select('node_id')->from('world_build')
                ->where(['status'=>'building'])->andWhere(['not',['node_id'=>null]])]);
        }
        foreach ($damage->column($db) as $id) $own[$id]['repair'] = true;

        if ($db->schema->getTableSchema('craft_storage') && $db->schema->getTableSchema('craft_inventory')) {
            $stores = (new Query())->from(['s'=>'craft_storage'])->where(['s.node_id'=>$ids,
                's.owner_user_id'=>$user,'s.kind'=>['stockpile','harvest'],'s.status'=>'active']);
            $full = (clone $stores)->innerJoin(['i'=>'craft_inventory'],'i.storage_id=s.id AND i.item_quantity>0')
                ->andWhere(['>','s.capacity',0])->select('s.node_id')->groupBy(['s.id','s.node_id','s.capacity'])
                ->having('COUNT(DISTINCT i.slot) >= s.capacity');
            foreach ($full->column($db) as $id) $own[$id]['full'] = true;
            if ($db->schema->getTableSchema('inventory_movement')) {
                $sold = (clone $stores)->innerJoin(['m'=>'inventory_movement'],'m.source_storage_id=s.id')
                    ->andWhere(['m.reason'=>'harvest.sold'])->andWhere(['between','m.created_at',$now-self::SALE_WINDOW,$now]);
                foreach ($sold->select('s.node_id')->distinct()->column($db) as $id) $own[$id]['sold'] = true;
            }
        }
        if ($db->schema->getTableSchema('world_bed_active_cycle')) {
            $cycles = (new Query())->select(['c.bed_id','c.ready_at','c.terms_json','r.harvest_window_seconds'])
                ->from(['c'=>'world_crop_cycle'])->innerJoin(['b'=>'world_bed'],'b.node_id=c.bed_id AND b.unlocked=1')
                ->innerJoin(['g'=>'world_bed_active_cycle'],'g.bed_id=c.bed_id AND g.cycle_id=c.id')
                ->innerJoin(['r'=>'world_crop_revision'],'r.id=c.crop_revision_id')
                ->where(['c.bed_id'=>$ids,'c.owner_user_id'=>$user,'c.closed_at'=>null])->andWhere(['<=','c.ready_at',$now]);
            foreach ($cycles->all($db) as $cycle) {
                $terms = json_decode($cycle['terms_json'] ?? '{}', true);
                $window = (int)($terms['harvest_window_seconds'] ?? $cycle['harvest_window_seconds']);
                if ($now < (int)$cycle['ready_at'] + $window) $own[$cycle['bed_id']]['harvest'] = true;
            }
        }
        if (!$own) return [];
        $paths = (new Query())->select('ancestor_id')->from('world_node_closure')->where(['descendant_id'=>array_keys($own)]);
        $rows = (new Query())->select(['id','parent_id'])->from('world_node')
            ->where(['id'=>$branch])->andWhere(['id'=>$paths])->andWhere(['id'=>$visible])->indexBy('id')->all($db);
        if (!isset($rows[$root])) return [];
        return (new AttentionVisitor($own))->forMap(WorldComposite::tree($rows, $root));
    }
}
