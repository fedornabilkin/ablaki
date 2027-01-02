<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage, CraftWorkspace};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\{Connection, Expression, Query};
use yii\web\HttpException;

/** Chooses one feasible action. Distant actions are validated in a savepoint before walking. */
final class AutomationFood
{
    private WorldCultivation $garden;
    private WorldFlags $flags;
    private WorldPresence $presence;
    private array $current;

    public function __construct(private Connection $db, private int $user, private string $operation, private ?NpcProductionStock $production = null)
    {
        $this->flags = new WorldFlags($db, \Yii::$app->getModule('world'));
        $this->garden = new WorldCultivation($db, $this->flags, new WorldAccessPolicy($user));
        $this->presence = new WorldPresence($db);
        $this->current = $this->presence->current($user);
    }

    private function attempt(string $phase, int $node, callable $action): ?array
    {
        $tx = $this->db->beginTransaction();
        $level = $tx->level;
        try {
            $action();
            if ($this->current['node_id'] !== $node) {
                if ($this->presence->timed() && !empty($this->current['position'])) {
                    $tx->rollBack();
                    $leg = $this->foodLeg($phase, $node);
                    return ['food_travel', $leg['journey']['target_node_id']];
                }
                $this->presence->visit($this->user, $node, $this->current['revision'], false, true);
            }
            $tx->commit();
            return [$phase, $node];
        } catch (GameError|HttpException $error) {
            if ($error instanceof GameError && $error->status >= 500 && !in_array($error->reason,
                ['BACKPACK_UNAVAILABLE','SETTLEMENT_BUDGET_REQUIRED','HARVEST_STORAGE_UNAVAILABLE'],true)) throw $error;
            return null;
        } finally {
            if ($tx->level === $level) $tx->rollBack();
        }
    }

    /** A garden store can be two real exits away from the camp fire. Never
     * try another destination for an expired order or a rejected recipe. */
    private function foodLeg(string $phase, int $target): array
    {
        $walk = fn(int $node) => $this->db->transaction(
            fn() => $this->presence->step($this->user, $node, $this->current)
        );
        try {
            return $walk($target);
        } catch (GameError $error) {
            $outbound = $phase === 'cook';
            $bed = in_array($phase,['dig','sow','water','harvest','mulch','cancel'],true);
            $here = $this->current['node_id'];
            if (!$here || $error->reason !== 'WALK_UNEXPLORED') throw $error;
            if ($phase === 'stock_seeds') {
                // A bed can reach its own garden even when the depot is two
                // exits away. Use only that real exit, then re-plan on arrival.
                $garden = (new Query())->select('g.id')->from(['g'=>'world_node'])
                    ->innerJoin(['n'=>'world_node'], 'n.parent_id=g.id AND n.root_id=g.root_id')
                    ->innerJoin(['w'=>'world_node'], 'w.parent_id=g.parent_id AND w.root_id=g.root_id')
                    ->where(['n.id'=>$here, 'n.node_type'=>['BED','CHEST'], 'g.code'=>'npc-bot-garden',
                        'g.owner_user_id'=>$this->user, 'w.id'=>$target, 'w.code'=>'npc-bot-warehouse',
                        'w.owner_user_id'=>$this->user])->scalar($this->db);
                if (!$garden || !NodeAvailability::activePath($this->db, $here)) throw $error;
                return $walk((int)$garden);
            }
            if (!$outbound && !$bed && $phase !== 'fetch_harvest') throw $error;
            // Return from the kitchen via the real campsite entrance. The next
            // tick checks the action and walks the remaining legs normally.
            $camp = (new Query())->select('garden.parent_id')->from(['garden'=>'world_node'])
                ->innerJoin(['store'=>'world_node'], 'store.parent_id=garden.id')
                ->innerJoin(['fire'=>'world_node'], 'fire.parent_id=garden.parent_id AND fire.root_id=garden.root_id')
                ->where(['garden.code'=>'npc-bot-garden','garden.status'=>'active','store.status'=>'active',
                    'store.node_type'=>$bed?'BED':'CHEST','fire.id'=>$outbound ? $target : $here,
                    'fire.status'=>'active','fire.code'=>'npc-bot-cookfire'])
                ->andWhere($outbound ? ['or',['garden.id'=>$here],['store.id'=>$here]] : ['store.id'=>$target])
                ->scalar($this->db);
            if (!$camp || !NodeAvailability::activePath($this->db, (int)$camp)) throw $error;
            return $walk((int)$camp);
        }
    }

