<?php

use yii\db\Query;

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $path = "nodes/$api->site";
    $body = ['direct_deploy' => false, 'end_lodging' => false];
    $claim = $api->quoted("$path/shelter-claim", $body, 'fresh-member');
    $instance = (int)(new Query())->select('instance_id')->from('world_starter_grant')->where(['operation_id' => $claim->operation_id])->scalar($db);
    $db->createCommand()->update('craft_equipment_instance', ['durability' => 1], ['id' => $instance])->execute();
    $api->supply('classic-log', 5, 9004);
    $api->supply('classic-fibre', 4, 9004);
    $api->quoted("$path/shelter-repair", $body, 'fresh-member');
    $bag = $api->pack();
    $recipe = (int)(new Query())->select('id')->from('craft_recipe')->where(['code' => 'classic-stick'])->scalar($db);
    $api->quoted('workspace/craft', ['node_id' => $api->site, 'recipe_id' => $recipe, 'quantity' => 2, 'source_storage_ids' => [$bag],
        'output_storage_id' => $bag, 'equipment_instance_ids' => [], 'use_object_budget' => false], 'fresh-member', 'workspace/preview');

    foreach (['classic-chest' => 1, 'classic-plank' => 8, 'classic-nails' => 8, 'classic-saw' => 1, 'classic-bench' => 1] as $code => $quantity) {
        $api->supply($code, $quantity);
    }
    $bench = (new Query())->select(['i.id', 'instance' => 'e.id'])->from(['i' => 'craft_inventory'])
        ->innerJoin(['e' => 'craft_equipment_instance'], 'e.inventory_id=i.id')->innerJoin(['t' => 'craft_item'], 't.id=i.item_id')
        ->where(['t.code' => 'classic-bench', 'i.user_id' => 9001])->one($db);
    $placement = (int)(new Query())->select('id')->from('craft_storage')->where(['kind' => 'placement', 'node_id' => $api->id('fixture-house')])->scalar($db);
    $api->quoted('storage/transfer', ['source_storage_id' => $api->pack(9001), 'destination_storage_id' => $placement,
        'inventory_id' => (int)$bench['id'], 'position' => 1, 'quantity' => 1, 'instance_id' => (int)$bench['instance']]);
    $inner = (new Query())->from('craft_storage')->where(['kind' => 'chest', 'owner_user_id' => 9001])->one($db);
    $inventory = (int)$inner['container_inventory_id'];
    $storage = (int)$inner['id'];
    $water = $api->supply('classic-water');
    $pack = $api->pack(9001);
    $row = (int)(new Query())->select('id')->from('craft_inventory')->where(['storage_id' => $pack, 'item_id' => $water])->scalar($db);
    $api->quoted('storage/transfer', ['source_storage_id' => $pack, 'destination_storage_id' => $storage,
        'inventory_id' => $row, 'position' => 1, 'quantity' => 2, 'instance_id' => null]);

    $db->createCommand()->update('craft_container', ['durability' => 0], ['id' => $inventory])->execute();
    $repair = ['storage_id' => $storage, 'container_inventory_id' => $inventory];
    $quote = $api->request('storage/chest-repair-preview', $repair, 'craft-test');
    $planks = (int)(new Query())->select('id')->from('craft_item')->where(['code' => 'classic-plank'])->scalar($db);
    $material = ['item_id' => $planks, 'storage_id' => $pack];
    $db->createCommand()->update('craft_inventory', ['item_quantity' => 7], $material)->execute();
    $changed = $api->request('storage/chest-repair', $repair + ['quote_id' => $quote->quote_id, 'request_key' => 'fixture-stale-chest',
        'expected_revisions' => (array)$quote->expected_revisions], 'craft-test', 409);
    economyCheck($changed->code === 'REPAIR_CHANGED', 'a real change in available materials still invalidates the repair');
    $api->quoted('storage/chest-repair', $repair);
    $fixed = (new Query())->from('craft_container')->where(['id' => $inventory])->one($db);
    economyCheck($fixed['durability'] === $fixed['max_durability']
        && (int)(new Query())->from('craft_inventory')->where(['item_id' => $water, 'storage_id' => $storage])->sum('item_quantity', $db) === 2,
        'repair restores the selected chest with its contents intact');

    $garden = $api->id('fixture-garden');
    $db->createCommand()->update('world_node', ['status' => 'archived'], ['id' => $garden])->execute();
    $lot = (int)(new Query())->from(['i' => 'craft_inventory'])->innerJoin(['s' => 'craft_storage'], 's.id=i.storage_id')
        ->where(['s.identity_key' => "harvest:garden:$garden"])->andWhere(['>', 'i.item_quantity', 0])->max('i.id', $db);
    $api->quoted('storage/recover', ['inventory_id' => $lot], 'craft-test', 'storage/recovery-preview');
};
