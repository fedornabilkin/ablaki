<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection,Query};

/**
 * Optional shadow projection. No rights, credits, items or reservations.
 * The inventory writer already holds the canonical owner and catalog locks.
 * Missing evidence only invalidates provenance, never the physical item.
 */
final class PaidCropJournal
{
    private const TABLE = 'world_paid_root_unit';

    private static function installed(Connection $db): bool
    {
        return $db->getTransaction() && $db->getTableSchema(self::TABLE) !== null;
    }

    /** Called only by a new sale after both inventory movements and payment. */
    public static function purchased(Connection $db, int $world, int $user, string $op, int $item): void
    {
        if (!self::installed($db)) return;
        $sale=HarvestPurchase::read($db,$world,$user,$op);
        if (!$sale || !$sale['fresh'] || $sale['roots']>DryingPlan::ROOTS) return;
        if ((new Query())->from(self::TABLE)->where(['purchase_op'=>$op])->exists($db)) return;
        $total=Money::parse($sale['paid_cr']);
        if ($total->ratioFloor(1,$sale['roots'])->isZero()) return;
        $ordinal=0;
        $rows=[];
        foreach ($sale['stacks'] as $stack) {
            for ($i=0; $i<$stack['quantity']; $i++) {
                $rows[]=[$world,$user,$op,$sale['receipt'],$ordinal,$stack['movement'],
                    $sale['harvested_at'],$sale['source_node'],
                    PaidPortions::rangeCost($total,$sale['roots'],$ordinal,1)->decimal(),$item,
                    $stack['inventory_id'],$sale['destination'],$stack['revision'],$stack['on_hand']];
                ++$ordinal;
            }
        }
        $db->createCommand()->batchInsert(self::TABLE,[
            'world_id','buyer_id','purchase_op','transfer_id','ordinal','movement_id',
            'harvested_at','source_node','cost_cr','item_id','active_inventory','location_id',
            'row_revision','stack_size'
        ],$rows)->execute();
    }

    /** No ordering by price. Debit the earliest dated units first. Untagged
     * additions cannot revive a closed unit. A cross-owner move ends proof. */
    public static function changed(Connection $db, int $inventory, ?int $to=null): void
    {
        if (!self::installed($db)) return;
        $units=(new Query())->from(self::TABLE)->where(['active_inventory'=>$inventory])
            ->orderBy(['harvested_at'=>SORT_ASC,'id'=>SORT_ASC])->all($db);
        if (!$units) return;
        $rows=(new Query())->from('craft_inventory')->where(['id'=>$to ? [$inventory,$to] : [$inventory]])
            ->indexBy('id')->all($db);
        $src=$rows[$inventory]??null;
        $dest=$rows[$to]??null;
        $same=static fn($row,$unit)=>$row && (int)$row['user_id']===(int)$unit['buyer_id']
            && (int)$row['item_id']===(int)$unit['item_id'] && (int)$row['item_quantity']>0;
        $groups=[];
        $moved=0;
        foreach ($units as $unit) {
            if (!$src || (int)$unit['row_revision']+1!==(int)$src['revision']) {
                $group='unverified';
            } elseif ($moved < (int)$unit['stack_size']-(int)$src['item_quantity']) {
                $moved++;
                $group=$same($dest,$unit) ? 'destination' : 'removed';
            } else {
                $group=$same($src,$unit) ? 'source' : 'removed';
            }
            $groups[$group][]=$unit['id'];
        }
        foreach ($groups as $group=>$ids) {
            $row=match ($group) { 'source'=>$src,'destination'=>$dest,default=>null };
            $fields=$row ? ['active_inventory'=>$row['id'],'row_revision'=>$row['revision'],
                'location_id'=>$row['storage_id'],'stack_size'=>$row['item_quantity']]
                : ['active_inventory'=>null,'closed_as'=>$group,'closed_at'=>time()];
            $db->createCommand()->update(self::TABLE,$fields,['id'=>$ids,'active_inventory'=>$inventory])->execute();
        }
    }

    /** Internal reconciliation only. Command-side rights, reservations and
     * actual storage capacity must still be checked by the inventory writer. */
    public static function current(Connection $db, int $world, int $user, int $storage): array
    {
        if (!self::installed($db) || !$db->getTableSchema('inventory_reservation')) return [];
        $units=(new Query())->select(['u.id','u.source_node','u.transfer_id','u.ordinal','u.harvested_at','u.cost_cr','u.active_inventory'])
            ->from(['u'=>self::TABLE])
            ->innerJoin(['i'=>'craft_inventory'],'i.id=u.active_inventory AND i.item_id=u.item_id AND i.user_id=u.buyer_id
                 AND i.revision=u.row_revision AND i.storage_id=u.location_id AND i.item_quantity=u.stack_size')
            ->innerJoin(['s'=>'craft_storage'],'s.id=i.storage_id AND s.owner_user_id=i.user_id')
            ->where(['u.world_id'=>$world,'u.buyer_id'=>$user,'u.location_id'=>$storage,'s.status'=>'active',
                's.kind'=>['stockpile','backpack','chest'],'u.closed_at'=>null])
            ->andWhere(['>','u.harvested_at',time()-GardenHarvest::FRESH_SECONDS])
            ->andWhere(['not exists',(new Query())->select('r.inventory_id')->from(['r'=>'inventory_reservation'])
                ->where('r.inventory_id=i.id AND r.released_at IS NULL')]);
        if ($db->getTableSchema('world_canteen_trip')) {
            $units->andWhere(['not exists',(new Query())->select('t.active_inventory')->from(['t'=>'world_canteen_trip'])
                ->where('t.active_inventory=i.id')]);
        }
        return $units->orderBy(['u.harvested_at'=>SORT_ASC,'u.id'=>SORT_ASC])->limit(DryingPlan::ROOTS)->all($db);
    }
}
