<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\WorldTime;
use common\modules\world\modules\economy\models\domain\{BudgetRules,BudgetSpending,EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection,Query};

/** The operator, not the customer, can earmark a share of a new sale for the next batch.
 * No old market charge is recovered. A reservation is not a wage. */
final class CanteenFreight
{
    public function __construct(private readonly Connection $db) {}

    public function propose(array $place, int $transfer, Money $net, int $roots, string $operation): void
    {
        $db = $this->db;
        if (!BudgetRules::installed($db) || $net->isZero() || $roots<1 || $roots>5) return;
        $node = (int)$place['id'];
        $hierarchy = new EconomyHierarchy($db);
        if ($hierarchy->financialNode($node) !== $node) return;
        $account = (int)$hierarchy->accounts($node)['budget']['id'];
        $source = (new Query())->from('economy_transfer')->where(['id'=>$transfer,'operation_id'=>$operation,
            'kind'=>'meal_purchase','destination_account_id'=>$account])->one($db);
        if (!$source || Money::parse((string)$source['amount'])->compare($net)<0) return;
        if ((new Query())->from('world_canteen_freight')->where(['kitchen_id'=>$node,'state'=>'open'])->exists($db)) return;
        $revision = EconomyRuntime::current($db);
        $market = $revision['raw_profile']['market'] ?? null;
        $item = $revision['profile']['items']['world-carrot'] ?? [];
        if (!$market || empty($item['reference_price_cr']) || empty($item['sale_price_cr'])) return;
        $raw = Money::parse($item['sale_price_cr'])->multiply($roots);
        $charge = Money::parse(MarketPricing::unit($item['reference_price_cr'],$market)['delivery_cr'])->multiply($roots);
        if ($charge->isZero() || $net->compare($raw->add($charge))<0) return;
        $day = WorldTime::gameAt($db,time());
        $weekly = (new Query())->from('economy_transfer')->where(['source_account_id'=>$account])
            ->andWhere(['>=','created_at',WorldTime::realAt($db,$day-7*86400)])->sum('amount',$db);
        $prior = Money::parse((string)($weekly ?: '0'));
        // Single serving counter, three windows per day. Protect both observed and replacement costs.
        $minimum = $raw->multiply(7*3);
        $floor = $prior->compare($minimum)>0 ? $prior : $minimum;
        $spending = new BudgetSpending($db);
        if ($spending->available($account)->compare($floor->add($charge))<0) return;
        $hold = $spending->reserve($account,$charge,'Подвоз урожая в столовую',$operation);
        $db->createCommand()->insert('world_canteen_freight',[
            'world_id'=>$place['root_id'],'kitchen_id'=>$node,'source_transfer'=>$transfer,'commitment_id'=>$hold,
            'roots'=>$roots,'rate_cr'=>$charge->decimal(),'state'=>'open','expires_game_at'=>$day+3*86400,
        ])->execute();
    }

    public function releaseExpired(int $world): void
    {
        $db = $this->db;
        $rows = (new Query())->from('world_canteen_freight')->where(['world_id'=>$world,'state'=>'open'])
            ->andWhere(['<=','expires_game_at',WorldTime::gameAt($db,time(),$world)])->orderBy('id')->limit(20)->all($db);
        foreach ($rows as $row) {
            if ($db->createCommand()->update('world_canteen_freight',['state'=>'expired','closed_at'=>time()],
                ['id'=>$row['id'],'state'=>'open'])->execute() === 1) {
                (new BudgetSpending($db))->release((int)$row['commitment_id']);
            }
        }
        (new CanteenTransport($db))->expire($world);
    }
}
