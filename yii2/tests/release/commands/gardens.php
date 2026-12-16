<?php

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $city = $api->city();
    $api->quoted("nodes/$city/garden-publish", ['name' => 'Общий огород', 'price' => '2.0000', 'base_price' => '1.0000']);
    $member = $api->quoted('onboarding/join', ['settlement_id' => $city], 'second-member', 'onboarding/preview');
    $site = $member->node->id;
    $buy = $api->quoted("nodes/$site/garden-buy", ['top_up' => true], 'second-member');
    $garden = (int)(new \yii\db\Query())->select('node_id')->from('world_garden_purchase')->where(['operation_id' => $buy->operation_id])->scalar($db);
    $api->quoted("nodes/$garden/garden-expand", ['quantity' => 2, 'top_up' => true], 'second-member');
    economyCheck(in_array($garden, $buy->changed_node_ids, true) && (int)(new \yii\db\Query())->from('world_bed')
        ->where(['garden_node_id' => $garden, 'unlocked' => 1])->count('*', $db) === 3, 'one purchase and two additional beds');
    $api->quoted("nodes/$city/garden-withdraw");
    $crop = ['name' => 'Морковь', 'code' => 'case_carrot', 'reason' => 'Проверка условий', 'grow_seconds' => 600,
        'seed_item_id' => $api->supply('world-carrot-seed'), 'yield_item_id' => $api->supply('world-carrot'),
        'seed_quantity' => 1, 'yield_quantity' => 3, 'water_quantity' => 0, 'water_interval_seconds' => 0];
    $published = $api->quoted('crops/publish', $crop);
    economyCheck($published->crop_id > 0 && $published->crop_revision_id > 0 && $published->changed_node_ids === [],
        'publishing creates one revision without invalidating existing plots');
};