    private function tend(string $action, int $bed, array $input = []): ?array
    {
        $result = $this->attempt($action, $bed, fn() => $this->garden->tend($this->user, $action,
            ['bed_id' => $bed, 'top_up' => true] + $input, $this->operation));
        if ($result && $result[0] === $action && in_array($action, ['sow','water','mulch'], true)) {
            $cycle = $this->garden->inspect($this->user, $bed)['cycle'];
            $result[] = min($cycle['ready_at'], $cycle['water_due_at'] ?? PHP_INT_MAX);
        }
        return $result;
    }

    private function cooking(int $site, array $recipes, array $outputs, int $bag, array $stock, array &$missing = []): ?array
    {
        $workspace = new CraftWorkspace($this->db, $this->flags);
        $missing = [];
        foreach ($recipes as $code => $recipe) {
            if (!in_array($recipe['output'], $outputs, true)) continue;
            $nodes = $recipe['context'] === null ? [$site] : (new Query())->select('n.id')->from(['n'=>'world_node'])
                ->innerJoin(['t'=>'world_template'], 't.id=n.template_id')
                ->where(['n.status'=>'active', 't.code'=>$recipe['context']])
                ->andWhere(['or',['n.owner_user_id'=>$this->user],['n.code'=>'npc-bot-cookfire']])
                ->orderBy(new Expression('CASE WHEN n.owner_user_id=:cook THEN 0 ELSE 1 END, n.id', [':cook'=>$this->user]))->column($this->db);
            $nodes = array_filter($nodes,fn($node) => $node && NodeAvailability::activePath($this->db,(int)$node));
            if (!$nodes) continue;
            $id = (new Query())->select('id')->from('craft_recipe')->where(['code'=>$code, 'active'=>1])->scalar($this->db);
            if (!$id) continue;
            $short = false;
            foreach ($recipe['ingredients'] as $item => $quantity) {
                $need = $quantity - ($stock[$item] ?? 0);
                if ($need <= 0) continue;
                $missing[$item] = max($missing[$item] ?? 0, $need);
                $short = true;
            }
            if ($short) continue;
            foreach ($nodes as $node) {
                $input = ['node_id'=>(int)$node, 'recipe_id'=>(int)$id, 'quantity'=>1, 'source_storage_ids'=>[$bag],
                    'output_storage_id'=>$bag, 'equipment_instance_ids'=>[], 'use_object_budget'=>false];
                $phase = match ($recipe['output']) { 'world-carrot-seed'=>'make_seeds', 'world-shovel'=>'make_shovel', default=>'cook' };
                $result = $this->attempt($phase, (int)$node,
                    fn() => $workspace->cook($this->user, $input, $this->operation));
                if ($result) return $result;
            }
        }
        return $this->supplies($missing);
    }

    private function supplies(array $missing, bool $buy = false): ?array
    {
        if (!$missing) return null;
        $harvest = new GardenHarvest($this->db, $this->flags);
        foreach ($buy ? [false,true] : [false] as $purchase) {
            foreach ($harvest->supplyLots($this->user, array_keys($missing), $purchase) as $lot) {
                $node = $lot['node_id'];
                $quantity = min($lot['available'], $missing[$lot['code']]);
                if ($quantity < 1) continue;
                $result = $purchase
                    ? $this->attempt('buy_supplies',$node,fn() => $harvest->buy($this->user,$node,$lot['id'],$quantity,$this->operation))
                    : $this->attempt('fetch_harvest',$node,fn() => $harvest->withdraw($this->user,$node,$lot['id'],$quantity,$this->operation));
                if ($result) return $result;
            }
        }
        return null;
    }

