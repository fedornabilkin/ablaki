<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection,Query};

/**
 * Read-only proof for the active purchase inside GardenHarvest's transaction.
 * This describes a paid input, never an entitlement to withdraw old stock.
 * Multiple purchases can merge only if the entire surviving stack is proved.
 */
final class HarvestPurchase
{
    public static function read(Connection $db, int $world, int $buyer, string $operation): ?array
    {
        return self::readBatch($db, $world, $buyer, [$operation])[0] ?? null;
    }

    /** Verify a bounded set of sale operations in three queries. A partial
     * basket can be inspected, but cannot spend any unverified stock. */
    public static function readBatch(Connection $db, int $world, int $buyer, array $operations): ?array
    {
        if (!$db->getTransaction() || $world < 1 || $buyer < 1 || !$operations || count($operations)>DryingPlan::ROOTS) return null;
        foreach ($operations as $id) if (!is_string($id) || $id==='') return null;
        if (count(array_unique($operations))!==count($operations) || !$db->getTableSchema('inventory_reservation')) return null;
        if (!$db->getTableSchema('economy_transfer')?->getColumn('destination_user_id')
            || !$db->getTableSchema('world_template')?->getColumn('name')) return null;
        $receipts = (new Query())->select(['t.id','t.operation_id','t.kind','t.amount','t.destination_user_id',
            'sold.item_id','sold.quantity','lot.harvested_at','lot.spoiled_at','h.created_at AS grown_at',
            's.owner_user_id','s.node_id','sold.inventory_id','op.created_at AS purchased_at'])
            ->from(['t'=>'economy_transfer'])
            ->innerJoin(['op'=>'game_operation'],'op.id=t.operation_id AND op.user_id=t.source_user_id')
            ->innerJoin(['sold'=>'inventory_movement'],'sold.operation_id=t.operation_id')
            ->innerJoin(['item'=>'craft_item'],'item.id=sold.item_id')
            ->innerJoin(['lot'=>'world_harvest_lot'],'lot.inventory_id=sold.inventory_id')
            ->innerJoin(['h'=>'world_harvest_result'],'h.operation_id=lot.operation_id AND h.storage_id=sold.source_storage_id AND h.item_id=sold.item_id AND h.quantity>=sold.quantity')
            ->innerJoin(['s'=>'craft_storage'],'s.id=sold.source_storage_id')
            ->innerJoin(['n'=>'world_node'],'n.id=s.node_id AND n.owner_user_id=s.owner_user_id')
            ->where(['t.operation_id'=>$operations,'t.source_user_id'=>$buyer,'t.source_account_id'=>null,
                't.kind'=>['crop_purchase','world_npc_sale'],'n.root_id'=>$world,
                'item.code'=>'world-carrot','sold.reason'=>'harvest.sold','sold.destination_storage_id'=>null])
            ->limit(count($operations)+1)->all($db);
        $proofs=[];
        $now=time();
        foreach ($receipts as $sale) {
            $key=$sale['operation_id'];
            $seller=(int)$sale['owner_user_id'];
            $units=(int)$sale['quantity'];
            $paid=Money::parse((string)$sale['amount']);
            $grown=(int)$sale['grown_at'];
            $picked=(int)$sale['harvested_at'];
            if (isset($proofs[$key]) || !$seller || $seller===$buyer || $units<1 || $paid->isNegative() || $paid->isZero()
                || ($sale['kind']==='world_npc_sale' && (int)$sale['destination_user_id']!==$seller)
                || $grown<1 || $picked<$grown || (int)$sale['purchased_at']<$picked || (int)$sale['purchased_at']>$now) return null;
            // On a priced NPC harvest the marker is set immediately. Check
            // the original harvest time even if it already looks processed.
            $processed=$sale['spoiled_at'];
            $proofs[$key]=['world'=>$world,'buyer'=>$buyer,'receipt'=>(int)$sale['id'],
                'paid_cr'=>$paid->decimal(),'roots'=>$units,'harvested_at'=>$grown,
                'source_node'=>(int)$sale['node_id'],'source_inventory'=>(int)$sale['inventory_id'],
                'fresh'=>($processed===null || (int)$processed===$picked) && $now<$grown+GardenHarvest::FRESH_SECONDS,
                'stacks'=>[]];
        }
        if (count($proofs)!==count($operations)) return null;
        $items=(new Query())->select(['m.id','m.operation_id','m.inventory_id','m.quantity',
            'm.destination_storage_id','i.revision','i.item_quantity'])
            ->from(['m'=>'inventory_movement'])
            ->innerJoin(['s'=>'craft_storage'],'s.id=m.destination_storage_id')
            ->innerJoin(['i'=>'craft_inventory'],'i.id=m.inventory_id AND i.storage_id=s.id AND i.item_id=m.item_id')
            ->where(['m.operation_id'=>$operations,'m.reason'=>'harvest.buy.output',
                'm.item_id'=>array_unique(array_column($receipts,'item_id')),
                's.owner_user_id'=>$buyer,'s.status'=>'active','s.kind'=>'backpack','i.user_id'=>$buyer,
                's.identity_key'=>'backpack:user:'.$buyer,'i.container_id'=>null,
                'm.source_storage_id'=>null])
            ->andWhere(['not exists',(new Query())->select('r.inventory_id')->from(['r'=>'inventory_reservation'])
                ->where('r.inventory_id=i.id AND r.released_at IS NULL')])
            ->orderBy(['m.id'=>SORT_ASC])->limit(DryingPlan::ROOTS+1)->all($db);
        if (!$items || count($items)>DryingPlan::ROOTS) return null;
        $destination=(int)$items[0]['destination_storage_id'];
        $first=$verified=$onHand=[];
        foreach ($items as $item) {
            $key=$item['operation_id'];
            $id=(int)$item['inventory_id'];
            $n=(int)$item['quantity'];
            if ($destination!==(int)$item['destination_storage_id'] || $n<1 || isset($proofs[$key]['stacks'][$id])) return null;
            $first[$id]??=(int)$item['id'];
            $verified[$id]=($verified[$id]??0)+$n;
            $onHand[$id]=(int)$item['item_quantity'];
            if ($verified[$id]>$onHand[$id]) return null;
            $proofs[$key]['stacks'][$id]=['inventory_id'=>$id,'revision'=>(int)$item['revision'],
                'movement'=>(int)$item['id'],'quantity'=>$n,'on_hand'=>$onHand[$id]];
        }
        $after=['or'];
        foreach ($first as $id=>$movement) $after[]=['and',['inventory_id'=>$id],['>','id',$movement]];
        if ((new Query())->from('inventory_movement')->where($after)
            ->andWhere(['not in','id',array_column($items,'id')])->exists($db)) return null;
        foreach ($proofs as $key=>$proof) {
            if (array_sum(array_column($proof['stacks'],'quantity'))!==$proof['roots']) return null;
            $proofs[$key]['destination']=$destination;
            $proofs[$key]['isolated']=$onHand===$verified;
            $proofs[$key]['stacks']=array_values($proof['stacks']);
        }
        return array_map(static fn($id)=>$proofs[$id],$operations);
    }
}
