<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Node,Supplies,WorldTime};
use common\modules\world\support\{CommandBus,GameError,JobQueue,Locks};
use common\services\user\UserActivity;
use yii\db\{Connection,Expression,Query};
use yii\web\HttpException;

/** Offline decisions are made in an owner-scoped queue transaction. Read APIs never advance the clock. */
final class CharacterAutomation
{
    private const PERIOD = 30;
    public const JOB = 'world.automation.tick';
    private const FOOD_ACTIONS = ['dig','sow','water','mulch','harvest','cancel','cook','make_seeds','fetch_harvest','buy_supplies','buy_meal','stock_kitchen','stock_seeds','make_shovel'];
    private const WITHOUT_TASK = ['idle','rest','lunch','waiting_food','food_recovery','crop_growing','waiting_materials','missing_tool','blocked'];
    // Travel, digging, sowing, harvesting and completed batches already publish their own domain events.
    private const CHRONICLE_ACTIONS = ['eating','buy_meal','buy_supplies','fetch_harvest','cook','make_seeds','make_shovel',
        'water','mulch','cancel','source','build','repair','tool_repaired','furnishing','chest'];
    // An event type acquires a scope, predicate and priority when its handler is implemented.
    public const EVENT_RULES = ['fire'=>null,'flood'=>null,'conversation'=>null,'caravan'=>null,'festival'=>null];

    public function __construct(private Connection $db) {}

    private function members(int $world): Query
    {
        $query = (new Query())->from(['m'=>'world_membership'])->innerJoin(['u'=>'user'],'u.id=m.user_id')
            ->innerJoin(['a'=>'game_actor'],'a.user_id=m.user_id')->where(['m.world_id'=>$world,'a.kind'=>'player']);
        if (isset($this->db->getTableSchema('user')->columns['blocked_at'])) {
            $query->andWhere(['or', ['u.blocked_at'=>null], ['u.blocked_at'=>0]]);
        }
        return $query;
    }

    public function discover(): void
    {
        $db = $this->db;
        $rules = EconomyRuntime::current($db)['profile']['automation'] ?? null;
        if (!$rules || !$db->getTableSchema('world_automation') || !UserActivity::available($db)) return;
        $db->transaction(function () use ($db,$rules) {
            (new Locks($db))->row('world_registry',['id'=>1]);
            $world = EconomyRuntime::world($db);
            $rows = $this->members($world)->select(['m.user_id','s.due_at','s.tick_at'])->leftJoin(['s'=>'world_automation'],'s.world_id=m.world_id AND s.user_id=m.user_id')
                ->andWhere(['or',['s.due_at'=>null],['<=','s.due_at',time()],
                    ['and',['s.phase'=>'no_elixir'],['m.user_id'=>AutomationElixir::stock()->select('i.user_id')]]])
                ->andWhere(['or',['u.latest_activity'=>null],['<=','u.latest_activity',UserActivity::date(time()-$rules['absence_seconds'])],
                    ['and',['or',['>','s.until_at',0],['not',['s.step_id'=>null]]],['<>','s.phase','manual']]])
                ->orderBy(new Expression('COALESCE(s.due_at, 0), m.id'))->limit(100)->all($db);
            $queue = new JobQueue($db);
            foreach ($rows as $row) {
                $user = (int)$row['user_id'];
                $key = implode(':',[$world,$user,'due',$row['tick_at'] ?? intdiv(time(),self::PERIOD),(int)$row['due_at']]);
                $queue->enqueue(self::JOB,$key,['world'=>$world,'user'=>$user],$user);
            }
        });
    }

    public static function operation(Connection $db,int $user,?int $node=null,string $type='world.automation.step'): string
    {
        $id = bin2hex(random_bytes(16));
        $db->createCommand()->insert('game_operation',['id'=>$id,'user_id'=>$user,'type'=>$type,'created_at'=>time()]
            + EconomyRuntime::operationContext($db,['node_id'=>$node]))->execute();
        return $id;
    }

    public static function log(Connection $db,int $world,int $user,string $kind,?int $node,?int $at=null, array $facts=[]): int
    {
        $db->createCommand()->insert('world_automation_log',['world_id'=>$world,'user_id'=>$user,'kind'=>$kind,'node_id'=>$node,'created_at'=>$at ?? time(),'facts_json'=>$facts ? json_encode($facts,JSON_THROW_ON_ERROR) : null])->execute();
        return (int)$db->getLastInsertID();
    }

