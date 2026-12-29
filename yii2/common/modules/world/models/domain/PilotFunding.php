<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\models\domain\{BudgetSpending, EconomyHierarchy, FinanceReadSnapshot};
use common\modules\world\modules\economy\value\Money;
use yii\db\Connection;
use yii\db\Query;

/** Operational snapshot only. Never creates accounts, issues credits or admits users. */
final class PilotFunding
{
    public function __construct(private readonly Connection $db) {}

    public function snapshot(): array
    {
        return (new FinanceReadSnapshot($this->db))->run(function () {
            $world = EconomyRuntime::world($this->db);
            $reserve = new StarterReserve($this->db);
            $cities = (new Query())->select('id')->from('world_node')->where([
                'root_id'=>$world, 'hierarchy_level'=>3, 'status'=>'active',
            ])->orderBy('id')->column($this->db);
            $claims = (new Query())->select(['settlement_id', 'goal_code', 'remaining'=>'SUM(remaining_claims)'])
                ->from('world_goal_pool')->where(['world_id'=>$world])->groupBy(['settlement_id','goal_code'])->all($this->db);
            $rewards = [];
            foreach ($claims as $row) $rewards[$row['settlement_id']][$row['goal_code']] = (int)$row['remaining'];
            $places = [];
            foreach ($cities as $id) {
                if (!NodeAvailability::activePath($this->db, (int)$id)) continue;
                $state = $reserve->state((int)$id);
                $remaining = $rewards[$id] ?? [];
                $places[] = [
                    'city_id'=>(int)$id, 'starter'=>$state, 'remaining_rewards'=>$remaining,
                    'two_starts_funded'=>$state['amount_cr'] === '250.0000' && $state['available_places'] >= 2,
                    'two_reward_sets_funded'=>($remaining['day-1'] ?? 0) >= 2 && ($remaining['day-2'] ?? 0) >= 2,
                ];
            }
            $npc = new NpcInfrastructure($this->db);
            $policy = $npc->policy($world);
            return ['world_id'=>$world, 'measured_at'=>time(), 'cities'=>$places,
                'npc'=>$policy ? $this->balances($policy, $npc->nodes($policy)) : null];
        });
    }

    private function balances(array $policy, array $nodes): array
    {
        $wallet = (new Query())->select('credit')->from('persone')->where(['user_id'=>$policy['bot_user_id']])->scalar($this->db);
        $hierarchy = new EconomyHierarchy($this->db);
        $spending = new BudgetSpending($this->db);
        $budgets = [];
        foreach ($nodes as $node) {
            if (!in_array(NpcInfrastructure::role($node), ['garden','source'], true)
                || !NodeAvailability::activePath($this->db, (int)$node['id'])) continue;
            $account = $hierarchy->accounts((int)$node['id'])['budget'] ?? null;
            $budgets[] = ['node_id'=>(int)$node['id'], 'free_cr'=>$account ? $spending->available((int)$account['id'])->decimal() : null];
        }
        return ['wallet_cr'=>$wallet === false ? null : Money::parse((string)$wallet)->decimal(), 'workplaces'=>$budgets];
    }
}
