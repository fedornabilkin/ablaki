<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\modules\economy\models\domain\{BudgetDisbursement,BudgetSpending,EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection,Query};

/** Hourly, after the sale-backed pass. This is a budget transfer, never a personal award. */
final class NpcEntryWork
{
    public function __construct(private Connection $db) {}

    private function useful(Node $place, NpcProductionStock $stock): bool
    {
        if ((int)$place->max_condition<1 || (int)$place->condition*2<(int)$place->max_condition
            || !NodeAvailability::activePath($this->db,(int)$place->id)) return false;
        foreach (WorldSources::options($place) as $def) {
            if (!empty($def['tools']) || empty($def['work_seconds']) || empty($def['output'])) continue;
            if (!$stock->target((int)$place->id,$def['output'])) continue;
            try {
                if (ExtractionStorage::nearest($place,$def,true,false,true)) return true;
            } catch (\common\modules\world\support\GameError $error) {
                if (!in_array($error->reason,['EMPLOYER_STORAGE_REQUIRED','EMPLOYER_STORAGE_FULL'],true)) throw $error;
            }
        }
        return false;
    }

    /** One open communal bed, at the published full yield. A private plot, an
     * occupied bed or an empty seed supply never draws on the city. */
    private function garden(Node $place, NpcProductionStock $stock): ?Money
    {
        $db=$this->db;
        $id=(int)$place->id;
        $bot=(int)$place->owner_user_id;
        $bed=(new Query())->from(['n'=>'world_node'])->innerJoin(['b'=>'world_bed'],'b.node_id=n.id')
            ->leftJoin(['a'=>'world_bed_active_cycle'],'a.bed_id=n.id')
            ->select(['n.*','b.dug_at'])->where(['n.parent_id'=>$id,'n.owner_user_id'=>$bot,
                'n.code'=>'npc-bot-garden-bed','b.unlocked'=>1,'b.garden_node_id'=>$id,'a.bed_id'=>null])->one($db);
        if (!$bed || !(new NpcInfrastructure($db))->managed($bed,['garden_bed'])
            || !NodeAvailability::activePath($db,(int)$bed['id']) || !ExtractionStorage::local($place)
            || isset(json_decode($place->settings_json ?: '{}',true)['hired_extraction'])) return null;
        $crop=(new Query())->from(['r'=>'world_crop_revision'])->innerJoin(['c'=>'world_crop'],'c.id=r.crop_id')
            ->innerJoin(['i'=>'craft_item'],'i.id=r.yield_item_id')->innerJoin(['s'=>'craft_item'],'s.id=r.seed_item_id')
            ->where(['c.code'=>'carrot','r.status'=>'published','i.code'=>'world-carrot','s.code'=>'world-carrot-seed',
                'i.active'=>1,'s.active'=>1])->orderBy(['r.id'=>SORT_DESC])->select('r.*')->one($db);
        if (!$crop || !$stock->target($id,['world-carrot'=>(int)$crop['yield_quantity']],true,true)) return null;
        $seed=(new Query())->from(['i'=>'craft_inventory'])->innerJoin(['s'=>'craft_storage'],'s.id=i.storage_id')
            ->where(['i.user_id'=>$bot,'s.owner_user_id'=>$bot,'i.item_id'=>$crop['seed_item_id'],
                's.kind'=>'backpack','s.status'=>'active'])->andWhere(['>','i.item_quantity',0])->select(['i.id','i.item_quantity'])->all($db);
        $held=(new \common\modules\world\modules\craft\models\domain\ProductionReservations($db))->amounts(array_column($seed,'id'));
        $free=0;
        foreach ($seed as $row) $free+=max(0,(int)$row['item_quantity']-(int)($held[$row['id']]??0));
        if ($free<(int)$crop['seed_quantity']) return null;
        try {
            $terms=(new GardenEmployment($db))->terms($id,'world-carrot',(int)$crop['yield_quantity'],null);
        } catch (\common\modules\world\support\GameError $e) {
            if (!in_array($e->reason,['GARDEN_PRICE_REQUIRED','GARDEN_WAGE_UNAVAILABLE'],true)) throw $e;
            return null;
        }
        $cost=Money::parse($terms['harvest_reward_cr']);
        return $bed['dug_at']!==null ? $cost : $cost->add(Money::parse(
            EconomyRuntime::current($db)['profile']['crop']['dig_wage_cr'] ?? '1.0000'));
    }

