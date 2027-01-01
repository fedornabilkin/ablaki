<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\WorldTime;
use common\modules\world\modules\craft\models\domain\{CanonicalInventory,CraftStorage,CraftWorkspace};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\{Connection,Query};

/** A carried lot is a reference to an actual backpack slot, never a second copy. */
final class CanteenSupply
{
    public const TABLE = 'world_canteen_lot';
    private const LIFE = 3 * 86400;
    public function __construct(private readonly Connection $db) {}

    public function ready(): bool { return $this->db->getTableSchema(self::TABLE) !== null && $this->db->getTableSchema('world_canteen_freight') !== null; }

    private function at(array $place, string $state): Query
    {
        return (new Query())->from(self::TABLE)->where(['world_id'=>$place['root_id'],'kitchen_id'=>$place['id'],
            'owner_id'=>$place['owner_user_id'],'state'=>$state,'remaining'=>1])
            ->andWhere(['>','expires_game_at',WorldTime::gameAt($this->db,time())])
            ->orderBy(['expires_game_at'=>SORT_ASC,'id'=>SORT_ASC]);
    }

    public function stock(array $place): array
    {
        $sale = $this->at($place,'ready')->andWhere(['item_id'=>(new Query())->select('id')->from('craft_item')
            ->where(['code'=>NpcCanteen::DISH,'active'=>1])]);
        $lot = $sale->one($this->db);
        return ['available'=>$lot ? (int)$sale->count('*',$this->db) : 0,
            'expires_at'=>$lot ? WorldTime::realAt($this->db,(int)$lot['expires_game_at']) : null];
    }

    public function take(array $place, int $item, string $op, int $transfer, Money $price, Money $net): array
    {
        $lot = $this->at($place,'ready')->andWhere(['item_id'=>$item])->one($this->db);
        if (!$lot || $this->db->createCommand()->update(self::TABLE, [
            'sale_op'=>$op,'transfer_id'=>$transfer,'paid_cr'=>$price->decimal(),'net_cr'=>$net->decimal(),
            'state'=>'eaten','closed_at'=>time(),'remaining'=>0,
        ],['id'=>$lot['id'],'state'=>'ready','remaining'=>1])->execute() !== 1) {
            throw new GameError('MEAL_OFFER_CHANGED','Порции закончились. Обновите меню.',409);
        }
        (new CanteenFreight($this->db))->propose($place,$transfer,$net,(int)$lot['roots'],$op);
        CanteenFund::open($this->db,$place)?->fund($transfer,$op);
        return ['quantity'=>1,'prepared_at'=>(int)$lot['cooked_at'],'delivered_at'=>(int)$lot['delivered_at'],
            'expires_at'=>WorldTime::realAt($this->db,(int)$lot['expires_game_at']),'paid_cr'=>$price->decimal()];
    }

    public function expire(int $world): void
    {
        if (!$this->ready()) return;
        (new CanteenFreight($this->db))->releaseExpired($world);
        if ($this->db->getTableSchema(CanteenFund::ENTRY) && $this->db->getTransaction()
            && ($place=NpcCanteen::place($this->db)) && (int)$place['root_id']===$world) {
            CanteenFund::open($this->db,$place)?->expire(true);
        }
        // Uncollected dishes remain ordinary inventory of the cook. Counter losses are final.
        foreach (['carried'=>'withdrawn','ready'=>'spoiled'] as $old=>$new) {
            $this->db->createCommand()->update(self::TABLE,['state'=>$new,'remaining'=>0,'closed_at'=>time()],
                ['and',['world_id'=>$world,'state'=>$old],['<=','expires_game_at',WorldTime::gameAt($this->db,time(),$world)]])->execute();
        }
    }

    private function approach(int $bot, int $target, array $current): array
    {
        $next = (new WorldPresence($this->db))->step($bot,$target,$current);
        return ['food_travel',$next['journey']['target_node_id'] ?? $target,$next['journey']['arrives_at'] ?? null];
    }