    public function view(int $user): array
    {
        $db = $this->db; $rules = EconomyRuntime::current($db)['profile']['automation'] ?? null;
        if (!$rules || !$db->getTableSchema('world_automation')) return ['enabled'=>false];
        $key = ['world_id'=>EconomyRuntime::world($db),'user_id'=>$user];
        $state = (new Query())->from('world_automation')->where($key)->one($db);
        $entries = (new Query())->select(['kind','node_id','created_at','facts_json'])->from('world_automation_log')->where($key)->orderBy(['id'=>SORT_DESC])->limit(30)->all($db);
        $names = (new WorldAccessPolicy($user))->nodeNames($db,[...array_column($entries,'node_id'),$state['job_node'] ?? null]);
        return ['enabled'=>true,'doses'=>AutomationElixir::count($db,$user),'dose_seconds'=>$rules['dose_seconds'],'until_at'=>(int)($state['until_at'] ?? 0),
            'phase'=>$state['phase'] ?? 'idle','job_node'=>isset($state['job_node'])?(int)$state['job_node']:null,'job_name'=>$names[$state['job_node'] ?? null] ?? null,'diary'=>array_map(static fn($e)=>[
                'kind'=>$e['kind'],'facts'=>array_diff_key(json_decode($e['facts_json'] ?? '{}',true) ?: [], ['work'=>true,'kitchen_input'=>true]) ?: null,'created_at'=>(int)$e['created_at'],'node_id'=>$e['node_id']===null?null:(int)$e['node_id'],'node_name'=>$names[$e['node_id']] ?? null],$entries),'server_time'=>time()];
    }

    private function schedule(array $rules,int $world,int $now): array
    {
        $db = $this->db;
        $flags = new WorldFlags($db,\Yii::$app->getModule('world'));
        $policy = (new WorldNights($db,$flags))->policy($world);
        $night = $policy ? NightCalendar::currentOrNext($policy,$now) : null;
        if ($night && $now >= $night['started_at']) return ['rest',$night['ended_at']];
        $game = WorldTime::gameAt($db,$now,$world);
        $day = (new \DateTimeImmutable('@'.$game))->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(0,0);
        $start = $day->setTime($rules['shift_start_hour'],0)->getTimestamp();
        $end = $day->setTime($rules['shift_end_hour'],0)->getTimestamp();
        $lunch = $day->setTime(12,0)->getTimestamp(); $resume = $lunch + $rules['lunch_minutes']*60;
        if ($game < $start) { $phase = 'rest'; $boundary = $start; }
        elseif ($game >= $end) { $phase = 'rest'; $boundary = $day->modify('+1 day')->setTime($rules['shift_start_hour'],0)->getTimestamp(); }
        elseif ($game >= $lunch && $game < $resume) { $phase='lunch'; $boundary=$resume; }
        else { $phase='shift'; $boundary=$game < $lunch ? min($lunch,$end) : $end; }
        $real = WorldTime::realAt($db,$boundary,$world);
        return [$phase,$night ? min($real,$night['started_at']) : $real];
    }

    private function move(int $user, int $node): array
    {
        $presence = new WorldPresence($this->db);
        $current = $presence->current($user);
        if ($current['node_id'] === $node || ($current['journey']['target_node_id'] ?? null) === $node) return $current;
        return $presence->step($user,$node,$current);
    }

    private function dailySupplies(int $user,int $site,bool $firstRoot=false): ?array
    {
        if (!$site || !NodeAvailability::activePath($this->db,$site)) return null;
        try {
            return $this->db->transaction(function () use ($user,$site,$firstRoot) {
                $current = (new WorldPresence($this->db))->current($user);
                if (!empty($current['journey'])) return null;
                if ($firstRoot) {
                    (new SupplyGrant($this->db))->plan($user,'gather',true);
                } else {
                    $supply = Supplies::state($site,$user);
                    if (!($supply['gather_can_claim'] ?? $supply['gather_available'])) return null;
                }
                if ($current['node_id'] !== $site) {
                    $current = $this->move($user,$site);
                    if (!empty($current['journey'])) return ['supply_travel',['arrives_at'=>$current['journey']['arrives_at']]];
                }
                $op = self::operation($this->db,$user,$site);
                $claim = Supplies::gather($site,$user,$op,true,$firstRoot);
                $facts = ['quantity'=>array_sum(array_column($claim['gathered_items'],'quantity'))];
                foreach ($claim['gathered_items'] as $item) {
                    if (!isset($item['code'])) continue;
                    $facts['items'][$item['code']] = $item['quantity'];
                    $facts['item_names'][$item['code']] = $item['name'];
                }
                return ['gather',$facts];
            });
        } catch (GameError $error) {
            if (!in_array($error->reason,['SUPPLIES_ALREADY_CLAIMED','SUPPLIES_EXHAUSTED','BACKPACK_FULL','SUPPLIES_UNAVAILABLE',
                'WALK_UNEXPLORED','NODE_UNAVAILABLE','NODE_NOT_FOUND','OWNER_REQUIRED','NOT_A_SOURCE'],true)) throw $error;
            return null;
        }
    }

