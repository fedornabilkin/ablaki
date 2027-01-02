<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\WorldTime;
use common\modules\world\modules\economy\value\Money;
use common\services\user\CreditLedger;
use yii\db\{Connection,Query};

/** While held, a ticket is the sole liability for the debit. A terminal transition
 * spends exactly that liability or returns it, with no second withdrawal. */
final class FreightReceipt
{
    public const JOB='world.pantry.freight';
    private array $tickets;
    private int $world;
    private int $carrier;
    private int $dest;
    private int $origin;

    public function __construct(private Connection $db,private array $trip)
    {
        if (!$db->getTransaction()) throw new \LogicException('Freight requires the command or worker transaction.');
        $this->world=(int)$trip['world_id'];
        $this->carrier=(int)$trip['carrier'];
        $this->dest=(int)$trip['destination'];
        $this->origin=(int)$trip['origin'];
        $this->tickets=self::tickets($db,(int)$trip['id']);
    }

    public static function held(array $row): Money
    {
        return Money::parse((string)$row['price'])->add(Money::parse((string)$row['fare']));
    }

    public static function tickets(Connection $db,int $id): array
    {
        return (new Query())->from(DistrictFreight::FARE)->where(['trip_id'=>$id,'state'=>'held'])->orderBy('id')->all($db);
    }

    public static function parties(Connection $db,array $where): array
    {
        if (!DistrictFreight::installed($db)) return [];
        $trip=(new Query())->from(DistrictFreight::TRIP)->where(['closed_at'=>null])->andWhere($where)->one($db);
        if (!$trip) return [];
        $tickets=self::tickets($db,(int)$trip['id']);
        return [$trip['carrier'],...array_column($tickets,'buyer'),...array_column($tickets,'seller')];
    }

    private function once(string $table,array $values,array $where): void
    {
        if ($this->db->createCommand()->update($table,$values,$where)->execute()!==1) throw new \RuntimeException('Freight receipt changed.');
    }

    private function finish(string $state): void
    {
        $this->once(DistrictFreight::TRIP,['state'=>$state,'closed_at'=>time(),'active_destination'=>null,'active_carrier'=>null],
            ['id'=>$this->trip['id'],'state'=>$this->trip['state'],'active_carrier'=>$this->carrier]);
    }

    private function release(array $r,string $state): void
    {
        $this->once(DistrictFreight::FARE,['state'=>$state,'closed_at'=>time(),'active_buyer'=>null,'active_portion'=>null],
            ['id'=>$r['id'],'state'=>'held','active_buyer'=>$r['buyer'],'active_portion'=>$r['portion']]);
    }

    public function cancel(?int $actor=null): void
    {
        // The second buyer can leave the first booking intact. No automatic promotion
        // of a half-fare buyer to a full-fare buyer if the lead customer cancels.
        $lastOnly=$actor && isset($this->tickets[1]) && (int)$this->tickets[1]['buyer']===$actor;
        $now=WorldTime::gameAt($this->db,time());
        foreach ($this->tickets as $i=>$r) {
            if ($lastOnly && !$i) continue;
            $this->release($r,'refunded');
            $id=['id'=>$r['portion'],'state'=>'shipping','owner_id'=>$r['seller']];
            $expires=(new Query())->from(DistrictFreight::FOOD)->where($id)->select('expires')->scalar($this->db);
            $changes=$expires>$now ? ['state'=>'stored'] : ['state'=>'expired','slot'=>null];
            $this->once(DistrictFreight::FOOD,$changes+['offer_op'=>null,'keep'=>null],$id);
            (new CreditLedger($this->db))->changeExact((int)$r['buyer'],self::held($r)->decimal(),'freight_refund','Возврат за несостоявшийся рейс');
        }
        if (!$lastOnly) $this->finish('cancelled');
    }

