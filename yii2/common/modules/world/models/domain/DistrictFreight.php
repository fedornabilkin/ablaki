<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\WorldTime;
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\{GameError,JobQueue};
use common\services\user\CreditLedger;
use yii\db\{Connection,Query};

/** Voluntary carriage from the public pantry to an existing kitchen in another settlement.
 * All quotes are read only. Requests run inside the pantry command's registry transaction. */
final class DistrictFreight
{
    public const ACTIONS=['dispatch','book','haul','recall','unpack'];
    public const TRIP='world_pantry_trip';
    public const FARE='world_pantry_fare';
    public const FOOD='world_pantry_portion';
    private DistrictRoute $routes;
    private WorldPresence $presence;
    private WorldPantry $shelf;

    public function __construct(private Connection $db,private int $world,private int $user,private int $node)
    {
        $this->routes=new DistrictRoute($db,$world);
        $this->presence=new WorldPresence($db);
        $this->shelf=new WorldPantry($db,$user,$node);
    }

    public static function installed(Connection $db): bool
    {
        return isset($db->getTableSchema('user')->columns['blocked_at'])
            && $db->getTableSchema(self::TRIP) && $db->getTableSchema(self::FARE) && WorldPantry::installed($db);
    }

    public static function delivered(Connection $db,array $food): bool
    {
        return !empty($food['sale_op']) && self::installed($db) && (new Query())->from(self::FARE)->where([
            'portion'=>$food['id'],'buyer'=>$food['owner_id'],'operation'=>$food['sale_op'],'state'=>'paid'])->exists($db);
    }

    private function check(bool $ok): void
    {
        if (!$ok) throw new GameError('FREIGHT_CHANGED','Рейс, доступность порции или цена изменились. Обновите условия.',409);
    }

    private function active(): ?array
    {
        $mine=(new Query())->select('trip_id')->from(self::FARE)->where(['active_buyer'=>$this->user]);
        $query=(new Query())->from(self::TRIP)->where(['world_id'=>$this->world,'closed_at'=>null]);
        $own=(clone $query)->andWhere(['or',['active_carrier'=>$this->user],['id'=>$mine]])->one($this->db);
        if ($own) return $own;
        return $query->andWhere(['active_destination'=>$this->node])->one($this->db) ?: null;
    }

    private function offers(int $source,int $through,array $exclude): ?array
    {
        $stock=(new Query())->from(self::FOOD)->where(['world_id'=>$this->world,'state'=>'stored','node_id'=>$source])
            ->andWhere(['>','expires',$through]);
        $offers=(clone $stock)->andWhere(['not in','owner_id',$exclude])->andWhere(['sale_op'=>null])
            ->andWhere(['not',['offer_op'=>null]])->andWhere(['between','keep',1,3])->andWhere(['>','cost',0])
            ->andWhere(['owner_id'=>(new Query())->select('id')->from('user')->where(['or',['blocked_at'=>null],['blocked_at'=>0]])])
            ->orderBy(['expires'=>SORT_ASC,'id'=>SORT_ASC])->limit(16)->all($this->db);
        if (!$offers) return null;
        $counts=$stock->select(['owner_id','total'=>'COUNT(*)'])->andWhere(['owner_id'=>array_column($offers,'owner_id')])
            ->groupBy('owner_id')->indexBy('owner_id')->all($this->db);
        foreach ($offers as $r) if ((int)$counts[$r['owner_id']]['total']>(int)$r['keep']) return $r;
        return null;
    }

    private function key(string $action,array $terms): string
    {
        return hash('sha256',json_encode([$action,$this->world,$this->user,$this->node,$terms],JSON_THROW_ON_ERROR));
    }

    private function here(array $where,int $node): bool
    {
        return $where['node_id']===$node && !$where['journey'] && empty($where['cell']);
    }

