<?php

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $site = $api->site;
    $body = ['direct_deploy' => false, 'end_lodging' => false];
    $db->createCommand()->insert('game_actor', ['user_id' => 9001, 'kind' => 'player'])->execute();
    foreach (['claim', 'deploy', 'lodge', 'leave', 'fold'] as $action) {
        $result = $api->quoted("nodes/$site/shelter-$action", $body);
        economyCheck(in_array($site, $result->changed_node_ids, true), "$action updates the campsite");
    }
    $deployment = (new \yii\db\Query())->from('world_shelter_deployment')->where(['plot_id' => $site])->one($db);
    $instance = (int)(new \yii\db\Query())->select('instance_id')->from('world_starter_grant')->where(['user_id' => 9001])->scalar($db);
    $folded = (new \yii\db\Query())->from(['i' => 'craft_equipment_instance'])->innerJoin(['s' => 'craft_inventory'], 's.id=i.inventory_id')
        ->innerJoin(['b' => 'craft_storage'], 'b.id=s.storage_id')->where(['i.id' => $instance, 'b.kind' => 'backpack'])->one($db);
    economyCheck($deployment['ended_at'] && $instance === (int)$deployment['instance_id']
        && (int)$folded['durability'] <= (int)$deployment['durability_at_start'], 'folding returns the same instance and preserves wear');
    economyCheck($api->request("nodes/$site/shelter-claim-preview", $body, 'craft-test', 409)->code === 'SHELTER_ALREADY_CLAIMED',
        'a new key cannot claim a second free shelter');
};