    /** Validate the same work rules before walking, but commit local effects only on arrival. */
    private function chooseWork(int $user, int $site, array $state, string $op, ?NpcProductionStock $stock): array
    {
        $presence = new WorldPresence($this->db);
        $current = $presence->current($user);
        if (!empty($current['journey'])) {
            return ['travel',$current['journey']['target_node_id'],null];
        }
        return (new AutomationWork($this->db))->choose($user,$site,$state,$op,$stock,$current);
    }

    private function needs(int $user,array $member,array $food,string $schedule,string $op, ?NpcProductionStock $stock): ?array
    {
        $db = $this->db;
        $hungry = WorldFood::hungry($db,$user) || $food['hp'] < 60;
        $hasLunched = $food['last_food_at'] && (WorldFood::mealWindow($food['last_food_at'],$db)['current']['starts_at'] ?? 0) === (WorldFood::mealWindow(time(),$db)['current']['starts_at'] ?? -1);
        if ($hungry || ($schedule === 'lunch' && !$hasLunched)) {
            foreach ($food['foods'] as $portion) if ($portion['can_eat']) {
                try {
                    $db->transaction(fn()=>WorldFood::consume($db,$user,$portion['code'],$food['revision'],$op));
                    return ['eating',null];
                } catch (GameError|HttpException $ignored) { /* Another available, unreserved portion may be edible. */ }
            }
            $planner = new AutomationFood($db,$user,$op,$stock);
            $task = $schedule === 'rest' ? null : $planner->plan((int)$member['starter_site_id'],$food);
            if (!$task || $task[0] === 'food_recovery' || ($task[0] === 'crop_growing' && $food['hp'] <= 15)) {
                if ($meal = $planner->buyMeal($food)) return $meal;
            }
            if ($task) return $task;
            if ($schedule === 'rest') return ['rest',null];
            // A meal repeat limit is not a ban on growing the next meal.
            // At low health the canteen still has first refusal above. A failed
            // purchase must not prevent the operator from growing the next meal.
            if ($hungry && $schedule==='shift' && $stock && $member['username']==='bot'
                && !$food['disorder_until']
                && array_filter($food['foods'],static fn($f)=>$f['code']==='world-cooked-carrot' && !$f['repeat_remaining'])) {
                $farm=$planner->plan((int)$member['starter_site_id'],$food,false,true,true);
                if ($farm) return $farm;
            }
            if ($hungry) return ['waiting_food',null];
        }
        if ($schedule === 'rest') return ['rest',null];
        if ($schedule === 'shift' && $member['username'] === 'bot') {
            if ($stock && !$hungry && !(new Query())->from('world_crop_cycle')->where(['owner_user_id'=>$user,'closed_at'=>null])->exists($db)) {
                try {
                    $delivery = $db->transaction(fn() => (new CanteenSupply($db))->step($user,$op,$stock));
                    if ($delivery) return $delivery;
                } catch (GameError|HttpException $e) {
                    if (($e instanceof GameError ? $e->status : $e->statusCode) >= 500) throw $e;
                    // A blocked optional sale must not prevent ordinary work.
                }
            }
            $farm = (new AutomationFood($db,$user,$op,$stock))->plan((int)$member['starter_site_id'],$food,false,true);
            if ($farm && $farm[0] !== 'crop_growing') return $farm;
        }
        if ($schedule === 'shift' && (new Query())->from('world_crop_cycle')->where(['owner_user_id'=>$user,'closed_at'=>null])->exists($db))
            return (new AutomationFood($db,$user,$op))->plan((int)$member['starter_site_id'],$food,true);
        return $schedule === 'lunch' ? ['lunch',null] : null;
    }

