<?php

use common\modules\world\modules\economy\models\domain\{BudgetRules, TreasuryLedger};
use common\modules\world\modules\economy\value\Money;

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $city = $api->city();
    $db->createCommand()->update('world_node', ['owner_user_id' => 9004], ['id' => $city])->execute();
    if (BudgetRules::installed($db)) {
        $path = "nodes/$city/finance-policy";
        $zero = ['scope' => 'children', 'rate_bps' => 0];
        $api->request("$path-preview", $zero, 'craft-test', 403);
        $api->quoted($path, $zero, 'fresh-member');
        $rules = new BudgetRules($db);
        $world = $api->id('ablaki');
        economyCheck($rules->forChildren($city, $world)['rate_bps'] === 0, 'zero overrides the inherited rate');
        $api->quoted($path, ['scope' => 'children', 'rate_bps' => null], 'fresh-member');
        economyCheck($rules->forChildren($city, $world)['rate_bps'] === $rules->forChildren($world, $world)['rate_bps']
            && $api->request("nodes/$city/collect-preview", [], 'fresh-member', 409)->code === 'AUTOMATIC_SETTLEMENT',
            'clearing the rate restores inheritance and manual treasury collection remains disabled');
        return;
    }
    $fund = $api->direct("objects/$city/budget", ['amount' => '20.5']);
    economyCheck($fund->contributed_cr === '20.5000', 'the budget receives the exact amount');
    $terms = ['payout_cr' => '5.0000', 'add_amount_cr' => '10.0000'];
    $api->request("objects/$city/starter-reserve", $terms, 'craft-test', 403, 'fixture-foreign-reserve');
    $reserve = $api->direct("objects/$city/starter-reserve", $terms);
    economyCheck($reserve->starter_reserve->amount_cr === $terms['payout_cr'] && $reserve->starter_reserve->reserve_cr === $terms['add_amount_cr'],
        'only the owner can reserve available funds for new players');
    $api->manager();
    $home = $api->id('fixture-garden');
    $policy = ['rate_bps' => 0, 'due_seconds' => 3600, 'protected_seconds' => 0, 'loss_period_seconds' => 3600,
        'loss_rate_bps' => 0, 'reason' => 'Льготный период'];
    $api->quoted("nodes/$home/finance-policy", $policy);
    \common\modules\world\models\Command::run(9004, 'fixture-collection-income', 'fixture.income', [],
        static function ($op) use ($db, $home) {
            (new TreasuryLedger($db))->receivePersonalPayment(9004, $home, Money::parse('1'), $op, 'Сбор урожая');
            return [];
        });
    $collected = $api->quoted("nodes/$home/collect");
    economyCheck($collected->changed_node_ids === [$home], 'treasury settlement is local, independent of descendant collection');
};