    private function quote(?array $trip,?array &$payload): ?array
    {
        $now=time();
        $where=$this->presence->current($this->user);
        if (!$trip) {
            $origin=(int)($where['node_id']??0);
            if (!$origin || $origin===$this->node || !$this->here($where,$origin)
                || !$this->offers($origin,WorldTime::gameAt($this->db,$now),[$this->user])
                || $this->presence->working($this->user,$now)) return null;
            $plan=$this->routes->plan($origin,$this->node,$this->user);
            if (!$plan || !$this->offers($origin,WorldTime::gameAt($this->db,$now+900+$plan['seconds']),[$this->user])) return null;
            $payload=$plan+['revision'=>$where['revision'],'origin'=>$origin,'destination'=>$this->node];
            return ['state'=>'offer','fee'=>$plan['fee'],'seconds'=>$plan['seconds'],'distance_mm'=>$plan['distance_mm'],
                'dispatch'=>$this->key('dispatch',$payload)];
        }

        $origin=(int)$trip['origin'];
        $dest=(int)$trip['destination'];
        $carrier=(int)$trip['carrier'];
        $fares=FreightReceipt::tickets($this->db,(int)$trip['id']);
        $mine=array_values(array_filter($fares,fn($r)=>(int)$r['buyer']===$this->user))[0]??null;
        $own=$carrier===$this->user;
        $waiting=$trip['state']==='loading';
        if (!$own && !$mine && (!$waiting || $this->node!==$dest || count($fares)>=2 || !$this->here($where,$dest))) return null;
        $refs=[$trip['operation'],$trip['state'],array_column($fares,'operation')];
        $info=['state'=>$trip['state'],'fee'=>Money::parse((string)$trip['fee'])->decimal(),
            'quantity'=>count($fares),'seconds'=>(int)$trip['seconds'],'distance_mm'=>(int)$trip['distance_mm'],
            'until'=>$waiting ? (int)$trip['deadline'] : (int)$trip['arrives'],'role'=>$own ? 'carrier' : 'buyer'];
        if ($mine) $info+=['held'=>FreightReceipt::held($mine)->decimal()];
        if ($own || $mine) {
            if ($waiting) $info['recall']=$this->key('recall',$refs);
            if (!$waiting || $now>=(int)$trip['deadline']) return $info;
        }
        $plan=$this->routes->plan($origin,$dest,$carrier);
        $at=$own ? $where : $this->presence->current($carrier);
        if (!$plan || $plan['route']!==$trip['route'] || !$this->here($at,$origin)
            || $at['revision']!==(int)$trip['revision'] || $now>=(int)$trip['deadline']
            || $this->presence->working($carrier,$now)) return ($own || $mine) ? $info : null;
        if ($own || $mine) {
            if ($own && $fares) {
                $info['ready_at']=WorldTime::realAt($this->db,WorldTime::gameAt($this->db,(int)end($fares)['created_at'])+180);
                if ($now>=$info['ready_at']) $info['haul']=$this->key('haul',$refs);
            }
            return $info;
        }
        if (WorldTime::gameAt($this->db,(int)$trip['deadline']-1)-WorldTime::gameAt($this->db,$now)<180) return null;
        if (in_array($this->user,array_map('intval',array_column($fares,'seller')),true)
            || !$this->routes->resident($this->user,(int)$this->routes->settlement($dest)['id'])
            || !$slots=$this->shelf->freeSlots()) return null;
        $through=WorldTime::gameAt($this->db,(int)$trip['deadline']+$plan['seconds']);
        $food=$this->offers($origin,$through,[$this->user,$carrier,...array_column($fares,'buyer')]);
        if (!$food) return null;
        $price=Money::parse((string)$food['cost']);
        $fare=Money::parse($info['fee'])->divideExact($fares ? 2 : 1);
        $payload=['portion'=>$food['id'],'seller'=>$food['owner_id'],'portion_terms'=>$this->shelf->token($food),
            'price'=>$price->decimal(),'fare'=>$fare->decimal(),'slot'=>$slots[0]];
        return $info+['price'=>$price->decimal(),'fare'=>$fare->decimal(),'total'=>$price->add($fare)->decimal(),
            'expires_at'=>WorldTime::realAt($this->db,(int)$food['expires']),'book'=>$this->key('book',[$refs,$payload])];
    }

    private function first(): ?array
    {
        $first=(new Query())->from(self::FOOD)->where(['world_id'=>$this->world,'owner_id'=>$this->user,
            'node_id'=>$this->node,'state'=>'stored'])->andWhere(['>','expires',WorldTime::gameAt($this->db,time())])
            ->orderBy(['expires'=>SORT_ASC,'id'=>SORT_ASC])->one($this->db);
        return $first && self::delivered($this->db,$first) ? $first : null;
    }