    /** A newly harvested batch can be split at source once the worker has actually made
     * replacement seed. Never draw this allocation from a warehouse or market buffer.
     * The diary is only a route hint. Re-read the lot, operator, seed and actual slot. */
    private function cropRemainder(array $place, int $bot, int $bag, int $meal, int $seed, int $stock): ?array
    {
        if ($stock !== 0 && $stock !== $meal) return null;
        $db = $this->db;
        $recent = (new Query())->from('world_automation_log')->where(['world_id'=>$place['root_id'],'user_id'=>$bot])
            ->andWhere(['>=','created_at',WorldTime::realAt($db,WorldTime::gameAt($db,time())-86400)])
            ->andWhere(['not in','kind',['travel','food_travel','dose','resumed']])->orderBy(['id'=>SORT_DESC])->limit(3)->all($db);
        if (!$recent || !in_array($recent[0]['kind'],['make_seeds','fetch_harvest'],true)) return null;
        $bagItems = (new Query())->from(['i'=>'craft_inventory'])->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')
            ->where(['i.storage_id'=>$bag,'i.user_id'=>$bot,'d.active'=>1])->andWhere(['>','i.item_quantity',0]);
        if (!(clone $bagItems)->andWhere(['d.code'=>'world-carrot-seed'])->exists($db)) return null;
        if ($stock === $meal) {
            $pinned = json_decode($recent[0]['facts_json'] ?? '{}',true)['kitchen_input'] ?? null;
            if ($recent[0]['kind'] !== 'fetch_harvest' || !$pinned || !$bagItems->andWhere([
                'd.code'=>'world-carrot','i.id'=>$pinned['id'],'i.revision'=>$pinned['revision'],'i.item_quantity'=>$meal,
            ])->exists($db)) return null;
            return ['source'=>(int)$recent[0]['node_id']];
        }
        if (array_column($recent,'kind') !== ['make_seeds','fetch_harvest','harvest']) return null;
        $lot = (new Query())->select(['i.id','s.node_id'])->from(['i'=>'craft_inventory'])
            ->innerJoin(['s'=>'craft_storage'],'s.id=i.storage_id')
            ->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')
            ->innerJoin(['l'=>'world_harvest_lot'],'l.inventory_id=i.id')
            ->innerJoin(['h'=>'world_harvest_result'],'h.operation_id=l.operation_id AND h.storage_id=s.id AND h.item_id=i.item_id')
            ->innerJoin(['c'=>'world_crop_cycle'],'c.id=h.cycle_id')
            ->where(['s.node_id'=>$recent[1]['node_id'],'s.owner_user_id'=>$bot,'s.kind'=>'stockpile','s.status'=>'active',
                'i.user_id'=>$bot,'i.item_quantity'=>$meal,'d.code'=>'world-carrot','d.active'=>1,
                'c.owner_user_id'=>$bot,'c.bed_id'=>$recent[2]['node_id'],'h.quantity'=>$meal+$seed])
            ->andWhere(['between','h.created_at',(int)$recent[2]['created_at']-5,$recent[1]['created_at']])
            ->orderBy(['h.created_at'=>SORT_DESC])->one($db);
        if (!$lot || !NodeAvailability::activePath($db,(int)$lot['node_id'])) return null;
        return $lot;
    }

