<?php
/** Minimal active casino shared by game dispatch tests in disposable SQLite databases. */
function installCasinoFixture(\yii\db\Connection $db, array $visitors): void
{
    foreach ([
        'world_registry' => 'id INTEGER PRIMARY KEY, active_world_id INTEGER, schema_version INTEGER, world_read INTEGER',
        'world_npc_policy' => 'world_id INTEGER, site_node_id INTEGER, bot_user_id INTEGER, enabled INTEGER',
        'world_node' => 'id INTEGER PRIMARY KEY, root_id INTEGER, parent_id INTEGER, owner_user_id INTEGER, code TEXT, node_type TEXT, status TEXT, operational_status TEXT, condition INTEGER, settings_json TEXT',
        'world_node_closure' => 'ancestor_id INTEGER, descendant_id INTEGER',
        'world_player_health' => 'world_id INTEGER, user_id INTEGER, hp INTEGER',
        'world_presence' => 'user_id INTEGER PRIMARY KEY, node_id INTEGER, revision INTEGER',
    ] as $table => $columns) $db->createCommand('CREATE TABLE ' . $table . ' (' . $columns . ')')->execute();
    $db->createCommand()->insert('world_registry', ['id'=>1, 'active_world_id'=>1, 'schema_version'=>\common\modules\world\models\domain\WorldFlags::SCHEMA_VERSION, 'world_read'=>1])->execute();
    $db->createCommand("INSERT INTO world_npc_policy VALUES (1,20,4,1)")->execute();
    $db->createCommand()->insert('world_node', ['id'=>21, 'root_id'=>1, 'parent_id'=>20, 'owner_user_id'=>4, 'code'=>'npc-bot-casino', 'node_type'=>'BUILDING',
        'status'=>'active', 'operational_status'=>'active', 'condition'=>100, 'settings_json'=>'{"npc_role":"casino"}'])->execute();
    $db->createCommand("INSERT INTO world_node_closure VALUES (21,21)")->execute();
    foreach ($visitors as $id) $db->createCommand()->insert('world_presence', ['user_id' => $id, 'node_id' => 21, 'revision' => 1])->execute();
}