    public function buyMeal(array $food): ?array
    {
        // A delivered, paid serving is consumed where it was unloaded. A remote
        // purchase is always a separate explicit command, never an automatic debit.
        if (DistrictFreight::installed($this->db)) {
            $world=EconomyRuntime::world($this->db);
            $first=(new Query())->from(DistrictFreight::FOOD)->where(['owner_id'=>$this->user,'world_id'=>$world,'state'=>'stored'])
                ->andWhere(['>','expires',\common\modules\world\models\WorldTime::gameAt($this->db,time())])
                ->orderBy(['expires'=>SORT_ASC,'id'=>SORT_ASC])->one($this->db);
            if ($first && DistrictFreight::delivered($this->db,$first)) {
                $dest=(int)$first['node_id'];
                $shelf=new WorldPantry($this->db,$this->user,$dest);
                if ($eaten=$this->attempt('eating',$dest,fn()=>$shelf->consume($shelf->token($first),$this->operation,true))) return $eaten;
            }
        }
        $place = NpcCanteen::place($this->db);
        if (!$place) return null;
        $node = (int)$place['id'];
        $meal = WorldFood::kitchen($this->db,$this->user,$node);
        $window = $meal['meal']['current'];
        if (!$window || $meal['meal_used']) return null;
        if ($first=$meal['pantry']['first']??null) {
            $pantry=new WorldPantry($this->db,$this->user,$node);
            // attempt() rolls the check back before a walk and rechecks on arrival.
            if ($eaten=$this->attempt('eating',$node,fn()=>$pantry->consume($first['token'],$this->operation))) return $eaten;
        }
        if (!$meal['offer']) {
            $reserve=$meal['pantry']['reserve']['meal']??null;
            if (!$reserve || $meal['pantry']['job']) return null;
            if ($this->current['node_id']!==$node) {
                if (!$this->presence->timed() || empty($this->current['position'])) return null;
                $credit=(new Query())->select('credit')->from('persone')->where(['user_id'=>$this->user])->scalar($this->db);
                if (!$credit || Money::parse((string)$credit)
                    ->compare(Money::parse($reserve['price']))<0) return null;
                try {
                    $leg=$this->foodLeg('buy_meal',$node);
                    return ['food_travel',$leg['journey']['target_node_id']];
                } catch (GameError $error) {
                    if ($error->status>=500) throw $error;
                    return null;
                }
            }
            return $this->attempt('buy_meal',$node,fn()=>(new WorldPantry($this->db,$this->user,$node))
                ->run(['action'=>'serve','token'=>$reserve['token']],$this->operation));
        }
        $offer = $meal['offer'];
        return $this->attempt('buy_meal',$node,fn() => WorldFood::consume($this->db,$this->user,$offer['code'],
            $food['revision'],$this->operation,$node,['unit_price'=>$offer['unit_price'],'starts_at'=>$window['starts_at'],'automatic'=>true]));
    }

    private function funded(array $crop,int $garden,bool $dug): bool
    {
        $account=(new \common\modules\world\modules\economy\models\domain\EconomyHierarchy($this->db))
            ->accounts($garden)['budget']['id']??null;
        $fees=json_decode($crop['config_json'],true)['fees']??[];
        $cost=Money::parse('0');
        foreach (['dig'=>!$dug,'sow'=>true,'water'=>(bool)$crop['water'],'harvest'=>true] as $key=>$due)
            if ($due) $cost=$cost->add(Money::parse((string)($fees[$key]??'0')));
        return $account && (new \common\modules\world\modules\economy\models\domain\BudgetSpending($this->db))
            ->available((int)$account)->compare($cost)>=0;
    }