    public function valid(int $when): bool
    {
        $db=$this->db;
        $routes=new DistrictRoute($db,$this->world);
        $to=$routes->settlement($this->dest);
        if (!$to || !$this->tickets || count($this->tickets)>2 || EconomyRuntime::world($db)!==$this->world
            || ($routes->plan($this->origin,$this->dest,$this->carrier)['route']??null)!==$this->trip['route']) return false;
        $people=array_unique([$this->carrier,...array_column($this->tickets,'buyer'),...array_column($this->tickets,'seller')]);
        if ((int)(new Query())->from('user')->where(['id'=>$people])->andWhere(['or',['blocked_at'=>null],['blocked_at'=>0]])
            ->count('*',$db)!==count($people)) return false;
        foreach ($people as $id) if (!EconomyRuntime::admission($db,(int)$id)['allowed']) return false;
        $game=WorldTime::gameAt($db,$when);
        foreach ($this->tickets as $index=>$r) {
            $buyer=(int)$r['buyer'];
            $shelf=new WorldPantry($db,$this->carrier,$this->origin);
            $food=(new Query())->from(DistrictFreight::FOOD)->where(['id'=>$r['portion'],'state'=>'shipping',
                'world_id'=>$this->world,'node_id'=>$this->origin,'owner_id'=>$r['seller'],'sale_op'=>null])->one($db);
            if (!$food || (int)$food['expires']<=$game || !$food['offer_op'] || !$food['keep']
                || $shelf->token($food)!==$r['portion_terms'] || $buyer===(int)$r['seller'] || $this->carrier===$buyer
                || !$routes->resident($buyer,(int)$to['id']) || Money::parse((string)$r['price'])->compare(Money::parse((string)$food['cost']))!==0
                || Money::parse((string)$r['fare'])->compare(Money::parse((string)$this->trip['fee'])->divideExact($index+1))!==0) return false;
            $retained=(new Query())->from(DistrictFreight::FOOD)->where(['world_id'=>$this->world,
                'node_id'=>$this->origin,'owner_id'=>$r['seller'],'state'=>'stored'])->andWhere(['>','expires',$game])->count('*',$db);
            if ($retained<(int)$food['keep'] || !in_array((int)$r['slot'],
                (new WorldPantry($db,$buyer,$this->dest))->freeSlots(false),true)) return false;
        }
        return true;
    }

    private function pay(array $ticket,int $recipient,Money $amount,string $kind,string $label): void
    {
        $after=(new CreditLedger($this->db))->changeExact($recipient,$amount->decimal(),$kind,$label);
        $this->db->createCommand()->insert('economy_transfer',['operation_id'=>$ticket['operation'],'line_code'=>$kind,
            'kind'=>$kind,'source_user_id'=>$ticket['buyer'],'destination_user_id'=>$recipient,'amount'=>$amount->decimal(),
            'source_after'=>$ticket['after_hold'],'destination_after'=>$after,'purpose'=>$label,'created_at'=>time()])->execute();
        if ($kind!=='pantry_share') DistrictAid::collect($this->db,(int)$this->db->getLastInsertID(),$recipient);
    }

    private function settle(): void
    {
        foreach ($this->tickets as $index=>$r) {
            $this->release($r,'paid');
            (new WorldPantry($this->db,(int)$r['buyer'],$this->dest))->clearExpired();
            $this->once(DistrictFreight::FOOD,['state'=>'stored','node_id'=>$this->dest,'owner_id'=>$r['buyer'],
                'slot'=>$r['slot'],'offer_op'=>null,'keep'=>null,'sale_op'=>$r['operation']],
                ['id'=>$r['portion'],'state'=>'shipping','owner_id'=>$r['seller'],'sale_op'=>null]);
            $this->pay($r,(int)$r['seller'],Money::parse((string)$r['price']),'pantry_sale','Доставленная сухая порция');
            if (!$index) $this->pay($r,$this->carrier,Money::parse((string)$r['fare']),'pantry_trip','Оплата рейса между поселениями');
            else $this->pay($r,(int)$this->tickets[0]['buyer'],Money::parse((string)$r['fare']),'pantry_share','Возмещение половины рейса');
        }
        $this->finish('delivered');
    }

    public static function perform(Connection $db,array $payload): void
    {
        $trip=(new Query())->from(DistrictFreight::TRIP)->where(['operation'=>$payload['trip'],
            'state'=>$payload['phase'],'closed_at'=>null])->one($db);
        if (!$trip) return;
        $receipt=new self($db,$trip);
        $now=time();
        if ($trip['state']==='loading') {
            if ($now<(int)$trip['deadline']) throw new \LogicException('Loading not expired.');
            $receipt->cancel();
            return;
        }
        if ($now<(int)$trip['arrives']) throw new \LogicException('In transit.');
        $where=(new WorldPresence($db))->current((int)$trip['carrier']);
        if ($where['revision']!==(int)$trip['revision'] || $where['node_id']!==(int)$trip['destination']
            || $where['journey'] || !$receipt->valid($now)) $receipt->cancel();
        else $receipt->settle();
    }
}
