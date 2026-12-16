<?php

use yii\db\Query;

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $home = $api->buyHouse();
    $id = $home->building_id;
    $path = "nodes/$id";
    $building = (new Query())->from('world_building')->where(['node_id' => $id]);
    foreach (['pause' => 'paused', 'resume' => 'active'] as $action => $status) {
        $result = $api->quoted("$path/building-$action", [], 'craft-test');
        economyCheck(in_array($home->room_id, $result->changed_node_ids, true)
            && $building->one($db)['operational_status'] === $status, "building $action updates its room once");
    }
    $offer = $api->houseOffer(['name' => 'Договор', 'repair_for_existing' => true,
        'repair' => ['full_price' => '2.0000', 'materials' => [['item_id' => $api->supply('classic-stone'), 'quantity' => 1]]]]);
    $api->quoted("$path/repair-contract", ['offer_id' => $offer], 'craft-test');
    $api->fund($id, 9001, '1');
    $db->createCommand()->update('world_building', ['condition' => 50], ['node_id' => $id])->execute();
    $api->quoted("$path/building-repair", [], 'craft-test');
    economyCheck((int)$building->one($db)['condition'] === 100, 'the signed contract restores the purchased house');
    $done = $api->quoted("$path/demolish", [], 'craft-test');
    economyCheck($done->return_node_id === $api->site, 'demolition returns to the original plot');
};