    private function assistance(int $world,array $member,int $absentSince,?string $reason,?int $node,?string $op): void
    {
        $db = $this->db;
        $user = (int)$member['user_id'];
        $last = (new Query())->from('world_automation_log')->where(['world_id'=>$world,'user_id'=>$user,'kind'=>['needs_help','resumed']])
            ->andWhere(['>', 'created_at', $absentSince])
            ->orderBy(['id'=>SORT_DESC])->one($db);
        $facts = json_decode($last['facts_json'] ?? '{}', true);
        $previous = $facts['reason'] ?? null;
        $previousReasons = $previous ? explode('+',$previous) : [];
        $announced = $facts['announced'] ?? $previousReasons;
        if (!$reason && in_array('no_lodging',$previousReasons,true) && !$this->home($member)) $reason = 'no_lodging';
        if ($reason === $previous) return;
        if (!$reason) {
            self::log($db,$world,$user,'resumed',$node,null,['announced'=>$announced]);
            return;
        }
        $messages = [
            'waiting_food'=>'Персонаж голоден. Положите порцию в рюкзак или проверьте грядку, лопату, семена, воду, бюджет огорода и костёр.',
            'missing_tool'=>'Для доступной работы нужен исправный инструмент. Проверьте снаряжение.',
            'waiting_materials'=>'Для ремонта не хватает материалов. Пополните запас на объекте.',
            'storage_full'=>'Мини-склад заполнен. Персонаж продолжит работу, когда появится место.',
            'storage_missing'=>'Мини-склад недоступен. Персонаж ждёт восстановления склада.',
            'route_unavailable'=>'Нет прохода к месту работы. Проверьте вход и исследованные клетки.',
            'work_cooldown'=>'Источник восстанавливается. Персонаж проверит его позднее.',
            'work_limit'=>'Дневной лимит добычи исчерпан. Персонаж проверит работу в следующий игровой день.',
            'blocked'=>'Персонаж исчерпал доступные варианты работы. Проверьте рабочее место и запасы.',
            'no_lodging'=>'Назначьте кровать в своём укрытии или проверьте свободные места и баланс для общественного ночлега.',
        ];
        $new = array_diff(explode('+',$reason),$announced);
        self::log($db,$world,$user,'needs_help',$node,null,['reason'=>$reason,'announced'=>array_merge($announced,$new)]);
        if (!$new) return;
        $body = implode(' ',array_map(static fn($part)=>$messages[$part],$new));
        $op ??= self::operation($db,$user,$node);
        (new CommandBus($db,new WorldFlags($db,\Yii::$app->getModule('world'))))->emit($op,$user,'world.automation.stuck',['body'=>$body,'absent_since'=>$absentSince]);
    }

    private function home(array $member, bool $allowInn = true): ?int
    {
        $lodging = (new LodgingAssignments($this->db))->current((int)$member['actor']);
        $id = $lodging['node_id'] ?? null;
        if (!$id) {
            if (!$allowInn) return null;
            $offer = (new PublicInn($this->db))->offer((int)$member['user_id'], (int)$member['world_id']);
            return !empty($offer['available']) ? $offer['node_id'] : null;
        }
        return $id && NodeAvailability::activePath($this->db,$id) && Node::visibleTo((int)$member['user_id'])->andWhere(['id'=>$id])->exists() ? $id : null;
    }

    /** Leave only the public inn. Waiting elsewhere is not a reason to start a journey. */
    private function daytimeExit(array $member): ?int
    {
        $db = $this->db;
        $user = (int)$member['user_id'];
        $world = (int)$member['world_id'];
        $site = (int)$member['starter_site_id'];
        if (!$site || !$db->getTableSchema('world_inn_stay')) return null;
        $current = (new WorldPresence($db))->current($user);
        if (!$current['node_id'] || $current['node_id'] === $site || !empty($current['journey'])) return null;
        if (!(new Query())->from('world_node')->where(['id'=>$current['node_id'],'root_id'=>$world,'code'=>'npc-bot-inn'])->exists($db)) return null;
        if (!Node::visibleTo($user)->andWhere(['id'=>$site,'root_id'=>$world,'owner_user_id'=>$user,
            'node_type'=>'PLOT','status'=>'active'])->exists($db) || !NodeAvailability::activePath($db,$site)) return null;
        return $site;
    }

