<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\WorldTime;
use common\modules\world\modules\economy\models\domain\FinanceReadSnapshot;
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\{Connection,Query};

/** Bounded personal shelf at the public kitchen. A serving exists in this ledger only,
 * never as a second fungible inventory item. All mutations run in Command::run. */
final class WorldPantry
{
    public const CODE='dry-carrot';
    private const STOCK='world_pantry_portion';
    private const JOB='world_pantry_job';
    private int $game;
    private int $world;

    public function __construct(private Connection $db, private int $user, private int $node)
    {
        $this->world=EconomyRuntime::world($db);
        $this->game=WorldTime::gameAt($db,time());
    }

    public static function installed(Connection $db): bool
    {
        return $db->getTableSchema(self::STOCK) && $db->getTableSchema(self::JOB)
            && $db->getTableSchema('world_paid_root_unit') && $db->getTableSchema('world_pantry_input');
    }

    private function job(): ?array
    {
        return (new Query())->from(self::JOB)->where(['world_id'=>$this->world,'active_user'=>$this->user,
            'node_id'=>$this->node,'state'=>'pending'])->one($this->db) ?: null;
    }

    private function stock(?int $owner): Query
    {
        $q=(new Query())->from(self::STOCK)->where(['world_id'=>$this->world,'node_id'=>$this->node,'state'=>'stored'])
            ->andWhere(['>','expires',$this->game])->orderBy(['expires'=>SORT_ASC,'id'=>SORT_ASC]);
        return $owner ? $q->andWhere(['owner_id'=>$owner]) : $q;
    }

    private function capacity(): int
    {
        $actor=(new Query())->select('id')->from('game_actor')->where(['user_id'=>$this->user,'kind'=>'player'])->scalar($this->db);
        $home=$actor ? (new LodgingAssignments($this->db))->current((int)$actor) : null;
        if (!$home || !NodeAvailability::activePath($this->db,$home['node_id'])) return 36;
        if ($home['kind']==='house') return FurnishingPlacement::hasBed($this->db,$home['node_id']) ? 44 : 36;
        $shelter=(new Query())->from(['l'=>'world_lodging_interval'])
            ->innerJoin(['d'=>'world_shelter_deployment'],'d.id=l.active_deployment_id')
            ->innerJoin(['u'=>'craft_equipment_instance'],'u.id=d.active_instance_id')
            ->innerJoin(['p'=>'world_shelter_protection'],'p.active_deployment_id=d.id')
            ->where(['l.id'=>$home['interval_id'],'u.status'=>'active'])->andWhere(['>','u.durability',0])
            ->andWhere(['>','p.protected_until',time()])->exists($this->db);
        return $shelter ? 44 : 36;
    }

    private function spaces(int $capacity, bool $includeBooking=true): array
    {
        $slots=(new Query())->select('slot')->from(self::STOCK)->where(['world_id'=>$this->world,
            'owner_id'=>$this->user])->andWhere(['or',['state'=>'shipping'],
            ['and',['state'=>'stored'],['>','expires',$this->game]]])->column($this->db);
        if ($includeBooking && DistrictFreight::installed($this->db)) {
            $reserved=(new Query())->select('slot')->from('world_pantry_fare')->where(['active_buyer'=>$this->user])->scalar($this->db);
            if ($reserved) $slots[]=(int)$reserved;
        }
        return array_slice(array_values(array_diff(range(1,$capacity),$slots)),0,max(0,$capacity-count($slots)));
    }

    public function freeSlots(bool $includeBooking=true): array
    {
        return $this->spaces($this->capacity(),$includeBooking);
    }

    public function clearExpired(): void
    {
        $this->expire();
    }

    public function token(array $row): string
    {
        return hash('sha256',implode('|',[$row['id'],$row['owner_id'],$row['offer_op'],$row['expires'],$row['cost']]));
    }

    private function offer(?int $id=null): ?array
    {
        $q=$this->stock(null)->andWhere(['<>','owner_id',$this->user])->andWhere(['not',['offer_op'=>null]]);
        if ($id) $q->andWhere(['id'=>$id]);
        return $q->one($this->db) ?: null;
    }

    private function view(array $row): array
    {
        return ['token'=>$this->token($row),'price'=>Money::parse((string)$row['cost'])->decimal(),
            'expires_at'=>WorldTime::realAt($this->db,(int)$row['expires'])];
    }