    /** Only the configured resident uses this path, after its own needs and urgent field work. */
    public function step(int $bot, string $operation, NpcProductionStock $production): ?array
    {
        $db = $this->db;
        if (!$this->ready()) return null;
        $place = NpcCanteen::place($db);
        if (!$place || (int)$place['owner_user_id'] !== $bot) return null;
        $node = (int)$place['id'];
        $presence = new WorldPresence($db);
        $current = $presence->current($bot);
        if (!empty($current['journey']) || !NpcCanteen::catalog($db,$node) || $this->at($place,'ready')->exists($db)) return null;
        $store = new CraftStorage($db);
        $store->operationId = $operation;
        $bag = (new CanonicalInventory($store))->backpack($bot);
        if (!$bag) return null;
        $item = (new Query())->from('craft_item')->where(['code'=>NpcCanteen::DISH,'active'=>1])->one($db);
        $slots = (new Query())->from('craft_inventory')->where(['user_id'=>$bot,'storage_id'=>$bag['id'],'item_id'=>$item['id']])->andWhere(['>','item_quantity',0]);
        $lot = $this->at($place,'carried')->one($db);
        if ($lot) {
            if (!$slots->andWhere(['id'=>$lot['inventory_id'],'revision'=>$lot['inventory_revision'],'item_quantity'=>1])
                ->andWhere(['<=','slot',$bag['capacity']])->exists($db) || (int)$lot['item_id'] !== (int)$item['id']) {
                $db->createCommand()->update(self::TABLE,['state'=>'withdrawn','remaining'=>0,'closed_at'=>time()],['id'=>$lot['id']])->execute();
                return null;
            }
            if ($current['node_id'] !== $node) return $this->approach($bot,$node,$current);
            $presence->requireAt($bot,$node);
            $store->move($bot,$item,-1,(int)$lot['inventory_id']);
            if ($db->createCommand()->update(self::TABLE,['state'=>'ready','delivered_at'=>time(),'delivered_op'=>$operation],
                ['id'=>$lot['id'],'state'=>'carried'])->execute() !== 1) throw new \RuntimeException('Serving already unloaded.');
            return ['stock_kitchen',$node];
        }
        if ($slots->exists($db)) return null;
        $revision = EconomyRuntime::current($db);
        $recipe = $revision['profile']['recipes'][NpcCanteen::DISH] ?? [];
        $roots = $recipe['ingredients']['world-carrot'] ?? 0;
        $seed = $revision['profile']['recipes']['starter-carrot-seeds']['ingredients']['world-carrot'] ?? null;
        if (!$roots || !$seed || $recipe['context'] !== 'cookfire' || $recipe['output'] !== NpcCanteen::DISH
            || $recipe['quantity'] !== 1 || !Money::parse($recipe['fee_cr'])->isZero()) return null;
        $stock = (new Query())->from(['i'=>'craft_inventory'])->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')
            ->where(['i.user_id'=>$bot,'i.storage_id'=>$bag['id'],'d.code'=>'world-carrot'])->sum('i.item_quantity',$db);
        $missing = 2*$roots+$seed-(int)$stock;
        $batch = $missing>0 ? $this->cropRemainder($place,$bot,(int)$bag['id'],$roots,$seed,(int)$stock) : null;
        if (isset($batch['id'])) {
            $source = (int)$batch['node_id'];
            if ($current['node_id'] !== $source) return $this->approach($bot,$source,$current);
            $presence->requireAt($bot,$source);
            $harvest = new GardenHarvest($db,new WorldFlags($db,\Yii::$app->getModule('world')));
            $harvest->withdraw($bot,$source,(int)$batch['id'],$roots,$operation);
            $pinned = (new Query())->select(['i.id','i.revision'])->from(['i'=>'craft_inventory'])
                ->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')
                ->where(['i.storage_id'=>$bag['id'],'i.user_id'=>$bot,'d.code'=>'world-carrot','i.item_quantity'=>$roots])->one($db);
            if (!$pinned) throw new GameError('HARVEST_CHANGED','Изменился остаток партии.',409);
            return ['fetch_harvest',$source,null,$pinned];
        }
        if (isset($batch['source'])) {
            // Leave the garden through its normal entrance before crossing the yard.
            $garden = (int)(new Query())->select('parent_id')->from('world_node')->where(['id'=>$batch['source']])->scalar($db);
            if ($garden && in_array($current['node_id'],[$batch['source'],$garden],true)) {
                return $this->approach($bot,(int)$place['parent_id'],$current);
            }
        }
        if ($missing > 0 && !$batch) {
            // Preserve the operator's published working stock and never buy for the counter.
            $harvest = new GardenHarvest($db,new WorldFlags($db,\Yii::$app->getModule('world')));
            $sources = $harvest->supplyLots($bot,['world-carrot'],false);
            foreach ($production->surplus('world-carrot',$sources,$missing) as $source) {
                if (!$source['available'] || !NodeAvailability::activePath($db,$source['node_id'])) continue;
                if ($current['node_id'] !== $source['node_id']) return $this->approach($bot,$source['node_id'],$current);
                $presence->requireAt($bot,$source['node_id']);
                $harvest->withdraw($bot,$source['node_id'],$source['id'],min($missing,$source['available']),$operation);
                return ['fetch_harvest',$source['node_id']];
            }
            return null;
        }
        $fire = (int)(new Query())->select('id')->from('world_node')->where(['parent_id'=>$place['parent_id'],
            'owner_user_id'=>$bot,'code'=>'npc-bot-cookfire','status'=>'active'])->scalar($db);
        if (!$fire || !NodeAvailability::activePath($db,$fire)) return null;
        $id = (int)(new Query())->select('id')->from('craft_recipe')->where(['code'=>NpcCanteen::DISH,'active'=>1])->scalar($db);
        if (!$id) return null;
        if ($current['node_id'] !== $fire) return $this->approach($bot,$fire,$current);
        $presence->requireAt($bot,$fire);
        (new CraftWorkspace($db,new WorldFlags($db,\Yii::$app->getModule('world'))))->cook($bot,[
            'node_id'=>$fire,'recipe_id'=>$id,'quantity'=>1,'source_storage_ids'=>[(int)$bag['id']],
            'output_storage_id'=>(int)$bag['id'],'equipment_instance_ids'=>[],'use_object_budget'=>false,
        ],$operation);
        $slot = $slots->one($db);
        if (!$slot || (int)$slot['item_quantity'] !== 1) throw new GameError('CRAFT_CHANGED','Изменился выход блюда.',409);
        $db->createCommand()->insert(self::TABLE,['world_id'=>$place['root_id'],'owner_id'=>$bot,'kitchen_id'=>$node,
            'source_node'=>$fire,'item_id'=>$item['id'],'inventory_id'=>$slot['id'],'inventory_revision'=>$slot['revision'],
            'recipe_revision'=>$revision['version'],'roots'=>$roots,'cooked_op'=>$operation,'cooked_at'=>time(),
            'expires_game_at'=>WorldTime::gameAt($db,time())+self::LIFE,'state'=>'carried','remaining'=>1])->execute();
        return ['cook',$fire];
    }
}