    public function plan(int $site, array $food, bool $maintainOnly = false, bool $farm = false, bool $nextMeal = false): ?array
    {
        if ($journey = $this->current['journey'] ?? null) return ['travel', $journey['target_node_id'], $journey['arrives_at']];
        $profile = EconomyRuntime::current($this->db)['profile'];
        $ingredients = [];
        foreach ($profile['recipes'] as $recipe) {
            if (isset($profile['items'][$recipe['output']]['restore_health'])) $ingredients += $recipe['ingredients'];
        }
        $crops = (new Query())->select(['r.id','r.status','r.config_json','seed'=>'s.code','produce'=>'y.code','water'=>'w.code','r.water_quantity','r.seed_quantity','r.yield_quantity'])->from(['r'=>'world_crop_revision'])
            ->innerJoin(['s'=>'craft_item'], 's.id=r.seed_item_id')->innerJoin(['y'=>'craft_item'], 'y.id=r.yield_item_id')
            ->leftJoin(['w'=>'craft_item'],'w.id=r.water_item_id')->where(['y.code'=>array_merge(array_keys($ingredients),array_column($food['foods'],'code'))])
            ->orderBy(['r.id'=>SORT_DESC])->indexBy('id')->all($this->db);
        $beds = (new Query())->select(['b.node_id','b.garden_node_id'])->from(['b'=>'world_bed'])->innerJoin(['n'=>'world_node'], 'n.id=b.node_id')
            ->where(['n.status'=>'active','b.unlocked'=>1])->andWhere(['or',['n.owner_user_id'=>$this->user],
                ['b.node_id'=>(new Query())->select('bed_id')->from('world_crop_cycle')->where(['owner_user_id'=>$this->user,'closed_at'=>null])]])->orderBy(['b.node_id'=>SORT_ASC])->all($this->db);
        if (!$beds) {
            $home = (new Query())->select('parent_id')->from('world_node')->where(['id'=>$site])->scalar($this->db);
            if ($home) {
                $offers = (new Query())->select(['b.node_id','b.garden_node_id','g.settings_json'])
                    ->from(['b'=>'world_bed'])->innerJoin(['n'=>'world_node'],'b.node_id=n.id')
                    ->innerJoin(['g'=>'world_node'],'g.id=b.garden_node_id AND g.owner_user_id=n.owner_user_id')
                    ->innerJoin(['c'=>'world_node_closure'],'c.descendant_id=n.id')
                    ->where(['c.ancestor_id'=>$home,'n.status'=>'active','n.visibility'=>'public','g.visibility'=>'public','b.unlocked'=>1])
                    ->andWhere(['like','g.settings_json','"hired_extraction"'])->orderBy('b.node_id')->limit(24)->all($this->db);
                foreach ($offers as $offer) {
                    if (!empty(json_decode($offer['settings_json'], true)['hired_extraction']['enabled'])) $beds[] = $offer;
                }
            }
            $shared = (new Query())->select(['node_id'=>'id','garden_node_id'=>'parent_id'])->from('world_node')->where(['code'=>'npc-bot-garden-bed','status'=>'active'])->one($this->db);
            if ($shared) $beds[] = $shared;
        }
        $empty = [];
        $gardens = [];
        $wake = $nextBed = null;
        foreach ($beds as $row) {
            $bed = (int)$row['node_id'];
            if (!NodeAvailability::activePath($this->db, $bed)) continue;
            try { $state = $this->garden->inspect($this->user, $bed); }
            catch (GameError $error) {
                if ($error->status >= 500) throw $error;
                continue;
            }
            if (!$state['writable']) continue;
            if (!$state['cycle']) {
                $empty[$bed] = $state['dug'];
                $gardens[$bed] = [(int)$row['garden_node_id'], $state['shared']];
                continue;
            }
            $cycle = $state['cycle'];
            if (!isset($crops[$cycle['crop_revision_id']])) continue;
            $action = ['needs_water'=>'water','ripe'=>'harvest','expired'=>'cancel'][$cycle['state']] ?? null;
            // Only spend existing fibre on the owner's eligible cycle. No purchases or extra trip on failure.
            if ($action === 'water' && isset($cycle['mulch_fibre']) && ($result = $this->tend('mulch', $bed))) return $result;
            if ($action && ($result = $this->tend($action, $bed))) return $result;
            $crop = $crops[$cycle['crop_revision_id']];
            if ($action === 'water' && $crop['water'] && ($result = $this->supplies([$crop['water']=>(int)$crop['water_quantity']], true))) return $result;
            foreach (['ready_at','water_due_at'] as $key) {
                if ($cycle[$key] > time() && ($wake === null || $cycle[$key] < $wake)) {
                    $wake = $cycle[$key];
                    $nextBed = $bed;
                }
            }
        }
        if ($maintainOnly && !$farm) return null;
        $bag = (new CanonicalInventory(new CraftStorage($this->db)))->backpack($this->user);
        if (!$bag) return null;
        $bag = (int)$bag['id'];
        $stock = (new Query())->select(new Expression('SUM(i.item_quantity)'))->addSelect('d.code')->from(['i'=>'craft_inventory'])
            ->innerJoin(['d'=>'craft_item'], 'd.id=i.item_id')->where(['i.storage_id'=>$bag,'i.user_id'=>$this->user])
            ->groupBy('d.code')->indexBy('code')->column($this->db);
        $foods = array_filter($food['foods'], static fn($f) => $f['repeat_remaining'] > 0);
        if ($food['disorder_until']) return ['food_recovery', null, $food['disorder_until']];
        $crops = array_filter($crops, static fn($crop) => $crop['status'] === 'published');
        $eligibleBeds = [];
        if ($this->production && $empty) {
            // Other recipes can also request carrots. During the repeat window
            // both those paths and the next-meal fallback must cover the cycle.
            $repeat=$nextMeal || array_filter($food['foods'],
                static fn($f)=>$f['code']==='world-cooked-carrot' && !$f['repeat_remaining']);
            $availableBeds = [];
            foreach ($crops as $id => $crop) {
                $output = [$crop['produce'] => (int)$crop['yield_quantity']];
                foreach ($gardens as $bed => [$garden, $shared]) {
                    if ($this->production->target($garden, $output, true, $shared) === null) continue;
                    if ($repeat && $crop['produce']==='world-carrot' && !$this->funded($crop,$garden,$empty[$bed])) continue;
                    $eligibleBeds[$id][$bed] = $availableBeds[$bed] = true;
                }
            }
            $empty = array_intersect_key($empty, $availableBeds);
            $crops = array_intersect_key($crops, $eligibleBeds);
        }
        // After a meal the operator can have a ready packet even when a
        // tenant occupies the bed. Re-evaluate at each stop, after due care
        // and before a repeat limit or an unavailable bed ends this decision.
        $afterMeal = !empty($food['last_food_at']) && !$food['can_eat'] && ($stock['world-carrot-seed'] ?? 0) >= 2;
        $farmOffer = $farm && !$wake && !empty($stock['world-carrot-seed']);
        $offer = $this->production && !$nextMeal && ($afterMeal || $farmOffer)
            ? NpcFirstRoot::surplus($this->db,$this->user,$site,$bag) : null;
        if ($offer && $offer['origin'] && $result=$this->attempt('stock_seeds',$offer['node'],
            fn()=>NpcFirstRoot::deliver($this->db,$this->user,$this->operation,$offer))) return $result;
        if ($nextMeal) {
            // Never leave an interrupted cooking trip, fetch anything, or spend
            // the next seed on an unfunded planting during a meal cooldown.
            if (!$this->production || !$farm || $wake || !empty($stock['world-carrot']) || empty($stock['world-carrot-seed'])) return null;
            foreach ($crops as $crop) {
                if ($crop['produce']!=='world-carrot' || $crop['seed']!=='world-carrot-seed'
                    || $stock['world-carrot-seed']<$crop['seed_quantity']) continue;
                foreach ($empty as $bed=>$dug) {
                    if (empty($eligibleBeds[$crop['id']][$bed])) continue;
                    $result=$dug ? $this->tend('sow',$bed,['crop_revision_id'=>(int)$crop['id']]) : $this->tend('dig',$bed);
                    if ($result) return $result;
                }
            }
            return null;
        }
        // Keep the next planting viable when a harvest covers both seeds and a meal.
        $seedCost = $profile['recipes']['starter-carrot-seeds']['ingredients']['world-carrot'] ?? null;
        $mealCost = $profile['recipes']['world-cooked-carrot']['ingredients']['world-carrot'] ?? null;
        // After the first crop do not require a second, potentially unfunded,
        // planting before making a packet available. Preserve one seed and a meal.
        if ($farmOffer && $offer && !$offer['origin'] && $seedCost && $mealCost) {
            $roots=(int)($stock['world-carrot']??0);
            if ($roots===$seedCost && ($result=$this->cooking($site,$profile['recipes'],['world-carrot-seed'],$bag,$stock))) return $result;
            if (!$roots) {
                $harvest=new GardenHarvest($this->db,$this->flags);
                foreach ($harvest->supplyLots($this->user,['world-carrot'],false) as $lot) {
                    if ($lot['available']<$seedCost+$mealCost) continue;
                    if ($result=$this->attempt('fetch_harvest',$lot['node_id'],
                        fn()=>$harvest->withdraw($this->user,$lot['node_id'],$lot['id'],$seedCost,$this->operation))) return $result;
                }
            }
        }
        // A single quota root is enough for the seed recipe. Never split the two
        // roots already fetched for a meal, including when its fire is disabled.
        $roots=(int)($stock['world-carrot']??0);
        if ($empty && !$wake && $seedCost && $mealCost && empty($stock['world-carrot-seed'])
            && ($roots >= $seedCost+$mealCost || ($this->production && $roots===$seedCost))
            && in_array('world-carrot-seed',array_column($crops,'seed'),true)) {
            if ($result = $this->cooking($site,$profile['recipes'],['world-carrot-seed'],$bag,$stock)) return $result;
        }
        $missing = [];
        if ($farm) {
            $missing = $ingredients;
        } elseif ($result = $this->cooking($site, $profile['recipes'], array_column($foods, 'code'), $bag, $stock,$missing)) return $result;
        foreach ($food['foods'] as $portion) {
            if ($portion['quantity'] && $portion['restores_at'] > time()) return ['food_recovery', null, $portion['restores_at']];
        }
        if ($wake) {
            if ($this->presence->timed() && $this->current['node_id'] !== $nextBed) {
                $target = (new WorldWalk($this->db))->anchor($nextBed);
                $duration = WorldWalk::route($this->current['position'], $target, $nextBed, false)['duration_seconds'];
                if (time()+$duration >= $wake) {
                    return $this->attempt('food_travel',$nextBed,static fn() => null);
                }
                $wake -= $duration;
            }
            return ['crop_growing', $nextBed, $wake];
        }
        if (!$empty) return $farm ? null : $this->supplies($missing, true);
        if ($farm && !in_array(true,$empty,true) && !GardenTools::shovel($this->db,$this->user)['result']['available']) {
            $tools = [];
            $shovel = $this->cooking($site,$profile['recipes'],['world-shovel'],$bag,$stock,$tools);
            if ($shovel) return $shovel;
            if ($tools && ($result = $this->supplies($tools,true))) return $result;
        }
        $edibles = array_column($foods,'code');
        $crops = array_filter($crops,static fn($crop) => isset($missing[$crop['produce']]) || in_array($crop['produce'],$edibles,true));
        arsort($empty);
        foreach ($crops as $crop) {
            if (($stock[$crop['seed']] ?? 0) < $crop['seed_quantity']) continue;
            foreach ($empty as $bed => $dug) {
                if ($this->production && !isset($eligibleBeds[$crop['id']][$bed])) continue;
                $result = $dug ? $this->tend('sow', $bed, ['crop_revision_id'=>(int)$crop['id']]) : $this->tend('dig', $bed);
                if ($result) return $result;
            }
        }
        $shortSeeds = [];
        foreach ($crops as $crop) {
            $seed = $crop['seed'];
            $need = (int)$crop['seed_quantity'] - ($stock[$seed] ?? 0);
            if ($need > 0) $shortSeeds[$seed] = min($shortSeeds[$seed] ?? $need, $need);
        }
        $seeds = array_values(array_filter(array_keys($shortSeeds), static fn($seed) => empty($stock[$seed])));
        if ($result = $this->cooking($site, $profile['recipes'], $seeds, $bag, $stock)) return $result;
        // A meal has priority. When ingredients are unavailable, a hungry
        // worker can still fetch their own seeds for one real planting.
        if ($farm) return $this->supplies(array_fill_keys($seeds, 1), true);
        return $this->supplies($missing, true) ?? $this->supplies($shortSeeds);
    }
}
