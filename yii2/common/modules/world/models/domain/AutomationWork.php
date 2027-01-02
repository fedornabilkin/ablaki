<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Build,BuildClock,BuildStrength,BuildWork,Node};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory,ChestRepair,CraftInventory,CraftStorage,EquipmentExposure,StationResolver};
use common\modules\world\modules\economy\models\domain\{BudgetDisbursement,BudgetSpending,EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\{Connection,Query};
use yii\web\HttpException;

/** All changes run under the same world locks as manual commands. */
final class AutomationWork
{
    public function __construct(private Connection $db) {}

    private static function workers(Node $node): array
    {
        $db = Node::getDb();
        $hires = (new Query())->select(['s.user_id','s.hire_id','l.created_at'])->from(['s'=>'world_automation'])
            ->innerJoin(['l'=>'world_automation_log'],'l.id=s.hire_id')
            ->where(['s.job_node'=>$node->id, 's.job_build'=>null])->all($db);
        $workers = [];
        $batches = (new Query())->from('world_source_work')->where(['node_id'=>$node->id])
            ->andWhere(['not',['active_key'=>null]])->andWhere(['like','definition_json','"employment"'])->all($db);
        foreach ($hires as $hire) {
            $workers[(int)$hire['user_id']] = [(int)$hire['created_at'], (int)$hire['hire_id'], (int)$hire['user_id']];
        }
        foreach ($batches as $batch) {
            $terms = json_decode($batch['definition_json'], true)['employment'];
            $workers[(int)$batch['user_id']] ??= [(int)$batch['created_at'], (int)($terms['seniority'] ?? $batch['id']), (int)$batch['user_id']];
        }
        asort($workers);
        return $workers;
    }

    public static function freePlaces(Node $node, int $user): int
    {
        $workers = self::workers($node);
        unset($workers[$user]);
        return max(0, HiredExtraction::rates($node)['places'] - count($workers));
    }

    public static function trim(Node $node, int $places, bool $enabled = true): void
    {
        $db = Node::getDb();
        foreach (array_slice(array_keys(self::workers($node)), $places) as $user) {
            $op = CharacterAutomation::operation($db, $user, (int)$node->id);
            WorldSources::checkpoint((int)$node->id, $op, $user);
            $batch = (new Query())->from('world_source_work')->where(['active_key'=>$user . ':' . $node->id])->one($db);
            $facts = ['reason' => $enabled ? 'places_reduced' : 'hiring_closed'];
            if ($batch) {
                $definition = json_decode($batch['definition_json'], true);
                $terms = $definition['employment'];
                $wage = Money::parse($terms['reward_cr']);
                $earned = empty($terms['on_delivery']) && $definition['work_seconds'] > 0 ? $wage->ratioFloor(min((int)$batch['worked_seconds'], $definition['work_seconds']), $definition['work_seconds']) : Money::parse('0');
                $facts['earned_cr'] = $earned->decimal();
                if (!$earned->isZero()) (new BudgetDisbursement($db))->wage($terms['budget_id'], $user, $earned, $op, 'trim-'.$batch['id'], 'Оплата выполненной части партии', $terms['commitment_id']);
                if ($earned->compare($wage) < 0) (new BudgetSpending($db))->release($terms['commitment_id']);
                $db->createCommand()->delete('world_mining_worker', ['source_work_id'=>$batch['id']])->execute();
                $db->createCommand()->update('world_source_work', ['active_key'=>null,'status'=>'cancelled','completed_at'=>time(),'operation_id'=>$op], ['id'=>$batch['id']])->execute();
            }
            self::release($db, (int)$node->root_id, $user, (int)$node->id, $facts);
        }
    }

    public static function release(Connection $db, int $world, int $user, int $node, array $facts = []): void
    {
        $db->createCommand()->update('world_automation', ['job_node'=>null,'job_build'=>null,'action_code'=>null,'hire_id'=>null,'carry'=>0],
            ['world_id'=>$world,'user_id'=>$user,'job_node'=>$node])->execute();
        $event=CharacterAutomation::log($db, $world, $user, 'released', $node, null, $facts);
        if (!in_array($facts['reason'] ?? null,['hiring_closed','places_reduced','insufficient_budget'],true))
            WorkSlot::vacancy($node,'release:'.$event);
    }

    /** A reserved batch remains payable during a break. A new batch needs fresh funding. */
    public function reviewEmployment(int $user, array $state): array
    {
        $session = BuildWork::find()->alias('w')->innerJoin(['b'=>'world_builder'],'b.work_id=w.id')
            ->where(['b.user_id'=>$user,'w.user_id'=>$user,'w.ended_at'=>null])->andWhere(['<=','w.last_seen_at',time()-BuildWork::HEARTBEAT_SECONDS])->one();
        if ($session) {
            $project = $session->build;
            if ($project && $project->status === 'building') {
                $op = CharacterAutomation::operation($this->db,$user,(int)$project->node_id);
                BuildClock::checkpoint($project,time());
                $session->refresh(); $session->ended_at = (int)$session->accounted_at;
                if (!$session->save(false)) throw new \RuntimeException('Cannot close the expired manual build session.');
                $this->db->createCommand()->delete('world_builder',['user_id'=>$user,'work_id'=>$session->id])->execute();
                $project->finish($op);
                if ($project->status === 'building' && $project->commitment_id && (int)$project->owner_user_id !== $user && !$state['job_node']) {
                    $hire = CharacterAutomation::log($this->db,(int)$state['world_id'],$user,'hired',(int)$project->node_id,(int)$session->started_at);
                    $assignment=['job_node'=>(int)$project->node_id,'job_build'=>(int)$project->id,'hire_id'=>$hire,'action_code'=>null];
                    $this->db->createCommand()->update('world_automation',$assignment,['world_id'=>$state['world_id'],'user_id'=>$user])->execute();
                    $state=array_merge($state,$assignment);
                }
            }
        }
        if (!$state['job_node']) return $state;
        $node = Node::findOne((int)$state['job_node']);
        $facts = [];
        if ($state['job_build']) {
            $funded = Build::find()->where(['id'=>$state['job_build'],'status'=>'building'])->andWhere(['not',['commitment_id'=>null]])->exists();
        } else {
            $batch = (new Query())->from('world_source_work')->where(['active_key'=>$user.':'.$state['job_node']])->exists($this->db);
            if ($batch) return $state;
            $rates = $node && HiredExtraction::supports($node) ? HiredExtraction::rates($node) : null;
            $budget = $node ? (new EconomyHierarchy($this->db))->accounts((int)$node->id)['budget'] ?? null : null;
            $open = $node && $node->status === 'active' && $rates && $rates['enabled'];
            $funded = $open && $budget &&
                (new BudgetSpending($this->db))->available((int)$budget['id'])->compare(Money::parse($rates['reward_cr'])) >= 0;
            $facts['reason'] = $open ? 'insufficient_budget' : 'hiring_closed';
        }
        if (!$funded) {
            self::release($this->db,(int)$state['world_id'],$user,(int)$state['job_node'],$facts);
            $state['job_node'] = $state['job_build'] = $state['hire_id'] = $state['action_code'] = null;
        }
        return $state;
    }

    private function repairItem(int $user, array $unit, string $op): void
    {
        $db = $this->db;
        $wear = new EquipmentExposure($db);
        $current = $wear->settle((int)$unit['instance_id']);
        $damage = (int)$current['max_durability'] - (int)$current['durability'];
        $recipe = (new Query())->from('craft_recipe')->where(['active'=>1,'code'=>$unit['code'],'item_id'=>$unit['item_id']])->one($db);
        $materials = $recipe ? (new Query())->select(['i.*','r.item_quantity'])->from(['r'=>'craft_recipe_item'])
            ->innerJoin(['i'=>'craft_item'],'i.id=r.item_id')->where(['r.recipe_id'=>$recipe['id']])->orderBy('i.id')->all($db) : [];
        if (!$materials || $damage < 1) throw new GameError('ITEM_REPAIR_UNAVAILABLE','Для ремонта нужен действующий рецепт.');
        $store = new CraftStorage($db); $store->operationId = $op;
        $inventory = new CanonicalInventory($store);
        $store->workspaceNodeId = isset($unit['node_id']) ? (int)$unit['node_id'] : null;
        $resolver = new StationResolver($store);
        $equipment = [];
        $tools = (new Query())->select('item_id')->from('craft_recipe_tool')->where(['recipe_id'=>$recipe['id']])->column($db);
        foreach ($tools as $toolId) {
            $tool = $resolver->select($user,(int)$toolId);
            if (!$tool) throw new GameError('ITEM_REPAIR_UNAVAILABLE','Для ремонта нужен исправный инструмент.');
            $equipment[$tool['instance_id']] = $tool;
        }
        if ($recipe['station_id']) {
            $station = (new Query())->from('craft_station')->where(['id'=>$recipe['station_id'],'active'=>1])->one($db);
            if (!$station) throw new GameError('ITEM_REPAIR_UNAVAILABLE','Станция ремонта недоступна.');
            if ($station['item_id']) {
                $tool = $resolver->select($user,(int)$station['item_id'],true);
                if (!$tool) throw new GameError('ITEM_REPAIR_UNAVAILABLE','Для ремонта нужна доступная станция.');
                $equipment[$tool['instance_id']] = $tool;
            }
        }
        foreach ($materials as $item) {
            if (!$item['active'] || $item['kind'] !== 'material') throw new GameError('ITEM_REPAIR_UNAVAILABLE','Материалы для ремонта недоступны.');
            $inventory->change($user, $item, -\common\modules\world\modules\craft\models\domain\ToolService::portion(
                (int)$item['item_quantity'], $damage, (int)$current['max_durability'], (int)$recipe['output_quantity']));
        }
        foreach ($equipment as $tool) $wear->use($tool['instance_id'],1,1,$tool['is_station']);
        $wear->restore((int)$unit['instance_id'], $damage, time());
    }

    private function equipment(int $user): Query
    {
        return (new Query())->select(['instance_id'=>'e.id','e.durability','e.max_durability','i.item_id','d.code','s.node_id','i.slot'])
            ->from(['e'=>'craft_equipment_instance'])->innerJoin(['i'=>'craft_inventory'],'i.id=e.inventory_id')
            ->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')->innerJoin(['s'=>'craft_storage'],'s.id=i.storage_id')
            ->where(['e.status'=>'active','s.status'=>'active','s.owner_user_id'=>$user,'i.user_id'=>$user,'d.active'=>1])->andWhere('e.durability < e.max_durability');
    }

    private function candidates(int $user, int $site, array $state): array
    {
        $home = Node::findOne($site);
        if (!$home) return [];
        $scope = (new Query())->select('descendant_id')->from('world_node_closure')->where(['ancestor_id'=>$home->parent_id ?: $site]);
        $accepted = (new Query())->from('world_source_work')->where(['user_id'=>$user])->andWhere(['not',['active_key'=>null]])
            ->orderBy('id')->indexBy('node_id')->all($this->db);
        $nodes = Node::visibleTo($user)->andWhere(['or',['id'=>$scope],['id'=>array_keys($accepted)],['id'=>$state['job_node']]])->andWhere(['status'=>['active','constructing']])->with('template')->all();
        $projects = Build::find()->where(['active_node_id'=>array_map(static fn(Node $node)=>(int)$node->id,$nodes)])->indexBy('node_id')->all();
        $sourceTypes = [];
        foreach (EconomyRuntime::current($this->db)['profile']['actions'] as $action) {
            if ($action['quota'] === 'extraction_daily') $sourceTypes[$action['node']] = true;
        }
        $byId = []; $options = [];
        foreach ($nodes as $node) {
            $id = (int)$node->id; $byId[$id] = $node;
            $own = (int)$node->owner_user_id === $user;
            $base = ['node'=>$id,'depth'=>(int)$node->depth,'since'=>(int)$node->created_at,'slots'=>0,'wage'=>0,'seconds'=>1,'build'=>null,'action'=>null];
            $build = $projects[$id] ?? null;
            if ($build && !EstateSeries::canWork($build)) continue;
            if ($build && ($own || ($build->commitment_id && BuildWork::hasSlot($build, $user)))) {
                $options[] = array_merge($base, ['kind'=>$build->isRepair()?'repair':'build','build'=>(int)$build->id,
                    'paid'=>!$own,'wage'=>$own?0:self::units((string)$build->labor_budget),'seconds'=>max(1,(int)$build->required_seconds),
                    'slots'=>$build->builderLimit() === null ? PHP_INT_MAX : self::buildSlots($build, $user),'since'=>(int)$build->created_at]);
            } elseif ($own && $node->status === 'active' && $node->condition < $node->max_condition
                && (!isset(json_decode($node->settings_json ?: '{}',true)['care_v1']) || (int)$node->condition * 4 <= (int)$node->max_condition * 3)) {
                $options[] = $base + ['kind'=>'repair','paid'=>false];
            }
            if ($node->status !== 'active' || (!isset($accepted[$id]) && !isset($sourceTypes[$node->template->code ?? ''])) || (!$own && !HiredExtraction::supports($node))) continue;
            $rates = $own ? null : HiredExtraction::rates($node);
            $slots = 1; // An accepted batch can resume after the employer closes new hiring.
            if ($rates && !isset($accepted[$id]) && (!$rates['enabled'] || !($slots = self::freePlaces($node, $user)))) continue;
            $batch = $accepted[$id] ?? null;
            $actions = $batch ? [$batch['action_code']=>json_decode($batch['definition_json'],true)] : WorldSources::options($node);
            foreach ($actions as $action=>$definition) {
                $options[] = array_merge($base, ['kind'=>'source','paid'=>!$own,'action'=>$action,'definition'=>$definition,
                    'wage'=>$own?0:self::units($definition['employment']['reward_cr'] ?? $rates['reward_cr']),
                    'seconds'=>max(1,$definition['work_seconds']),'slots'=>$own?0:$slots,'accepted'=>(bool)$batch]);
            }
        }
        $beds = $this->equipment($user)->innerJoin(['f'=>'world_furnishing_rule'],'f.item_id=i.item_id')
            ->andWhere(['s.kind'=>'placement','f.lodging'=>1])->all($this->db);
        foreach ($beds as $bed) {
            $node = $byId[$bed['node_id']] ?? null;
            if ($node && (int)$node->owner_user_id === $user && NodeAvailability::activePath($this->db,(int)$node->id))
                $options[] = ['kind'=>'furnishing','node'=>(int)$node->id,'depth'=>(int)$node->depth+1,'since'=>(int)$node->created_at,
                    'unit'=>$bed,'paid'=>false,'build'=>null,'action'=>null,'wage'=>0,'seconds'=>1,'slots'=>0];
        }
        $chests = (new Query())->select(['i.id','i.item_id','s.node_id'])->from(['i'=>'craft_inventory'])
            ->innerJoin(['s'=>'craft_storage'],'s.id=i.storage_id')->innerJoin(['c'=>'craft_container'],'c.id=i.id AND c.user_id=i.user_id')
            ->where(['i.user_id'=>$user,'s.kind'=>'placement','s.status'=>'active','s.owner_user_id'=>$user,'i.item_quantity'=>1])
            ->andWhere('c.durability < c.max_durability')->all($this->db);
        foreach ($chests as $chest) {
            $node=$byId[$chest['node_id']] ?? null;
            if ($node && (int)$node->owner_user_id === $user && NodeAvailability::activePath($this->db,(int)$node->id))
                $options[]=['kind'=>'chest','node'=>(int)$node->id,'depth'=>(int)$node->depth+1,'since'=>(int)$node->created_at,
                    'unit'=>['instance_id'=>(int)$chest['id'],'item_id'=>(int)$chest['item_id']],'paid'=>false,'build'=>null,'action'=>null,'wage'=>0,'seconds'=>1,'slots'=>0];
        }
        // A trip is not a hire. Preserve the preference across a restart or a
        // shared campsite leg, then re-run the normal checks before any effect.
        $intent = null;
        if (($state['phase'] ?? null)==='travel') {
            $data=(new Query())->select('facts_json')->from('world_automation_log')
                ->where(['world_id'=>$state['world_id'],'user_id'=>$user,'kind'=>'travel'])
                ->orderBy(['id'=>SORT_DESC])->scalar($this->db);
            $intent=json_decode($data ?: '{}',true)['work'] ?? null;
        }
        foreach ($options as &$option) {
            $option['key']=hash('sha256',json_encode([$option['kind'],$option['node'],$option['action'],$option['build'],
                $option['unit']['instance_id'] ?? null,$option['wage'],$option['seconds'],$byId[$option['node']]->owner_user_id]));

            $retained = $state['job_node'] && $option['node'] === (int)$state['job_node'] && $option['build'] === ($state['job_build'] ? (int)$state['job_build'] : null) && $option['action'] === $state['action_code'];
            $continuing = !empty($state['step_id']) && $state['phase']===$option['kind']
                && (int)$state['target_id']===$option['node']
                && (int)$state['step_id']===(int)($option['build'] ?? $accepted[$option['node']]['id'] ?? 0);
            $option['rank'] = (($option['accepted'] ?? false) && $option['paid']) ? -1 : ($retained ? 0 :
                ($continuing || $intent===$option['key'] ? 1 : ($option['paid'] ? 3 : ($option['kind'] === 'source' ? 4 : 2))));
        }
        unset($option);
        usort($options, static function ($a,$b) {
            if ($a['rank'] !== $b['rank']) return $a['rank'] <=> $b['rank'];
            if ($a['rank'] === 3) {
                $rate = intdiv($b['wage'],$b['seconds']) <=> intdiv($a['wage'],$a['seconds']);
                $rate = $rate ?: (($b['wage'] % $b['seconds']) * $a['seconds'] <=> ($a['wage'] % $a['seconds']) * $b['seconds']);
                return $rate ?: ($b['slots'] <=> $a['slots']) ?: ([$a['node'],$a['action']] <=> [$b['node'],$b['action']]);
            }
            return [-$a['depth'],$a['since'],$a['node'],$a['unit']['instance_id'] ?? 0,$a['action']] <=> [-$b['depth'],$b['since'],$b['node'],$b['unit']['instance_id'] ?? 0,$b['action']];
        });
        return $options;
    }

    private static function units(string $decimal): int { return (int)str_replace('.','',Money::parse($decimal)->decimal()); }

    private static function buildSlots(Build $build, int $user): int
    {
        $manual = BuildWork::find()->select('user_id')->where(['build_id'=>$build->id,'ended_at'=>null])
            ->andWhere(['>','last_seen_at',time()-BuildWork::HEARTBEAT_SECONDS])->column();
        $reserved = (new Query())->select('user_id')->from('world_automation')->where(['job_build'=>$build->id])->column();
        return max(0,$build->builderLimit()-count(array_diff(array_unique(array_merge($manual,$reserved)),[$user,$build->owner_user_id])));
    }

    private static function location(int $node): int
    {
        $place=Node::requireOne($node);
        return $place->status==='constructing' ? (int)$place->parent_id : $node;
    }

    /** Credit only the previously selected batch/project, up to its last scheduled boundary. */
    public function settle(int $user, array $state, int $seconds, string $op): void
    {
        if (!$state['step_id'] || $seconds < 1) return;
        $db = $this->db; $node = (int)$state['target_id'];
        try {
            $presence=new WorldPresence($db);
            if ($presence->timed() && $presence->current($user)['node_id']!==self::location($node)) return;
            $db->transaction(function () use ($db,$user,$state,$seconds,$op,$node) {
                if ($state['phase'] === 'source') {
                    $batch = (new Query())->from('world_source_work')->where(['id'=>$state['step_id'],'active_key'=>$user.':'.$node])->one($db);
                    if (!$batch) return;
                    WorldSources::start($node,$user,$op,$batch['action_code'],null,null,true);
                    // A paused manual batch can be continued by automation. Keep that
                    // provenance through blocked delivery, restarts and later manual retries.
                    $progress = ['worked_seconds' => new \yii\db\Expression('[[worked_seconds]] + :credit', [':credit' => $seconds])];
                    $definition = json_decode($batch['definition_json'], true, 512, JSON_THROW_ON_ERROR);
                    if (empty($definition['automatic_progress'])) {
                        $definition['automatic_progress'] = true;
                        $progress['definition_json'] = \common\modules\world\support\CanonicalJson::encode($definition);
                    }
                    $db->createCommand()->update('world_source_work', $progress, ['id' => $batch['id']])->execute();
                    WorldSources::checkpoint($node,$op,$user);
                    PlayerDays::record($db, $user, 'automatic', 'source');
                } elseif (in_array($state['phase'],['repair','build'],true)) {
                    $build=Build::findOne(['id'=>$state['step_id'],'active_node_id'=>$node]);
                    if (!$build || !EstateSeries::acceptsInterval($build,(int)($state['tick_at']??0))) return;
                    Node::readable($node,$user); $build->assertOpen();
                    if ((int)$build->owner_user_id !== $user && (!$build->commitment_id || !BuildWork::hasSlot($build,$user))) return;
                    if (!NodeAvailability::activePath($db,(int)$build->parent_id)) return;
                    $this->advanceBuild($build,$user,$seconds,$op);
                    PlayerDays::record($db, $user, 'automatic', $state['phase']);
                    if ($build->status !== 'building') {
                        $paid = BuildWork::find()->where(['build_id'=>$build->id,'user_id'=>$user])->sum('paid_amount');
                        CharacterAutomation::log($db,(int)$state['world_id'],$user,'build_completed',$node,null,[
                            'build_id'=>(int)$build->id, 'earned_cr'=>Money::parse((string)($paid ?: '0'))->decimal(),
                        ]);
                    }
                }
            });
        } catch (GameError|HttpException $ignored) { /* Access or tool availability changed since selection. */ }
    }

    /** Probe a remote task inside a savepoint: no hire, budget hold, repair
     * or stock movement survives the probe. A failed walk only rejects this option. */
    private function attempt(int $user,?array $current,array $option,callable $start): array
    {
        if ($current===null) return $this->db->transaction($start);
        $presence=new WorldPresence($this->db);
        $where=self::location($option['node']);
        if ($current['node_id']===$where) return $this->db->transaction($start);
        if (!$presence->timed() || !$current['position']) {
            return $this->db->transaction(function () use ($presence,$user,$where,$current,$start) {
                $presence->step($user,$where,$current);
                return $start();
            });
        }
        $probe=$this->db->beginTransaction();
        try { $choice=$start(); }
        finally { $probe->rollBack(); }
        if ($choice[0]==='blocked') return $choice;
        $leg=$this->db->transaction(fn()=>$presence->step($user,$where,$current));
        return ['travel',$leg['journey']['target_node_id'] ?? $where,null,null,$option['key']];
    }

    /** Phase, node, step, optional assistance reason and opaque travel preference. */
    public function choose(int $user, int $site, array $state, string $op, ?NpcProductionStock $stock = null, ?array $current = null): array
    {
        $db = $this->db; $blocked = 'idle'; $blockedParents = []; $waitingAt = null;
        $unreachable=[]; $reason=null;
        $options = $this->candidates($user,$site,$state);
        if ($state['job_node'] && !array_filter($options, static fn($option)=>$option['rank']<=0)) {
            self::release($db,(int)$state['world_id'],$user,(int)$state['job_node']);
            $state['job_node'] = null;
        }
        foreach ($options as $option) {
            $node = $option['node']; $kind = $option['kind'];
            if (isset($unreachable[$node])) continue;
            if (isset($blockedParents[$node]) && in_array($kind,['repair','build'],true)) continue;
            $target = null;
            if ($stock && $kind === 'source' && !$option['paid'] && !$option['accepted']) {
                $target = $stock->target($node, $option['definition']['output']);
                if ($target === null) continue;
            }

            try {
                return $this->attempt($user,$current,$option,function () use ($option,$node,$kind,$user,$op,$db,$state,$target) {
                    $step = null;
                    if ($kind === 'furnishing') $this->repairItem($user,$option['unit'],$op);
                    elseif ($kind === 'chest') {
                        $store = new CraftStorage($db);
                        $store->operationId = $op; $store->allowPlacedChests = true; $store->workspaceNodeId = $node;
                        (new ChestRepair($store))->repair($user,$option['unit']['instance_id'],$option['unit']['item_id']);
                    } elseif ($kind === 'source') {
                        $broken = $this->equipment($user)->andWhere(['s.kind'=>'backpack','d.code'=>$option['definition']['tools'],'e.durability'=>0])
                            ->andWhere(['between','i.slot',1,(new CraftInventory(new CraftStorage($db)))->capacity($user)['active_slots']])->orderBy('e.id')->one($db);
                        if ($broken) {
                            try {
                                $broken['node_id'] = $node;
                                $db->transaction(fn()=>$this->repairItem($user,$broken,$op));
                                return ['tool_repaired',$node,null];
                            } catch (GameError|HttpException $ignored) { /* The source resolver can use a spare. */ }
                        }
                        $batch = WorldSources::start($node,$user,$op,$option['action'],$target,null,true);
                        $step = (int)$batch['id'];
                        if ($batch['blocked_code']) {
                            WorldSources::checkpoint($node,$op,$user);
                            if ((new Query())->from('world_source_work')->where(['id'=>$step])->andWhere(['not',['blocked_code'=>null]])->exists($db))
                                return ['blocked',$node,null];
                        }
                    } else {
                        $build = $option['build'] ? Build::requireOne($option['build']) : Build::repair($user,$node,$op,null,true);
                        $build->assertOpen();
                        if (!NodeAvailability::activePath($db,(int)$build->parent_id)) throw new GameError('BUILD_UNAVAILABLE','Площадка недоступна.');
                        $step = (int)$build->id;
                    }
                    if ($option['paid'] && (!$state['job_node'] || $node !== (int)$state['job_node'])) {
                        if ($state['job_node']) self::release($db,(int)$state['world_id'],$user,(int)$state['job_node']);
                        $hire = isset($batch) ? (json_decode($batch['definition_json'],true)['employment']['seniority'] ?? null) : null;
                        $hire ??= CharacterAutomation::log($db,(int)$state['world_id'],$user,'hired',$node,isset($batch)?(int)$batch['created_at']:null);
                        $db->createCommand()->update('world_automation',['job_node'=>$node,'job_build'=>$option['build'],'action_code'=>$option['action'],'hire_id'=>$hire],
                            ['user_id'=>$user,'world_id'=>$state['world_id']])->execute();
                    }
                    return [$kind,$node,$step];
                });
            } catch (GameError|HttpException $error) {
                $code=$error instanceof GameError ? $error->reason : null;
                if ($code==='WALK_UNEXPLORED') {
                    $unreachable[$node]=true;
                    $reason='route_unavailable';
                    $blocked='blocked';
                    if (!empty($option['accepted']) && $option['paid']) return [$blocked,$node,null,$reason];
                    if ($option['rank']===0 && $state['job_node']) {
                        self::release($db,(int)$state['world_id'],$user,$node,['reason'=>$reason]);
                        $state['job_node']=null;
                    }
                    continue;
                }
                if (in_array($kind,['furnishing','chest'],true)) {
                    $ancestors = (new Query())->select('ancestor_id')->from('world_node_closure')->where(['descendant_id'=>$node])->column($db);
                    $blockedParents += array_fill_keys($ancestors,true);
                    $blocked = 'waiting_materials'; $waitingAt = $node;
                } elseif ($blocked !== 'waiting_materials') {
                    $blocked = $error instanceof GameError && $error->reason === 'SOURCE_TOOL_REQUIRED' ? 'missing_tool' : 'blocked';
                    $waitingAt = $node;
                }
                if ($blocked==='blocked') $reason=match($code) {
                    'EMPLOYER_STORAGE_FULL'=>'storage_full', 'EMPLOYER_STORAGE_REQUIRED'=>'storage_missing',
                    'SOURCE_COOLDOWN'=>'work_cooldown', 'SOURCE_DAILY_LIMIT','ECONOMY_QUOTA_EXHAUSTED'=>'work_limit',
                    default=>null,
                };
                if ($option['rank'] <= 0 && $state['job_node']) {
                    if ($error instanceof GameError && $error->reason === 'INSUFFICIENT_WAGE_BUDGET') {
                        self::release($db,(int)$state['world_id'],$user,$node,['reason' => 'insufficient_budget']); $state['job_node'] = null;
                        continue;
                    }
                    if ($blocked === 'blocked' && $error instanceof GameError) {
                        if ($error->reason === 'EMPLOYER_STORAGE_FULL') return [$blocked,$node,null,'storage_full'];
                        if ($error->reason === 'EMPLOYER_STORAGE_REQUIRED') return [$blocked,$node,null,'storage_missing'];
                    }
                    return $reason ? [$blocked,$node,null,$reason] : [$blocked,$node,null];
                }
            }
        }
        return $reason ? [$blocked,$waitingAt,null,$reason] : [$blocked,$waitingAt,null];
    }

    private function advanceBuild(Build $build,int $user,int $seconds,string $op): void
    {
        BuildClock::checkpoint($build,time());
        $earned = min($seconds,EstateSeries::limit($build)-(int)$build->worked_seconds);
        if ($earned > 0) {
            $row = BuildWork::find()->where(['build_id'=>$build->id,'user_id'=>$user])->andWhere(['not',['ended_at'=>null]])->orderBy(['id'=>SORT_DESC])->one();
            if (!$row) {
                $row = new BuildWork();
                $row->setAttributes(['build_id'=>$build->id,'user_id'=>$user,'started_at'=>time(),'seconds'=>0,'paid_amount'=>'0.0000'],false);
            }
            $row->ended_at = $row->last_seen_at = $row->accounted_at = time();
            $row->seconds += $earned;
            if (!$row->save(false)) throw new \RuntimeException('Cannot record offline construction.');
            $build->worked_seconds += $earned;
            if (!$build->save(false)) throw new \RuntimeException('Cannot record offline progress.');
            BuildStrength::synchronize($build);
        }
        $build->finish($op, false, $user);
    }
}
