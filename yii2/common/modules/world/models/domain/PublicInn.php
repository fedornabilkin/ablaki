<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Node, WorldTime};
use common\modules\world\modules\economy\models\domain\{EconomyHierarchy, TreasuryLedger, WalletSchema};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\Locks;
use yii\db\{Connection, Query};

final class PublicInn
{
    public const CAPACITY = 50;
    public const PRICE = '1.0000';

    public function __construct(private Connection $db) {}

    public function offer(int $user, int $world, ?array $policy = null): ?array
    {
        if (!$this->db->getTableSchema('world_inn_stay')) return null;
        $node = Node::visibleTo($user)->andWhere(['code'=>'npc-bot-inn','root_id'=>$world,'status'=>'active'])->asArray()->one($this->db);
        if (!$node || !(new NpcInfrastructure($this->db))->managed($node, ['inn']) || !NodeAvailability::activePath($this->db,(int)$node['id'])) return null;
        $policy ??= (new WorldNights($this->db, new WorldFlags($this->db, \Yii::$app->getModule('world'))))->policy($world);
        if (!WalletSchema::ready($this->db)) return null;
        $rule = (new EconomyHierarchy($this->db))->current((int)$node['id']);
        if (!$rule || $rule['status'] !== 'published' || !$rule['loss_policy']) return null;
        if ($policy) $night = NightCalendar::currentOrNext($policy, time());
        else {
            // Worlds without a published illness calendar still have a local game night.
            $game = WorldTime::gameAt($this->db,time(),$world);
            $day = (new \DateTimeImmutable('@'.$game))->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(22,0);
            if ($game < $day->modify('-16 hours')->getTimestamp()) $day = $day->modify('-1 day');
            $night = ['sequence'=>intdiv($day->getTimestamp(),86400),'started_at'=>WorldTime::realAt($this->db,$day->getTimestamp(),$world)];
        }
        $policyId = (int)($policy['id'] ?? 0);
        $bookings = (new Query())->from('world_inn_stay')->where(['inn_id'=>$node['id'],'policy_id'=>$policyId,'sequence'=>$night['sequence']]);
        $actor = (new Query())->select('id')->from('game_actor')->where(['user_id'=>$user,'kind'=>'player'])->scalar($this->db);
        $booked = $actor && (clone $bookings)->andWhere(['actor_id'=>$actor])->exists($this->db);
        $free = self::CAPACITY - (int)$bookings->count('*', $this->db);
        $credit = (new Query())->select('credit')->from('persone')->where(['user_id'=>$user])->scalar($this->db);
        $help=null;
        if (!$booked && $free>0 && $credit!==false && $credit!==null && Money::parse((string)$credit)->compare(Money::parse(self::PRICE))<0
            && ($aid=DistrictAid::open($this->db,$user,(int)$node['id']))) {
            $help=(new AidService($aid))->quote('night',self::PRICE);
        }
        return ($help?['aid'=>$help]:[])+['node_id'=>(int)$node['id'], 'name'=>$node['name'], 'capacity'=>self::CAPACITY, 'free'=>$free, 'price_cr'=>self::PRICE,
            'booked'=>$booked, 'available'=>$booked || ($help['status']??null)==='available' || ($free > 0 && $credit !== false && $credit !== null && Money::parse((string)$credit)->compare(Money::parse(self::PRICE)) >= 0),
            'starts_at'=>$night['started_at'], 'policy_id'=>$policyId, 'sequence'=>$night['sequence']];
    }

    /** Arrival and the offline worker hold the player's lock. One receipt covers one game night. */
    public function checkIn(int $user, int $node): void
    {
        if (!$this->db->getTableSchema('world_inn_stay')) return;
        $inn = (new Query())->select(['id','root_id'])->from('world_node')->where(['id'=>$node,'code'=>'npc-bot-inn'])->one($this->db);
        if (!$inn || (new WorldPresence($this->db))->current($user)['node_id'] !== $node) return;
        (new Locks($this->db))->row('world_registry', ['id'=>1]);
        $offer = $this->offer($user,(int)$inn['root_id']);
        if (!$offer || $offer['booked'] || !$offer['available'] || time() < $offer['starts_at']) return;
        $actor = (new Query())->select('id')->from('game_actor')->where(['user_id'=>$user,'kind'=>'player'])->scalar($this->db);
        if (!$actor || (new LodgingAssignments($this->db))->current((int)$actor)
            || !(new Query())->from('world_membership')->where(['world_id'=>$inn['root_id'],'user_id'=>$user])->exists($this->db)) return;
        $op = CharacterAutomation::operation($this->db,$user,$node,'world.inn.check-in');
        if (isset($offer['aid'])) {
            $aid=DistrictAid::open($this->db,$user,$node);
            if (!$aid) throw new \RuntimeException('Missing district membership.');
            (new AidService($aid,true))->settle($node,'night',$offer['policy_id'].'/'.$offer['sequence'],$op,self::PRICE,
                $offer['aid']['share'],'Общественный ночлег на одну ночь');
        } else {
            (new TreasuryLedger($this->db))->receivePersonalPayment($user,$node,Money::parse(self::PRICE),$op,'Общественный ночлег на одну ночь','inn_purchase');
        }
        $this->db->createCommand()->insert('world_inn_stay', ['actor_id'=>$actor,'inn_id'=>$node,'policy_id'=>$offer['policy_id'],
            'sequence'=>$offer['sequence'],'bed'=>self::CAPACITY-$offer['free']+1,'operation_id'=>$op,'price_cr'=>self::PRICE,'checked_in_at'=>time()])->execute();
        CharacterAutomation::log($this->db,(int)$inn['root_id'],$user,'inn_stay',$node);
        WorldActivity::characterAction($this->db,$op,$user,$node,'inn_stay');
    }

    public function coverage(int $actor, int $policy, int $sequence): ?array
    {
        if (!$this->db->getTableSchema('world_inn_stay')) return null;
        $stay = (new Query())->from('world_inn_stay')->where(['actor_id'=>$actor,'policy_id'=>$policy,'sequence'=>$sequence])->one($this->db);
        return $stay ? ['protected'=>true,'inn_id'=>(int)$stay['inn_id'],'bed'=>(int)$stay['bed'],'deployment_id'=>null,
            'housing_place_id'=>null,'interval_ids'=>[],'protection_ids'=>[]] : null;
    }
}
