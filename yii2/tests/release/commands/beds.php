<?php

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $bed = $api->id('fixture-bed-1');
    $path = "beds/$bed";
    $api->supply('world-shovel');
    $api->supply('world-carrot-seed', 2);
    $api->supply('classic-water', 2);
    $revision = (int)(new \yii\db\Query())->from('world_crop_revision')->where(['status' => 'published'])->min('id', $db);
    $sow = ['crop_revision_id' => $revision];
    $api->quoted("$path/dig");
    $cancelled = $api->quoted("$path/sow", $sow);
    economyCheck($api->quoted("$path/cancel")->cycle_id === $cancelled->cycle_id, 'cancel only closes the selected crop');
    $api->quoted("$path/dig");
    $cycle = $api->quoted("$path/sow", $sow)->cycle_id;
    $db->createCommand()->update('world_crop_cycle', ['water_due_at' => time() - 3], ['id' => $cycle])->execute();
    $water = $api->quoted("$path/water");
    $db->createCommand()->update('world_crop_cycle', ['ready_at' => time() - 2], ['id' => $cycle])->execute();
    $harvest = $api->quoted("$path/harvest");
    economyCheck($water->cycle_id === $cycle && $cycle !== $cancelled->cycle_id && $harvest->cycle_id === $cycle
        && $harvest->changed_node_ids === [$bed, $api->id('fixture-garden')], 'only the watered cycle yields a harvest');
};
