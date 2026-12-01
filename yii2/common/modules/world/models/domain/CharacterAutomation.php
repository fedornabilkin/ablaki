<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Node,WorldTime};
use common\modules\world\support\{GameError,JobQueue,Locks};
use common\services\user\UserActivity;
use yii\db\{Connection,Expression,Query};
use yii\web\HttpException;

/** Offline decisions are made in an owner-scoped queue transaction. Read APIs never advance the clock. */
final class CharacterAutomation
{
    private const PERIOD = 30;
    public const JOB = 'world.automation.tick';
    // An event type acquires a scope, predicate and priority when its handler is implemented.
    public const EVENT_RULES = ['fire'=>null,'flood'=>null,'conversation'=>null,'caravan'=>null,'festival'=>null];

    public function __construct(private Connection $db) {}

    private function members(int $world): Query
    {
        $query = (new Query())->from(['m'=>'world_membership'])->innerJoin(['u'=>'user'],'u.id=m.user_id')
            ->innerJoin(['a'=>'game_actor'],'a.user_id=m.user_id')->where(['m.world_id'=>$world,'a.kind'=>'player']);
        if (isset($this->db->getTableSchema('user')->columns['blocked_at'])) $query->andWhere(['u.blocked_at'=>null]);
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
            $stock = AutomationElixir::stock()->select('i.user_id');
            $rows = $this->members($world)->select('m.user_id')->leftJoin(['s'=>'world_automation'],'s.world_id=m.world_id AND s.user_id=m.user_id')
                ->andWhere(['or',['m.user_id'=>$stock],['>','s.until_at',0],['not',['s.job_node'=>null]]])
                ->andWhere(['or',['s.due_at'=>null],['<=','s.due_at',time()]])
                ->andWhere(['or',['u.latest_activity'=>null],['<=','u.latest_activity',UserActivity::date(time()-$rules['absence_seconds'])],
                    ['and',['>','s.until_at',0],['<>','s.phase','manual']]])
                ->orderBy(new Expression('COALESCE(s.due_at, 0), m.id'))->limit(100)->column($db);
            $queue = new JobQueue($db);
            foreach ($rows as $user) $queue->enqueue(self::JOB,$world.':'.$user.':'.intdiv(time(),self::PERIOD),['world'=>$world,'user'=>(int)$user],(int)$user);
        });
    }

    public static function operation(Connection $db,int $user,?int $node=null): string
    {
        $id = bin2hex(random_bytes(16));
        $db->createCommand()->insert('game_operation',['id'=>$id,'user_id'=>$user,'type'=>'world.automation.step','created_at'=>time()]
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
        return ['enabled'=>true,'doses'=>AutomationElixir::count($db,$user),'dose_seconds'=>$rules['dose_seconds'],'until_at'=>(int)($state['until_at'] ?? 0),
            'phase'=>$state['phase'] ?? 'idle','job_node'=>isset($state['job_node'])?(int)$state['job_node']:null,'diary'=>array_map(static fn($e)=>[
                'kind'=>$e['kind'],'facts'=>isset($e['facts_json']) ? json_decode($e['facts_json'],true) : null,'created_at'=>(int)$e['created_at'],'node_id'=>$e['node_id']===null?null:(int)$e['node_id']],$entries),'server_time'=>time()];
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
        return $presence->visit($user,$node,$current['revision'],false,true)['current'];
    }

    /** Validate the same work rules before walking, but commit local effects only on arrival. */
    private function chooseWork(int $user, int $site, array $state, string $op): array
    {
        $presence = new WorldPresence($this->db);
        $current = $presence->current($user);
        if (!empty($current['journey'])) {
            return ['travel',$current['journey']['target_node_id'],null];
        }
        $trial = $this->db->beginTransaction();
        $level = $trial->level;
        try {
            [$phase,$node,$step] = (new AutomationWork($this->db))->choose($user,$site,$state,$op);
            if ($node && in_array($phase,['source','build','repair','furnishing','chest','tool_repaired'],true)) {
                $place = Node::findOne($node);
                $location = $place && $place->status === 'constructing' ? (int)$place->parent_id : $node;
                if ($presence->timed() && $current['position'] && $current['node_id'] !== $location) {
                    $trial->rollBack();
                    $this->move($user,$location);
                    return ['travel',$location,null];
                }
                $this->move($user,$location);
            }
            $trial->commit();
            return [$phase,$node,$step];
        } catch (\Throwable $error) {
            if ($trial->level === $level) $trial->rollBack();
            throw $error;
        }
    }

    private function needs(int $user,array $member,array $state,string $schedule,string $op): ?array
    {
        $db = $this->db;
        if ($schedule === 'rest') return ['rest',$this->home($member)];
        $food = WorldFood::state($db,$user);
        $hungry = WorldFood::hungry($db,$user) || $food['hp'] < 60;
        $hasLunched = $food['last_food_at'] && (WorldFood::mealWindow($food['last_food_at'],$db)['current']['starts_at'] ?? 0) === (WorldFood::mealWindow(time(),$db)['current']['starts_at'] ?? -1);
        if ($hungry || ($schedule === 'lunch' && !$hasLunched)) {
            foreach ($food['foods'] as $portion) if ($portion['can_eat']) {
                try {
                    $db->transaction(fn()=>WorldFood::consume($db,$user,$portion['code'],$food['revision'],$op));
                    return ['eating',null];
                } catch (GameError|HttpException $ignored) { /* Another available, unreserved portion may be edible. */ }
            }
            if ($hungry) return ['waiting_food',null];
        }
        return $schedule === 'lunch' ? ['lunch',null] : null;
    }

    private function home(array $member): ?int
    {
        $lodging = (new LodgingAssignments($this->db))->current((int)$member['actor']);
        $id = $lodging['node_id'] ?? null;
        return $id && NodeAvailability::activePath($this->db,$id) && Node::visibleTo((int)$member['user_id'])->andWhere(['id'=>$id])->exists() ? $id : null;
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
        if ($state['due_at'] > $now) return;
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
            // Settle the prior shift and its return home first. The next tick sees the new dose.
            if ($until > 0 && $until <= $now && (int)($resident['elixir_supplied_at'] ?? 0) > $until) $stock = 0;
            $op = null;
            $units = 0;
            if ($until && $state['step_id'] && $seen < (int)$state['tick_at']) {
                [, $lastBoundary] = $this->schedule($rules,$world,(int)$state['tick_at']);
                $end = min($now,$until,$lastBoundary);
                $elapsed = max(0,min(300,$end - (int)$state['tick_at']));
                $units = $elapsed + (int)$state['carry'];
                if ($units >= $rules['labor_divisor']) {
                    $op = self::operation($db,$user,(int)$state['target_id']);
                    (new AutomationWork($db))->settle($user,$state,intdiv($units,$rules['labor_divisor']),$op);
                    $op = null;
                }
            }
            while ($until && $until <= $now && $stock > 0) {
                $op ??= self::operation($db,$user); AutomationElixir::move($db,$user,-1,$op);
                self::log($db,$world,$user,'dose',null,$until);
                $until += $rules['dose_seconds']; $stock--;
            }
            if ($until <= $now && !$stock) {
                $phase = 'no_elixir';
                if ($until) {
                    $node = $this->home($member);
                    if ($node) {
                        $home = $this->move($user, $node);
                        if (isset($home['journey']['arrives_at'])) $facts = ['home_eta' => (int)$home['journey']['arrives_at']];
                        elseif ($home['node_id'] === $node) $facts = ['reason' => 'at_lodging'];
                    }
                } elseif ($state['phase'] === $phase) $node = $state['target_id'] === null ? null : (int)$state['target_id'];
                $until = 0;
                $next = $now+($state['job_node'] ? 300 : self::PERIOD);
            } else {
                [$schedule,$boundary] = $this->schedule($rules,$world,$now);
                $next = min($next,$boundary);
                $op ??= self::operation($db,$user);
                $need = $this->needs($user,$member,$state,$schedule,$op);
                if ($need) [$phase,$node] = $need;
                else {
                    [$phase,$node,$step] = $this->chooseWork($user,(int)$member['starter_site_id'],$state,$op);
                    if ($step && (int)$state['step_id'] === $step && $phase === $state['phase'])
                        $carry = $units % $rules['labor_divisor'];
                }
                if (!$until && in_array($phase,['travel','eating','tool_repaired','furnishing','chest','repair','build','source'],true)) {
                    AutomationElixir::move($db,$user,-1,$op); $until=$now+$rules['dose_seconds'];
                    self::log($db,$world,$user,'dose',null);
                }
                if ($until && $node && $phase === 'rest' && !empty($this->move($user,$node)['journey'])) $phase = 'travel';
                if ($phase === 'travel') {
                    $arrival = (new WorldPresence($db))->current($user)['journey']['arrives_at'] ?? null;
                    if ($arrival) $next = min($next,$arrival);
                }
                if ($until) $next=min($next,$until);
            }
        }
        if (in_array($phase,['eating','tool_repaired','chest','furnishing'],true) || $state['phase'] !== $phase || (int)$state['target_id'] !== (int)$node) self::log($db,$world,$user,$phase,$node,null,$facts);
        $db->createCommand()->update('world_automation',['phase'=>$phase,'target_id'=>$node,'until_at'=>$until,'carry'=>$carry,'step_id'=>$step,'tick_at'=>$now,'due_at'=>max($now+1,$next)],$key)->execute();
    }
}
