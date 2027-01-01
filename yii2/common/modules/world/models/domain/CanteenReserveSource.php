<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\WorldTime;
use common\modules\world\modules\economy\models\domain\{BudgetRules,BudgetSpending,EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection,Query};

/** Shadow reconciliation only. A replay returns a calculation, never a credit.
 * Only a regular consumed serving linked to the matching new personal transfer
 * is eligible for review. No backfill from opening accounts, fees or donations.
 */
final class CanteenReserveSource
{
    public function __construct(private readonly Connection $db) {}

    public function review(int $transfer, string $operation, Money $liquid, Money $advance, int $roots): ?array
    {
        $db=$this->db;
        if (!$db->getTransaction() || !BudgetRules::installed($db) || !(new CanteenSupply($db))->ready()) return null;
        $place=NpcCanteen::place($db);
        if (!$place || !$operation || $transfer<1) return null;
        $node=(int)$place['id'];
        $world=(int)$place['root_id'];
        $city=(int)(new Query())->select('city_node_id')->from('world_npc_policy')
            ->where(['world_id'=>$world,'enabled'=>1,'site_node_id'=>$place['parent_id']])->scalar($db);
        $area=(new Query())->select('descendant_id')->from('world_node_closure')->where(['ancestor_id'=>$city]);
        $hierarchy=new EconomyHierarchy($db);
        if (!$city || !(clone $area)->andWhere(['descendant_id'=>$node])->exists($db)
            || $hierarchy->financialNode($node)!==$node) return null;
        $account=(int)$hierarchy->accounts($node)['budget']['id'];
        $source=(new Query())->select(['l.net_cr','l.paid_cr','l.roots','f.rate_cr'])
            ->from(['l'=>CanteenSupply::TABLE])
            ->innerJoin(['t'=>'economy_transfer'],'t.id=l.transfer_id AND t.operation_id=l.sale_op AND t.amount=l.paid_cr')
            ->innerJoin(['d'=>'craft_item'],'d.id=l.item_id')
            ->leftJoin(['f'=>'world_canteen_freight'],'f.source_transfer=t.id')
            ->where(['l.world_id'=>$world,'l.kitchen_id'=>$node,'l.owner_id'=>$place['owner_user_id'],
                'l.state'=>'eaten','l.remaining'=>0,'l.transfer_id'=>$transfer,'l.sale_op'=>$operation,
                't.destination_account_id'=>$account,'t.kind'=>'meal_purchase','t.line_code'=>'meal-purchase',
                't.source_account_id'=>null,'d.code'=>NpcCanteen::DISH])
            ->andWhere('t.source_user_id>0 AND t.source_user_id<>l.owner_id AND l.delivered_op IS NOT NULL')
            ->andWhere('l.net_cr>0 AND l.net_cr<=l.paid_cr AND l.roots>0')->one($db);
        if (!$source) return null;
        $residents=(int)(new Query())->from('world_membership')
            ->where(['world_id'=>$world,'starter_site_id'=>$area])->count('*',$db);
        $price=EconomyRuntime::current($db)['profile']['items']['world-carrot']['sale_price_cr']??null;
        if (!$residents || !$price) return null;
        $raw=Money::parse($price)->multiply((int)$source['roots']);
        $net=Money::parse((string)$source['net_cr']);
        $freight=Money::parse((string)($source['rate_cr']??'0'));
        $free=(new BudgetSpending($db))->available($account);
        $since=WorldTime::realAt($db,WorldTime::gameAt($db,time())-7*86400);
        $spent=(new Query())->from('economy_transfer')->where(['source_account_id'=>$account])
            ->andWhere(['>=','created_at',$since])->sum('amount',$db);
        $week=Money::parse((string)($spent?:'0'));
        if ($week->compare($raw->multiply(21))<0) $week=$raw->multiply(21);
        $plan=CanteenReservePlan::snapshot($residents,$roots,$liquid,$advance);
        return ['residents'=>$residents,'net'=>$net->decimal(),'replacement'=>$raw->decimal(),
            'carriage'=>$freight->decimal(),'available'=>$free->decimal(),'week'=>$week->decimal(),
            'upper_bound'=>$plan->contribution($net,$raw,$freight,$free,$week)->decimal()];
    }
}
