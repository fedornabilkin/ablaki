<?php

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $db->createCommand()->update('world_node', ['visibility' => 'public'], ['id' => $api->id('fixture-site')])->execute();
    $db->createCommand()->delete('world_economy_usage', ['user_id' => 9001, 'kind' => 'sales_daily'])->execute();
    $garden = $api->id('fixture-garden');
    $lot = (new \yii\db\Query())->from(['i' => 'craft_inventory'])->innerJoin(['l' => 'world_harvest_lot'], 'l.inventory_id=i.id')
        ->innerJoin(['s' => 'craft_storage'], 's.id=i.storage_id')->where(['s.identity_key' => "harvest:garden:$garden"])->andWhere(['>=', 'i.item_quantity', 3])->one($db);
    $garden = (int)$lot['node_id'];
    $db->createCommand()->update('world_node', ['settings_json' => '{"allow_sales":true}'], ['id' => $garden])->execute();
    $input = ['inventory_id' => (int)$lot['inventory_id']];
    $api->quoted("nodes/$garden/harvest-price", $input + ['price' => '2.0000']);
    $api->quoted("nodes/$garden/harvest-buy", $input + ['quantity' => 1], 'fresh-member');
    $api->quoted("nodes/$garden/harvest-withdraw", $input + ['quantity' => 2]);
    economyCheck((int)(new \yii\db\Query())->select('item_quantity')->from('craft_inventory')->where(['id' => $input['inventory_id']])->scalar($db)
        === (int)$lot['item_quantity'] - 3, 'one purchase and a withdrawal consume three units from the selected lot');
    $garden = $api->id('fixture-garden');
    $api->quoted("nodes/$garden/collect");
    $invoice = (int)(new \yii\db\Query())->from('economy_obligation')->where(['status' => 'pending'])->max('id', $db);
    $api->quoted("nodes/$garden/pay", ['obligation_id' => $invoice]);

    $api->publishProfile();
    $city = $api->city();
    $db->createCommand()->update('user', ['username' => 'bot'], ['id' => 9001])->execute();
    $db->createCommand()->update('persone', ['credit' => '5000.0000'], ['user_id' => 9001])->execute();
    $db->createCommand()->update('world_node', ['owner_user_id' => 9001], ['id' => $city])->execute();
    $policy = ['world_id' => $api->id('ablaki'), 'city_node_id' => $city, 'bot_user_id' => 9001];
    $db->createCommand()->insert('world_npc_policy', $policy + ['created_at' => time(), 'created_by' => 9001])->execute();
    $market = \common\modules\world\models\Command::run(9001, 'fixture-market-command', 'fixture.market', [],
        fn($op) => (new \common\modules\world\models\domain\NpcInfrastructure($db))->ensureMarket($policy, $op));
    $building = (int)$market['node_id'];
    $db->createCommand()->insert('world_presence', ['user_id' => 9004, 'node_id' => $building, 'revision' => 1,
        'seen_at' => time()])->execute();
    $pack = (int)(new \yii\db\Query())->select('id')->from('craft_storage')->where(['kind' => 'backpack', 'owner_user_id' => 9004])->scalar($db);
    $item = $api->supply('classic-stone', 2, 9004);
    $profile = \common\modules\world\models\domain\EconomyRuntime::current($db);
    $prices = \common\modules\world\models\domain\MarketPricing::unit(
        $profile['profile']['items']['classic-stone']['reference_price_cr'], $profile['raw_profile']['market']);
    foreach (['sell', 'buy'] as $side) {
        $lot = (int)(new \yii\db\Query())->from('craft_inventory')->where(['item_id' => $item])
            ->andWhere($side === 'sell' ? ['storage_id' => $pack] : ['storage_id' => $market['storage_id']])
            ->andWhere(['>', 'item_quantity', 0])->max('id', $db);
        $price = $prices[$side . '_cr'];
        $result = $api->direct("markets/$building/trade", ['direction' => $side, 'quantity' => 1,
            'inventory_id' => $lot, 'profile_version' => $profile['version'], 'unit_price_cr' => $price]);
        economyCheck($result->trade->direction === $side && $result->trade->total_cr === $price
            && $result->changed_node_ids === [$building, $city], 'trade matches the quoted side, unit price, market and settlement');
    }
};
