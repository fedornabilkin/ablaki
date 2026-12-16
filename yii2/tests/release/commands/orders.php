<?php

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $city = $api->city();
    $api->manager();
    $path = "nodes/$city";
    $investment = ['amount' => '20.0000', 'purpose' => 'На развитие'];
    $start = $api->quoted("$path/invest", $investment, 'fresh-member');
    $direct = $investment + ['request_key' => 'fixture-immediate-investment'];
    $end = $api->request("$path/invest", $direct);
    economyCheck($api->request("$path/invest", $direct) == $end, 'an immediate investment replays the original wallet');
    economyCheck($start->amount === $end->amount && \common\modules\world\modules\economy\value\Money::parse($start->wallet_after)
        ->subtract(\common\modules\world\modules\economy\value\Money::parse($end->wallet_after))->decimal() === $investment['amount'], 'both investment modes debit once');
    $item = $api->supply('classic-stone', 2, 9004);
    $input = ['item_id' => $item, 'quantity' => 3, 'per_user_limit' => 2, 'lifetime_hours' => 24, 'unit_price' => '1.0000',
        'purpose' => 'Камень для стройки', 'initialize_starter_policy' => true];
    $api->quoted("$path/order-publish", $input);
    $id = (int)(new \yii\db\Query())->from('economy_purchase_order')->where(['node_id' => $city])->max('id', $db);
    $lot = (int)(new \yii\db\Query())->from(['i' => 'craft_inventory'])->innerJoin(['s' => 'craft_storage'], 's.id=i.storage_id')
        ->where(['s.kind' => 'backpack', 'i.user_id' => 9004, 'i.item_id' => $item])->andWhere(['>', 'i.item_quantity', 0])->max('i.id', $db);
    $api->quoted("$path/order-deliver", ['order_id' => $id, 'inventory_id' => $lot, 'quantity' => 1], 'fresh-member');
    $api->quoted("$path/order-cancel", ['order_id' => $id]);
    $order = (new \yii\db\Query())->from('economy_purchase_order')->where(['id' => $id])->one($db);
    economyCheck($order['status'] === 'cancelled' && (int)$order['remaining_quantity'] === 2, 'cancel only closes the undelivered remainder');
    $goal = ['settlement_id' => $city, 'participants' => 1, 'code' => 'day-1'];
    $api->request('economy/goals/fund', $goal, 'fresh-member', 403, 'fixture-forbidden-fund');
    $pool = $api->direct('economy/goals/fund', $goal, 'craft-test');
    economyCheck($pool->pool_id > 0 && $pool->reserved_cr !== '0.0000', 'only a manager can reserve goal rewards');
};
