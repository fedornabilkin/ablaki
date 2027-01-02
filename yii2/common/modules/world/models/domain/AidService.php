<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\WorldTime;
use common\modules\world\modules\economy\models\domain\TreasuryLedger;
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\{GameError,Locks};
use common\services\user\CreditLedger;
use yii\db\Query;

/** Only the existing sale and check-in can call settle, after their service checks.
 * No endpoint can request a transfer, nominate a beneficiary or report earnings. */
final class AidService
{
    private int $now;
    private array $window;
    private Money $cash;
    private Money $credit;
    private int $lastOutflow=0;

    public function __construct(private DistrictAid $aid,bool $lock=false)
    {
        $db=$aid->db;
        $this->now=WorldTime::gameAt($db,time(),$aid->world);
        $actor=['user_id'=>$aid->user];
        if ($lock) {
            (new Locks($db))->row('world_registry',['id'=>1]);
            $row=(new CreditLedger($db))->lock('persone',$actor);
        } else $row=(new Query())->from('persone')->where($actor)->one($db);
        $this->credit=Money::parse((string)($row['credit']??'0'));
        $this->cash=Money::parse((string)($aid->account()['amount']??'0'));
        $entries=(new Query())->from(DistrictAid::JOURNAL)->where(['world_id'=>$aid->world]+$actor);
        $paid=(clone $entries)->andWhere(['kind'=>'fee','city_id'=>$aid->city,'choice_id'=>$aid->choice['id']??0])->max('id',$db);
        // Leaving, rejoining or moving does not reset the yearly service counters.
        $claims=$entries->andWhere(['kind'=>['night','meal']]);
        $start=(clone $claims)->max('starts',$db);
        $previous=null;
        if ($start!==null && $start!==false) {
            $counts=$claims->andWhere(['starts'=>$start])->select(['first_id'=>'MIN(id)','kind','used'=>'COUNT(*)'])
                ->groupBy('kind')->indexBy('kind')->all($db);
            $previous=['starts'=>(int)$start,'id'=>min(array_column($counts,'first_id')),
                'meals'=>(int)($counts['meal']['used']??0),'nights'=>(int)($counts['night']['used']??0)];
        }
        $this->window=DistrictAidPolicy::window($this->now,$previous,$paid?(int)$paid:null);
        if ($aid->participating() && $this->window['eligible']) {
            // A cash-out or an unverified outflow must not manufacture need.
            // A fresh join never clears this check. Only necessary consumption
            // and the statutory contribution are unconditionally safe deductions.
            $since=WorldTime::realAt($db,$this->now-DistrictAidPolicy::TERM,$aid->world);
            $this->lastOutflow=(int)(new Query())->from('history_balance')->where($actor)
                ->andWhere(['>=','created_at',$since])->andWhere(['<','credit_up',0])
                ->andWhere(['or',['type'=>null],['not in','type',['meal_purchase','inn_purchase','aid_fee','reserve_return']]])->max('id',$db);
        }
    }

    private function withdrawn(string $price): bool
    {
        // A subsequent settled paycheck that replenished enough for this
        // service ends the hold. Refunds, grants and moving money back cannot.
        if (!$this->lastOutflow) return false;
        return !(new Query())->from('history_balance')->where(['user_id'=>$this->aid->user,'type'=>['resource_wage','pantry_trip','world_build','world_repair']])
            ->andWhere(['>','id',$this->lastOutflow])->andWhere(['>','credit_up',0])
            ->andWhere(['>=','credit',$price])->exists($this->aid->db);
    }

    public function quote(string $kind,string $price): array
    {
        return DistrictAidPolicy::split(Money::parse($price),$this->credit,$this->cash,$kind,$this->window,$this->withdrawn($price));
    }

    public function panel(?string $meal,bool $admin): array
    {
        $a=$this->aid;
        $db=$a->db;
        $scope=['world_id'=>$a->world,'city_id'=>$a->city];
        $people=$a->residents();
        $view=['enabled'=>$a->participating(),'market'=>$a->market(),'token'=>$a->token(),
            'balance'=>$this->cash->decimal(),'cap'=>DistrictAidPolicy::cap($people)->decimal(),
            'meal'=>$this->window['meal'],'night'=>$this->window['night'],
            'end'=>$this->window['starts']===null ? null : WorldTime::realAt($db,$this->window['starts']+DistrictAidPolicy::TERM,$a->world)];
        $entries=(new Query())->from(DistrictAid::JOURNAL)->where($scope);
        if ($view['enabled']) {
            $view['quote']=$meal ? $this->quote('meal',$meal) : null;
            $view['standing']=$this->window['eligible']?($this->withdrawn($meal??PublicInn::PRICE)?'withdrawal':'active'):'contribution';
            $last=(clone $entries)->andWhere(['user_id'=>$a->user])->select(['kind','amount','created_at'])->orderBy('id DESC')->one($db);
            if ($last) $view['latest']=['kind'=>$last['kind'],'amount'=>Money::parse((string)$last['amount'])->decimal(),'at'=>(int)$last['created_at']];
        }
        if ($admin) {
            $summary=['residents'=>$people,'fees'=>'0.0000','services'=>'0.0000','portions'=>0,'stays'=>0,'since'=>null];
            $cost=Money::parse('0');
            foreach ($entries->select(['kind','n'=>'COUNT(*)','total'=>'SUM(amount)','first'=>'MIN(created_at)'])->groupBy('kind')->all($db) as $v) {
                $sum=Money::parse((string)$v['total']);
                if ($v['kind']==='fee') {
                    $summary['fees']=$sum->decimal();
                    $summary['since']=(int)$v['first'];
                } else {
                    $cost=$cost->add($sum);
                    $summary[$v['kind']==='meal'?'portions':'stays']=(int)$v['n'];
                }
            }
            $summary['services']=$cost->decimal();
            $view['audit']=$summary;
        }
        return $view;
    }

    public function settle(int $node,string $kind,string $need,string $operation,string $price,string $share,string $purpose): array
    {
        $aid=$this->aid;
        $db=$aid->db;
        $quote=$this->quote($kind,$price);
        $key=hash('sha256',implode('/',[$aid->world,$aid->user,$kind,$need]));
        if (!$aid->participating() || $quote['status']!=='available' || $quote['share']!==$share
            || (new Query())->from(DistrictAid::JOURNAL)->where(['need'=>$key])->exists($db)) {
            throw new GameError('AID_CHANGED','Условия доплаты изменились. Проверьте стоимость заново.',409);
        }
        $own=Money::parse($quote['personal']);
        $due=Money::parse($share);
        $ledger=new TreasuryLedger($db);
        if (!$own->isZero()) $ledger->receivePersonalPayment($aid->user,$node,$own,$operation,$purpose,
            $kind==='meal'?'meal_purchase':'inn_purchase');
        $transfer=$ledger->districtPayment($aid->city,$node,$due,$operation,$purpose);
        $aid->record($kind,$due,$transfer,['need'=>$key,'starts'=>$this->window['starts']??$this->now]);
        return $quote+['transfer'=>$transfer];
    }
}
