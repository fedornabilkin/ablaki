<?php
namespace common\modules\world\models\domain;

use yii\db\{Connection,Query};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory,CraftStorage,ProductionReservations,StorageAccessPolicy};

/** One bootstrap only. The actual daily receipt is the fence, including after a restart. */
final class NpcFirstRoot
{
    public static function needed(Connection $db, int $user, int $world): bool
    {
        if (!$db->getTableSchema('world_supply_claim') || !$db->getTableSchema('world_crop_cycle')
            || !$db->getTableSchema('world_bed')) return false;
        if ((new Query())->from(['s'=>'world_supply_claim'])->innerJoin(['d'=>'craft_item'],'d.id=s.item_id')
            ->where(['s.world_id'=>$world,'s.user_id'=>$user,'d.code'=>'world-carrot'])->exists($db)) return false;
        $resident=(new NpcElixirSupply($db))->resident($world,$user);
        if (!$resident || (new Query())->from(['i'=>'craft_inventory'])->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')
            ->where(['i.user_id'=>$user,'d.code'=>['world-carrot','world-carrot-seed']])->andWhere(['>','i.item_quantity',0])->exists($db)) return false;
        $beds=(new Query())->select('b.node_id')->from(['b'=>'world_bed'])
            ->innerJoin(['g'=>'world_node'],'g.id=b.garden_node_id')->innerJoin(['n'=>'world_node'],'n.id=b.node_id')
            ->where(['g.root_id'=>$world,'g.parent_id'=>$resident['site_node_id'],'g.owner_user_id'=>$user,
                'g.status'=>'active','n.status'=>'active'])->andWhere(['>','g.condition',0]);
        return $beds->exists($db) && !(new Query())->from('world_crop_cycle')
            ->where(['closed_at'=>null])->andWhere(['or',['owner_user_id'=>$user],['bed_id'=>$beds]])->exists($db);
    }

    public static function surplus(Connection $db,int $bot,int $site,int $bag): ?array
    {
        $resident=(new NpcElixirSupply($db))->resident(EconomyRuntime::world($db),$bot);
        if (!$resident || (int)$resident['site_node_id']!==$site || !$db->getTableSchema('world_harvest_result')
            || !$db->getTableSchema('world_supply_claim')) return null;
        $item=(new Query())->from('craft_item')->where(['code'=>'world-carrot-seed','active'=>1])->one($db);
        if (!$item || $item['kind']!=='material' || $item['storage_kind']!=='none'
            || !NpcMaintenance::salePrice(EconomyRuntime::current($db),$item['code'])) return null;
        $warehouse=NpcInfrastructure::saleStorages()->addSelect(['n.settings_json'])
            ->andWhere(['n.code'=>'npc-bot-warehouse','n.parent_id'=>$site,'n.visibility'=>'public',
            's.owner_user_id'=>$bot])->one($db);
        if (!$warehouse || (json_decode($warehouse['settings_json'] ?: '{}',true)['allow_sales'] ?? true)!==true
            || !NodeAvailability::activePath($db,(int)$warehouse['node_id'])) return null;
        if ((new Query())->from('craft_inventory')->where(['storage_id'=>$warehouse['id'],'item_id'=>$item['id']])
            ->andWhere(['>','item_quantity',0])->exists($db)) return null;
        // The one quota root is for planting. The first public packet requires a real completed carrot harvest.
        $claim=(new Query())->from(['s'=>'world_supply_claim'])->innerJoin(['d'=>'craft_item'],'d.id=s.item_id')
            ->where(['s.world_id'=>$resident['world_id'],'s.user_id'=>$bot,'d.code'=>'world-carrot'])->min('s.created_at',$db);
        if (!$claim || !(new Query())->from(['h'=>'world_harvest_result'])->innerJoin(['c'=>'world_crop_cycle'],'h.cycle_id=c.id')
            ->innerJoin(['d'=>'craft_item'],'d.id=h.item_id')->innerJoin(['b'=>'world_bed'],'b.node_id=c.bed_id')
            ->innerJoin(['g'=>'world_node'],'g.id=b.garden_node_id')->where(['c.owner_user_id'=>$bot,
                'd.code'=>'world-carrot','g.parent_id'=>$site])->andWhere(['>','h.quantity',0])
            ->andWhere(['>','h.created_at',(int)$claim])->exists($db)) return null;
        $stacks=(new Query())->from('craft_inventory')->where(['storage_id'=>$bag,'user_id'=>$bot,'item_id'=>$item['id']])
            ->andWhere(['>','item_quantity',0])->all($db);
        $holds=(new ProductionReservations($db))->amounts(array_column($stacks,'id'));
        $qty=0;
        foreach ($stacks as $row) {
            $free=(int)$row['item_quantity']-(int)($holds[$row['id']]??0);
            if ($free>0) { $qty+=$free; $origin=(int)$row['id']; }
        }
        if (!$qty) return null;
        // Hold one for sowing. A null origin means the surplus must still be crafted.
        if ($qty===1) $origin=null;
        return ['node'=>(int)$warehouse['node_id'],'store'=>(int)$warehouse['id'],'item'=>$item,'origin'=>$origin];
    }

    public static function deliver(Connection $db,int $bot,string $op,array $offer): void
    {
        $stock=new CraftStorage($db);
        $stock->operationId=$op;
        $inventory=new CanonicalInventory($stock);
        $dest=(new StorageAccessPolicy($db))->storage($bot,$offer['store'],true);
        $plan=$inventory->planCraft([],$dest,[],[],$offer['item'],1);
        if (!$plan['output_fits']) throw new \common\modules\world\support\GameError('EMPLOYER_STORAGE_FULL','Нет места для семян.',409);
        $moved=$inventory->transfer($bot,$offer['origin'],$offer['store'],(int)$plan['grant'][0]['position'],1);
        (new NpcMaintenance($db))->priceStorage($offer['node'],$op);
        if (!(new Query())->from('world_harvest_lot')->where(['inventory_id'=>$moved['inventory_id']])
            ->andWhere(['>','price',0])->exists($db)) {
            throw new \common\modules\world\support\GameError('GARDEN_PRICE_REQUIRED','Цена семян недоступна.',409);
        }
    }
}
