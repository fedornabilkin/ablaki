<?php

use yii\db\Query;

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    if ($api->forest === null) {
        $house = $api->buyHouse(['area' => 3, 'expansion_limit' => 2, 'expansion_base_price' => '1.0000']);
        $expand = ['quantity' => 1, 'top_up' => true];
        $path = "nodes/$house->room_id/equipment-expand";
        $api->quoted($path, $expand);
        economyCheck($api->request("$path-preview", $expand, 'craft-test', 422)->code === 'EXPANSION_LIMIT',
            'another purchase cannot exceed the room limit');
        return;
    }
    $warehouse = $api->id('fixture-warehouse');
    $api->quoted("nodes/$warehouse/warehouse-expand", ['top_up' => true]);
    $pack = $api->pack(9001);
    $db->createCommand()->update('persone', ['credit' => '5000.0000'], ['user_id' => 9001])->execute();
    $state = worldRead("economy/storage/$pack", 'craft-test');
    $plan = $state->options[0];
    $purchase = $api->quoted("economy/storage/$pack/expand", ['code' => $plan->code]);
    economyCheck($purchase->capacity_after === $state->capacity + $plan->slots && $purchase->paid_cr === $plan->price_cr
        && (int)(new Query())->select('permanent_slots')->from('craft_capacity')->where(['user_id' => 9001])->scalar($db) === $purchase->capacity_after, 'the paid package adds the quoted slots once');
    $node = $api->forest;
    $db->createCommand()->update('world_node', ['code' => 'npc-public-dump', 'plot_kind' => 'dump', 'visibility' => 'public'], ['id' => $node])->execute();
    foreach ([9004, 9001] as $user) {
        $db->createCommand()->insert('world_presence', ['user_id' => $user, 'node_id' => $node, 'revision' => 1, 'seen_at' => time()])->execute();
    }
    $item = $api->supply('classic-stone', 2, 9004);
    $slot = (new Query())->from('craft_inventory')->where(['storage_id' => $api->pack(), 'item_id' => $item])->one($db);
    $stale = ['inventory_id' => (int)$slot['id'], 'revision' => (int)$slot['revision'] + 1, 'quantity' => 1];
    economyCheck($api->request("nodes/$node/ground-drop", $stale, 'fresh-member', 409, 'fixture-stale-ground')->code === 'GROUND_CHANGED',
        'a stale slot cannot discard a different item');
    $api->direct("nodes/$node/ground-drop", ['inventory_id' => (int)$slot['id'], 'revision' => (int)$slot['revision'], 'quantity' => 1]);
    $dropped = (new Query())->from(['g' => 'world_ground_item'])->innerJoin(['i' => 'craft_inventory'], 'i.id=g.inventory_id')->where(['g.node_id' => $node])->one($db);
    $pick = ['inventory_id' => (int)$dropped['inventory_id'], 'quantity' => 1, 'revision' => (int)$dropped['revision']];
    $api->direct("nodes/$node/ground-pick", $pick, 'craft-test');
    economyCheck($api->request("nodes/$node/ground-pick", $pick, 'fresh-member', 409, 'fixture-second-ground')->code === 'GROUND_CHANGED',
        'only one player can recover the same dropped item');
};