    public function menu(string $meal): array
    {
        $read=function () use ($meal) {
            $job=$this->job();
            $capacity=$this->capacity();
            $space=count($this->spaces($capacity));
            $stock=$this->stock($this->user)->all($this->db);
            $first=$stock[0]??null;
            $offer=$this->offer();
            $dry=$job ? null : (new PantryDrying($this->db,$this->world,$this->user))->quote($space,$meal);
            $cargo=$dry ? (new DryingCargo($this->db,$this->world,$this->user,$this->node))->view($dry) : null;
            return ['cargo'=>$cargo,'count'=>count($stock),'capacity'=>$capacity,'space'=>$space,
                'reserve'=>(new CommunityPantry($this->db,$this->user,$this->node))->menu(),
                'first'=>$first ? $this->view($first)+['listed'=>!!$first['offer_op'],'resell'=>!$first['sale_op']] : null,
                'offer'=>$offer ? $this->view($offer) : null,
                'dry'=>$dry ? array_intersect_key($dry,array_flip(['roots','problem','terms','price'])) : null,
                'job'=>$job ? ['intent'=>$job['intent'],'token'=>$job['operation'],'price'=>Money::parse((string)$job['price'])->decimal(),
                    'ready_at'=>WorldTime::realAt($this->db,(int)$job['due'])] : null];
        };
        return $this->db->getTransaction() ? $read() : (new FinanceReadSnapshot($this->db))->run($read);
    }

    /** Validate command shape before computing the fingerprint. No owner or price from the caller. */
    public static function input(array $input, int $node): array
    {
        $act=$input['action']??'';
        $token=$input['token']??'';
        $keep=$input['keep']??null;
        if (array_diff(array_keys($input),['code','kitchen_node_id','token','action','keep','request_key'])
            || !in_array($act,['dry','carry','buy','finish','cancel','list','withdraw','eat','deliver','serve','aid_join','aid_leave',...DistrictFreight::ACTIONS],true)
            || !is_string($token) || !preg_match(in_array($act,['finish','cancel'],true) ? '/^[a-f0-9]{32}$/D' : '/^[a-f0-9]{64}$/D',$token)
            || ($act==='list' ? !in_array($keep,[1,2,3],true) : $keep!==null)) {
            throw new GameError('PANTRY_INPUT','Обновите условия в столовой.',422);
        }
        return ['code'=>self::CODE,'kitchen_node_id'=>$node,'action'=>$act,'token'=>$token,'keep'=>$keep];
    }

    private function check(bool $ok): void
    {
        if (!$ok) throw new GameError('PANTRY_CHANGED','Условия изменились. Проверьте запас, место и цену заново.',409);
    }

    private function update(array $row, array $fields): void
    {
        $this->check($this->db->createCommand()->update(self::STOCK,$fields,['id'=>$row['id'],
            'owner_id'=>$row['owner_id'],'state'=>'stored','offer_op'=>$row['offer_op']])->execute()===1);
    }

    private function expire(): void
    {
        $this->db->createCommand()->update(self::STOCK,['slot'=>null,'state'=>'expired','offer_op'=>null,'keep'=>null],
            ['and',['world_id'=>$this->world,'owner_id'=>$this->user,'state'=>'stored'],['<=','expires',$this->game]])->execute();
    }

    /** Also used by the existing food planner inside its travel savepoint. */
    public function consume(string $token, string $op, bool $delivered=false): array
    {
        if (!$this->db->getTransaction()) throw new \LogicException('A meal needs a transaction.');
        $first=$this->stock($this->user)->one($this->db);
        $this->check($first && hash_equals($this->token($first),$token));
        $this->update($first,['slot'=>null,'state'=>'eaten','offer_op'=>null,'keep'=>null,'used_op'=>$op]);
        if ($delivered) $this->check(DistrictFreight::delivered($this->db,$first));
        return WorldFood::dryMeal($this->db,$this->user,$this->node,$op,$delivered);
    }

