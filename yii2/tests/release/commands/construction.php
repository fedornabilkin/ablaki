<?php

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $project = $api->buyHouse(['delivery' => 'construction', 'max_condition' => 1000,
        'materials' => [['item_id' => $api->supply('classic-stone'), 'quantity' => 1]]]);
    $id = $project->building_id;
    foreach (['pause' => 'paused', 'resume' => 'constructing', 'cancel' => 'cancelled'] as $action => $status) {
        $reply = $api->quoted("nodes/$id/construction-$action");
        $actual = (new \yii\db\Query())->from('world_construction')->where(['id' => $project->project_id])->one($db);
        economyCheck($actual['status'] === $status && $reply->changed_node_ids === [$id, $api->site], "construction $action keeps the same project");
    }
    economyCheck($reply->return_node_id === $api->site, 'cancellation returns to the construction site');

    $tree = new \common\modules\world\models\domain\WorldTree($db);
    $room = $tree->create(['node_type' => 'ROOM', 'code' => 'portable-case', 'slug' => 'portable-case', 'name' => 'Перенос',
        'parent_id' => $api->id('fixture-house'), 'portable' => 1, 'owner_user_id' => 9001], ['area' => 1]);
    $reason = ['reason' => 'Реконструкция'];
    $parent = $api->id('fixture-warehouse');
    $path = "nodes/{$room['id']}";
    $moved = $api->quoted("$path/move", ['parent_id' => $parent] + $reason);
    economyCheck($moved->node->parent_id === $parent && count($moved->changed_node_ids) === 3, 'moving invalidates both parents');
    $api->request("$path/archive-preview", $reason, 'second-member', 403);
    $archived = $api->quoted("$path/archive", $reason);
    economyCheck($archived->node->status === 'archived' && $archived->return_node_id === $parent
        && fixtureApiRequest('GET', "v1/world/$path", 'craft-test')[0] === 404, 'archiving returns the archived card');
};