    private function waitForCrop(int $user,int $home,int $bed,int $due): bool
    {
        $presence = new WorldPresence($this->db);
        if (!$presence->timed()) return false;
        $current = $presence->current($user);
        if ($current['node_id'] !== $bed) return false;
        $target = (new WorldWalk($this->db))->anchor($home);
        $route = WorldWalk::route($current['position'],$target,$home,$bed===$home);
        return time()+2*$route['duration_seconds'] >= $due;
    }

    public function perform(array $payload,array $job): void
    {
        $db = $this->db;
        if (!$db->getTransaction()) throw new \LogicException('Automation requires the queue transaction.');
        $flags = new WorldFlags($db,\Yii::$app->getModule('world')); $flags->requireFlag('world_write'); $flags->requireFlag('storage_v2');
        $user = (int)$payload['user']; $world = (int)$payload['world']; $now = time();
        $rules = EconomyRuntime::current($db)['profile']['automation'] ?? null;
        if (!$rules || $world !== EconomyRuntime::world($db) || $user !== (int)$job['owner_user_id'] || !UserActivity::available($db)) return;
        $member = $this->members($world)->select(['m.*','actor'=>'a.id','u.username','u.latest_activity'])->andWhere(['m.user_id'=>$user])->one($db);
        if (!$member) return;
        $key = ['user_id'=>$user,'world_id'=>$world];
        $state = (new Query())->from('world_automation')->where($key)->one($db);
        if (!$state) {
            $db->createCommand()->insert('world_automation',$key)->execute();
            $state = (new Query())->from('world_automation')->where($key)->one($db);
        }
        if ($state['due_at'] > $now && ($state['phase'] !== 'no_elixir' || !AutomationElixir::count($db,$user))) return;
        $seen = max((int)$member['joined_at'],UserActivity::timestamp($member['latest_activity']) ?? 0);
        $until = (int)$state['until_at']; $carry = 0; $next = $now + self::PERIOD;
        $node = null; $step = null; $facts = [];
        $resident = $member['username'] === 'bot' ? (new NpcElixirSupply($db))->resident($world, $user) : null;
        if (!$resident && !EconomyRuntime::admission($db,$user)['allowed']) { $phase='paused'; $until=0; $next=$now+600; }
        elseif ($seen+$rules['absence_seconds'] > $now) {
            $phase='manual'; $next=max($next,$seen+$rules['absence_seconds']);
            if ($until <= $now) $until=0;
        } elseif (!$until && ($journey = (new WorldPresence($db))->current($user)['journey'] ?? null)) {
            // The player already started this route. Walking continues without opening a dose.
            $phase = 'travel';
            $node = $journey['target_node_id'];
            $next = min($next,$journey['arrives_at']);
        } else {
            $state = (new AutomationWork($db))->reviewEmployment($user,$state);
            // A visit between worker runs ends the former offline interval, even if the player already left again.
            if ($seen >= (int)$state['tick_at'] && $seen+$rules['absence_seconds'] >= $until) $until=0;
            $stock = AutomationElixir::count($db,$user);
            // A dose granted on a later visit cannot retroactively extend an expired shift.
            // Settle the prior shift at its own rate before using the newly delivered dose.
            if ($until > 0 && $until <= $now && (int)($resident['elixir_supplied_at'] ?? 0) > $until) $stock = 0;
            $op = null;
            $foodTask = null;
            $units = 0;
            $divisor = $rules['labor_divisor'] * ($until ? 1 : 2);
            $renew = $until > 0 && $until <= $now && $now - $until < self::PERIOD && $stock > 0;
            if ($state['step_id'] && $seen < (int)$state['tick_at']) {
                $from = (int)$state['tick_at'];
                [, $lastBoundary] = $this->schedule($rules,$world,$from);
                $end = min($now, $lastBoundary, $from + 300);
                $units = max(0, $end - $from) + (int)$state['carry'];
                if ($until && $until <= $end && !$renew) {
                    // Express the interval in base-rate seconds. Only the part covered by the dose counts twice.
                    $units += max(0, $until - $from) + (int)$state['carry'];
                    $divisor = 2 * $rules['labor_divisor'];
                }
                if ($units >= $divisor) {
                    $op = self::operation($db,$user,(int)$state['target_id']);
                    (new AutomationWork($db))->settle($user,$state,intdiv($units,$divisor),$op);
                    $op = null;
                }
            }
            if ($renew) {
                $op ??= self::operation($db,$user); AutomationElixir::move($db,$user,-1,$op);
                self::log($db,$world,$user,'dose',null,$until);
                $until += $rules['dose_seconds']; $stock--;
            }
            if ($until <= $now) $until = 0;
            [$schedule,$boundary] = $this->schedule($rules,$world,$now);
            $supply = $schedule === 'shift' && $member['username'] !== 'bot' ? $this->dailySupplies($user,(int)$member['starter_site_id']) : null;
            if ($schedule==='shift' && $resident && empty($state['step_id']) && empty($state['job_node']) && empty($state['hire_id'])
                && NpcFirstRoot::needed($db,$user,$world)) {
                $supply=$this->dailySupplies($user,(int)$resident['site_node_id'],true);
            }
            if ($supply) {
                [$phase,$facts] = $supply;
                $node = (int)$member['starter_site_id'];
                $next = min($next,$boundary,$facts['arrives_at'] ?? PHP_INT_MAX,$until ?: PHP_INT_MAX);
            } else {
                $next = min($next,$boundary);
                $op ??= self::operation($db,$user);
                $food = WorldFood::state($db,$user);
                $production = $resident ? new NpcProductionStock($db,$resident) : null;
                $foodTask = $this->needs($user,$member,$food,$schedule,$op,$production);
                if (!$foodTask && $schedule === 'shift' && !$food['can_eat'] && in_array($state['phase'], ['harvest','fetch_harvest','make_seeds','food_travel'], true))
                    $foodTask = (new AutomationFood($db,$user,$op,$production))->plan((int)$member['starter_site_id'],$food);
                if ($foodTask) {
                    [$phase,$node] = $foodTask;
                    if ($phase === 'fetch_harvest' && isset($foodTask[3])) $facts['kitchen_input']=$foodTask[3];
                    if (isset($foodTask[2])) $next = min($next,$foodTask[2]);
                }
                else {
                    $free = $schedule === 'shift' && empty($state['step_id']) && empty($state['job_node']) && empty($state['hire_id']);
                    $cleanup = $free ? (new GroundCleanup($db))->step($user,(int)$member['starter_site_id'],$op,$member['username'] === 'bot',$seen) : null;
                    $delivery = !$cleanup && $free && $member['username'] !== 'bot' && $until>$now
                        ? (new CanteenTransport($db))->step($user,(int)$member['starter_site_id'],$state,$seen,$op,min($boundary,$until)) : null;
                    $choice = $cleanup ?? $delivery ?? $this->chooseWork($user,(int)$member['starter_site_id'],$state,$op,$production);
                    [$phase,$node,$step] = $choice;
                    if ($phase==='deliver_crop') $facts=$delivery[5];
                    if ($phase==='travel' && isset($choice[4])) $facts['work']=$choice[4];
                    if (in_array($phase,self::WITHOUT_TASK,true) && !$food['can_eat']) {
                        $foodTask = (new AutomationFood($db,$user,$op,$production))->plan((int)$member['starter_site_id'],$food);
                        if ($foodTask) {
                            [$phase,$node] = $foodTask;
                            if (isset($foodTask[2])) $next = min($next,$foodTask[2]);
                        }
                    }
                    $site = (int)$member['starter_site_id'];
                    if ($phase === 'idle' && !$step && !$resident && $until > $now && TerritoryPilot::enabled($user,$site)
                        && TerritoryIntent::ready($state,$food,$schedule,WorldFood::hungry($db,$user))) {
                        $recent = (new Query())->from('world_automation_log')->where($key+['kind'=>['yard_wait','yard_buy','yard_explore','yard_place']])
                            ->andWhere(['>','created_at',$now-300])->exists($db);
                        $failures = (new Query())->from('world_automation_log')->where($key+['kind'=>'yard_wait'])
                            ->andWhere(['>','created_at',$now-86400])->count('*',$db);
                        if (!$recent && $failures < 3 && ($result = (new TerritoryPilot($db))->tick($user,$site,$flags,$now))) {
                            $phase = $result;
                            $node = $site;
                            $facts['reason'] = $result;
                        }
                    }
                    if ($step && (int)$state['step_id'] === $step && $phase === $state['phase'])
                        $carry = $units % $divisor;
                }
                if (!$until && $stock > 0 && (in_array($phase,self::FOOD_ACTIONS,true) || in_array($phase,['food_travel','travel','eating','tool_repaired','furnishing','chest','repair','build','source'],true))) {
                    AutomationElixir::move($db,$user,-1,$op); $until=$now+$rules['dose_seconds'];
                    self::log($db,$world,$user,'dose',null);
                }
                if ($divisor !== $rules['labor_divisor'] * ($until ? 1 : 2)) $carry = 0;
                if (in_array($phase,['travel','food_travel'],true)) {
                    $arrival = (new WorldPresence($db))->current($user)['journey']['arrives_at'] ?? null;
                    if ($arrival) $next = min($next,$arrival);
                }
                if ($until) $next=min($next,$until);
            }
            if (in_array($phase,self::WITHOUT_TASK,true)) {
                $reasons = in_array($phase,['waiting_food','waiting_materials','missing_tool','blocked'],true) ? [$phase] : [];
                if ($phase === 'blocked' && isset($choice[3])) $reasons = [$choice[3]];
                $sleep = $schedule === 'rest';
                $lodging = $this->home($member, $sleep);
                if ($phase === 'crop_growing' && $lodging && $this->waitForCrop($user,$lodging,$node,$foodTask[2])) {
                    $facts['ready_at'] = $foodTask[2];
                } elseif ($lodging) {
                    $node = $lodging;
                    try {
                        $home = $this->move($user,$node);
                    } catch (GameError $error) {
                        if ($error->reason !== 'WALK_UNEXPLORED') throw $error;
                        $home = null;
                    }
                    if (!$home) {
                        $reasons[] = 'blocked';
                        $node = null;
                    } elseif (isset($home['journey']['arrives_at'])) {
                        $node = $home['journey']['target_node_id'];
                        $facts['home_eta'] = (int)$home['journey']['arrives_at'];
                        $next = min($next,$facts['home_eta']);
                        if ($phase === 'rest') $phase = 'travel';
                    } else {
                        $facts['reason'] = 'at_lodging';
                        (new PublicInn($db))->checkIn($user, $node);
                    }
                } elseif ($sleep) {
                    $reasons[] = 'no_lodging';
                } elseif ($site = $this->daytimeExit($member)) {
                    $node = $site;
                    $arrival = $this->move($user,$site)['journey']['arrives_at'] ?? null;
                    if ($arrival) $next = min($next,$arrival);
                }
                if ($phase==='blocked' && isset($choice[3])) $facts['reason']=$choice[3];
                if ($phase==='blocked' && empty($state['job_node']) && $state['phase']==='blocked'
                    && !isset($facts['home_eta']) && !isset($arrival)) {
                    // Vacancies can wake this actor early. Never delay a shift boundary or a journey.
                    $delay = min(180, max(self::PERIOD,(int)$state['due_at']-(int)$state['tick_at'])*2);
                    if ($next===$now+self::PERIOD) $next=min($now+$delay,$boundary,$until ?: PHP_INT_MAX);
                }
                if ($reasons) $this->assistance($world,$member,$seen,implode('+',array_unique($reasons)),$node,$op);
                elseif ($phase === 'idle') $this->assistance($world,$member,$seen,null,$node,$op);
            } elseif (!in_array($phase,['travel','food_travel','supply_travel'],true)) $this->assistance($world,$member,$seen,null,$node,$op);
        }
        $changed = $state['phase'] !== $phase || (int)$state['target_id'] !== (int)$node || (int)$state['step_id'] !== (int)$step;
        if ($changed || isset($facts['work']) || str_starts_with($phase,'yard_') || in_array($phase,self::FOOD_ACTIONS,true) || in_array($phase,['gather','eating','tool_repaired','chest','furnishing'],true)) {
            self::log($db,$world,$user,$phase,$node,null,$facts);
            if (in_array($phase,self::CHRONICLE_ACTIONS,true) || ($phase === 'rest' && ($facts['reason'] ?? '') === 'at_lodging')) {
                $place = $node ?: (new WorldPresence($db))->current($user)['node_id'] ?: (int)$member['starter_site_id'];
                if ($place) WorldActivity::characterAction($db,$op ?? self::operation($db,$user,$place),$user,$place,$phase);
            }
        }
        $db->createCommand()->update('world_automation',['phase'=>$phase,'target_id'=>$node,'until_at'=>$until,'carry'=>$carry,'step_id'=>$step,'tick_at'=>$now,'due_at'=>max($now+1,$next)],$key)->execute();
    }
}