    public function open(array $policy,array $nodes,string $operation): void
    {
        $db=$this->db;
        if (!$db->getTransaction()) throw new \LogicException('Use the NPC maintenance transaction.');
        $world=(int)$policy['world_id'];
        $city=(int)$policy['city_node_id'];
        $bot=(int)$policy['bot_user_id'];
        if ($world!==EconomyRuntime::world($db) || !$db->getTableSchema('world_npc_funding_run')
            || !$db->getTableSchema('world_source_work') || !$db->getTableSchema('economy_funding_lot')) return;
        $state=(new Query())->from('world_npc_funding')->where(['site_id'=>$policy['site_node_id'],'enabled'=>1])->one($db);
        if (!$state || !(new Query())->from('world_npc_funding_run')->where(['operation_id'=>$operation,
            'site_id'=>$policy['site_node_id'],'created_at'=>$state['last_refill_at']])->exists($db)) return;
        if ((new Query())->from('economy_transfer')->where(['operation_id'=>$operation,'kind'=>'npc_entry_funding'])->exists($db)) return;
        if (!(new Query())->from('world_node')->where(['id'=>$city,'root_id'=>$world,'owner_user_id'=>$bot,
            'status'=>'active','node_type'=>'SETTLEMENT'])->exists($db) || !NodeAvailability::activePath($db,$city)
            || !(new Query())->from('world_node_closure')->where(['ancestor_id'=>$city,'descendant_id'=>$policy['site_node_id']])->exists($db)) return;
        $hierarchy=new EconomyHierarchy($db);
        $spend=new BudgetSpending($db);
        $account=(int)($hierarchy->accounts($city)['budget']['id']??0);
        if (!$account) return;
        $protected=(new Query())->from('economy_funding_lot')->where(['budget_account_id'=>$account])
            ->andWhere(['>','remaining_amount',0])->sum('remaining_amount',$db);
        $cash=$spend->available($account)->subtract(Money::parse((string)($protected?:'0')));
        $limit=Money::parse((string)$state['daily_limit_cr'])->subtract(Money::parse((string)$state['day_spent_cr']));
        $start=(new \DateTimeImmutable('@'.$state['last_refill_at']))->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(0,0)->getTimestamp();
        $spent=(new Query())->from('economy_transfer')->where(['source_account_id'=>$account,'kind'=>'npc_entry_funding'])
            ->andWhere(['>=','created_at',$start])->sum('amount',$db);
        $limit=$limit->subtract(Money::parse((string)($spent?:'0')));
        $stock=new NpcProductionStock($db,$policy);
        // Tool-free entry jobs have first call, even if the site lists its garden first.
        foreach (['source','garden'] as $role) foreach ($nodes as $row) {
            if (NpcInfrastructure::role($row)!==$role || (int)$row['owner_user_id']!==$bot
                || (int)$row['parent_id']!==(int)$policy['site_node_id'] || (int)$row['root_id']!==$world) continue;
            $id=(int)$row['id'];
            $place=Node::findOne($id);
            if (!$place || !(new NpcInfrastructure($db))->managed($place->attributes,[$role])) continue;
            if ($role==='garden') {
                if ($place->code!=='npc-bot-garden' || !NodeAvailability::activePath($db,$id)
                    || !$db->getTableSchema('world_bed_active_cycle') || !($wage=$this->garden($place,$stock))) continue;
            } else {
                $rule=HiredExtraction::rates($place);
                if (!$rule['enabled'] || !$rule['places'] || (new Query())->from('world_source_work')
                    ->where(['node_id'=>$id])->andWhere(['not',['active_key'=>null]])->exists($db)) continue;
                $wage=Money::parse($rule['reward_cr']);
            }
            $target=(int)($hierarchy->accounts($id)['budget']['id']??0);
            if (!$target || $target===$account) continue;
            $gap=$wage->subtract($spend->available($target));
            if ($gap->isZero() || $gap->isNegative() || $cash->compare($gap)<0 || $limit->compare($gap)<0
                || ($role==='source' && !$this->useful($place,$stock))) continue;
            (new BudgetDisbursement($db))->toBudget($account,$target,$gap,$operation,'entry-'.$id,
                $role==='garden' ? 'Общественная грядка · один цикл найма' : 'Городская работа без инструмента · одна партия',null,'npc_entry_funding');
            $cash=$cash->subtract($gap);
            $limit=$limit->subtract($gap);
            WorkSlot::vacancy($id,'entry:'.$operation);
        }
    }
}