    public function run(array $input, string $op): array
    {
        $db=$this->db;
        if (!$db->getTransaction() || !self::installed($db)) throw new GameError('PANTRY_CLOSED','Кладовая пока недоступна.',409);
        $act=$input['action'];
        $token=$input['token'];
        if ($act==='aid_join' || $act==='aid_leave') {
            return DistrictAid::decide($db,$this->user,$this->node,$act==='aid_join',$token,$op);
        }
        if (in_array($act,DistrictFreight::ACTIONS,true)) {
            return (new DistrictFreight($db,$this->world,$this->user,$this->node))->run($act,$token,$op);
        }
        $job=$this->job();
        $result=['pantry_action'=>$act,'token'=>$token]+WorldChanges::affected([$this->node]);
        $cargo=new DryingCargo($db,$this->world,$this->user,$this->node);
        if ($act==='cancel' && !$job) {
            $cargo->release($token,$op,'cancelled');
            return $result;
        }
        if ($act==='cancel') {
            $this->check($job && $job['operation']===$token);
            $this->close($job,$op,'cancelled');
            return $result;
        }
        $catalog=NpcCanteen::catalog($db,$this->node);
        $presence=new WorldPresence($db);
        $this->check($catalog && $presence->timed());
        if ($act==='carry') {
            $this->check(!$job);
            $plan=(new PantryDrying($db,$this->world,$this->user))->quote(count($this->spaces($this->capacity())),$catalog['unit_price']);
            return $result+$cargo->depart($plan,$token,$op);
        }
        if (in_array($act,['buy','deliver'],true)) $this->check(!$cargo->reserved());
        $presence->requireAt($this->user,$this->node);
        $where=$presence->current($this->user);
        $this->check(empty($where['journey']));
        $this->expire();
        if ($act==='deliver' || $act==='serve') {
            $this->check(!$job);
            return $result+(new CommunityPantry($db,$this->user,$this->node))->run($act,$token,$op);
        }
        if ($act==='eat') return $result+$this->consume($token,$op);
        if (in_array($act,['list','withdraw'],true)) {
            $first=$this->stock($this->user)->one($db);
            $this->check($first && $this->token($first)===$token && !$first['sale_op']);
            if ($act==='list') {
                $this->check(!$first['offer_op'] && (int)$this->stock($this->user)->count('*',$db)>$input['keep']);
                $this->update($first,['offer_op'=>$op,'keep'=>$input['keep']]);
            } else {
                $this->check(!!$first['offer_op']);
                $this->update($first,['offer_op'=>null,'keep'=>null]);
            }
            return $result;
        }
        if ($presence->working($this->user,time())) throw new GameError('PANTRY_BUSY','Сначала завершите текущую работу.',409);
        if ($act==='finish') {
            $this->check($job && $token===$job['operation'] && (int)$job['presence_revision']===$where['revision']);
            if ($this->game<(int)$job['due']) throw new GameError('PANTRY_WAIT','Работа ещё не закончена.',409);
            $act=$job['intent'];
        } else {
            $this->check(!$job);
        }
        $slots=$this->spaces($this->capacity());
        $drying=new PantryDrying($db,$this->world,$this->user);
        $offer=null;
        if ($act==='dry') {
            $quote=$drying->quote(count($slots),$catalog['unit_price']);
            $this->check(isset($quote['terms']));
            $terms=$quote['terms'];
            $price=$quote['price'];
        } else {
            $offer=$this->offer($job ? (int)$job['portion_id'] : null);
            $this->check($offer && $slots && $offer['offer_op'] && !$offer['sale_op']
                && (int)$this->stock((int)$offer['owner_id'])->count('*',$db)>(int)$offer['keep']);
            $terms=$this->token($offer);
            $price=Money::parse((string)$offer['cost'])->decimal();
            $cash=(new Query())->select('credit')->from('persone')->where(['user_id'=>$this->user])->scalar($db);
            if (Money::parse((string)($cash ?: '0'))->compare(Money::parse($price))<0) {
                throw new GameError('INSUFFICIENT_CREDIT','Недостаточно средств на порцию.',409);
            }
        }
        if (!$job) {
            if ($act==='dry' && $cargo->reserved()) $cargo->confirm($quote,$token,$op);
            else $this->check(hash_equals($terms,$token));
            // One work unit is one game minute at the kitchen. No new claim on goods or cash.
            $db->createCommand()->insert(self::JOB,['world_id'=>$this->world,'node_id'=>$this->node,
                'user_id'=>$this->user,'active_user'=>$this->user,'operation'=>$op,'intent'=>$act,'state'=>'pending',
                'terms'=>$terms,'price'=>$price,'started'=>$this->game,'due'=>$this->game+($act==='dry'?180:120),
                'presence_revision'=>$where['revision'],'portion_id'=>$offer['id']??null,
                'allowance'=>0,'last_income'=>0,'carry'=>0])->execute();
            return $result+['intent'=>$act,'price'=>$price];
        }
        $this->check($job['terms']===$terms && Money::parse((string)$job['price'])->decimal()===$price);
        if ($act==='dry') {
            $drying->spend($quote,$op);
            $allocation=DryingPlan::allocation($this->game,Money::parse($price));
            foreach ($allocation['unit_costs_cr'] as $i=>$unit) {
                $db->createCommand()->insert(self::STOCK,['world_id'=>$this->world,'node_id'=>$this->node,
                    'owner_id'=>$this->user,'slot'=>$slots[$i],'receipt'=>$op,'ordinal'=>$i,'cost'=>$unit,
                    'made'=>$this->game,'expires'=>$allocation['expires_game_at'],'state'=>'stored'])->execute();
            }
            $this->close($job,$op,'done',$quote['funding']);
            return $result+['intent'=>$act,'quantity'=>4,'cost_cr'=>$price,'changed_storage_ids'=>[$quote['id']]];
        }
        $seller=(int)$offer['owner_id'];
        $this->check((new Query())->from('user')->where(['id'=>$seller])->andWhere(['or',['blocked_at'=>null],['blocked_at'=>0]])->exists($db));
        (new MarketSettlement($db))->pay($this->user,$seller,Money::parse($price),$op,'pantry','Сухая порция','crop_purchase');
        $this->update($offer,['slot'=>$slots[0],'owner_id'=>$this->user,'sale_op'=>$op,'offer_op'=>null,'keep'=>null]);
        $this->close($job,$op,'done');
        return $result+['intent'=>$act,'quantity'=>1,'paid_cr'=>$price];
    }

    private function close(array $job, string $op, string $state, array $fields=[]): void
    {
        $this->check($this->db->createCommand()->update(self::JOB,$fields+
            ['finish_op'=>$op,'state'=>$state,'active_user'=>null],['id'=>$job['id'],'active_user'=>$this->user])->execute()===1);
    }
}