    public function menu(): ?array
    {
        if (!$this->presence->timed()) return null;
        $trip=$this->active();
        $info=$this->quote($trip,$payload);
        if ($food=$this->first()) {
            $info['unpack']=$this->shelf->token($food);
            $info['eat_by']=WorldTime::realAt($this->db,(int)$food['expires']);
        }
        return $info;
    }

    public function run(string $action,string $token,string $op): array
    {
        $db=$this->db;
        $this->check(self::installed($db) && $db->getTransaction() && $this->presence->timed());
        if ($action!=='recall') WorldFood::kitchen($db,$this->user,$this->node,false);
        $result=['pantry_action'=>$action,'token'=>$token];
        if ($action==='unpack') {
            $this->presence->requireAt($this->user,$this->node);
            $this->check(!!$this->first());
            return $result+$this->shelf->consume($token,$op,true)+WorldChanges::affected([$this->node]);
        }
        $trip=$this->active();
        $view=$this->quote($trip,$payload);
        $this->check(isset($view[$action]) && hash_equals($view[$action],$token));
        $queue=new JobQueue($db);
        $now=time();
        if ($action==='dispatch') {
            $db->createCommand()->insert(self::TRIP,$payload+['world_id'=>$this->world,'operation'=>$op,'carrier'=>$this->user,
                'active_carrier'=>$this->user,'active_destination'=>$this->node,'state'=>'loading','deadline'=>$now+900])->execute();
            $queue->enqueue(FreightReceipt::JOB,'wait:'.$op,['trip'=>$op,'phase'=>'loading'],null,$now+900);
            return $result+WorldChanges::affected([$this->node,$payload['origin']]);
        }
        $receipt=new FreightReceipt($db,$trip);
        $result+=WorldChanges::affected($action==='recall' ? [$this->node] : [(int)$trip['origin'],(int)$trip['destination'],$this->node]);
        if ($action==='recall') {
            $receipt->cancel($this->user);
            return $result+['returned_cr'=>$view['held']??'0.0000'];
        }
        if ($action==='book') {
            $this->shelf->clearExpired();
            $total=Money::parse($view['total']);
            $balance=(new Query())->select('credit')->from('persone')->where(['user_id'=>$this->user])->scalar($db);
            if ($balance===false || Money::parse((string)$balance)->compare($total)<0)
                throw new GameError('INSUFFICIENT_CREDIT','Не хватает кредитов на порцию и рейс.',409);
            $after=(new CreditLedger($db))->changeExact($this->user,Money::parse('0')->subtract($total)->decimal(),'freight_hold','Резерв на порцию и рейс');
            $this->check($db->createCommand()->update(self::FOOD,['state'=>'shipping'],['id'=>$payload['portion'],
                'state'=>'stored','sale_op'=>null,'owner_id'=>$payload['seller']])->execute()===1);
            $db->createCommand()->insert(self::FARE,$payload+['trip_id'=>$trip['id'],'operation'=>$op,'created_at'=>$now,
                'state'=>'held','buyer'=>$this->user,'active_buyer'=>$this->user,'active_portion'=>$payload['portion'],'after_hold'=>$after])->execute();
            return $result+['held_cr'=>$view['total']];
        }
        $this->check($action==='haul' && $receipt->valid($now+(int)$trip['seconds']));
        $move=$this->presence->visit($this->user,(int)$trip['destination'],(int)$trip['revision'],false,false,$op)['current'];
        $arrival=$move['journey']['arrives_at']??0;
        $this->check($arrival===$now+(int)$trip['seconds']);
        $this->check($db->createCommand()->update(self::TRIP,['state'=>'walking','departure'=>$op,
            'revision'=>$move['revision'],'arrives'=>$arrival],['id'=>$trip['id'],'state'=>'loading'])->execute()===1);
        $queue->enqueue(FreightReceipt::JOB,'deliver:'.$op,['trip'=>$trip['operation'],'phase'=>'walking'],null,$arrival);
        return $result+['arrives_at'=>$arrival];
    }
}
