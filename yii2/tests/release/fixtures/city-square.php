<?php
/** Pre-upgrade unified object columns used by placement, on the real foundation and map schema. */
$m = new yii\db\Migration(['db' => $db]);
foreach (['label' => 'varchar(120)', 'template_id' => 'integer', 'hierarchy_level' => 'integer',
    'settlement_kind' => 'varchar(32)', 'plot_kind' => 'varchar(32)', 'settings_json' => 'text',
    'condition' => 'integer', 'max_condition' => 'integer', 'map_width' => 'integer DEFAULT 5',
    'map_height' => 'integer DEFAULT 5', 'map_origin_x' => 'integer DEFAULT -2', 'map_origin_y' => 'integer DEFAULT -2'] as $name => $type) {
    $m->addColumn('world_node', $name, $type);
}
foreach (['name' => 'varchar(120)', 'hierarchy_level' => 'integer', 'enabled' => 'integer', 'player_buildable' => 'integer',
    'defaults_json' => 'text', 'materials_json' => 'text', 'build_seconds' => 'integer DEFAULT 60'] as $name => $type) {
    $m->addColumn('world_template', $name, $type);
}
$m->createTable('world_template_parent', ['template_id' => 'integer', 'parent_template_id' => 'integer', 'PRIMARY KEY (template_id, parent_template_id)']);
$m->createTable('craft_meta', ['id' => 'integer PRIMARY KEY']);
$m->insert('craft_meta', ['id' => 1]);
$m->insert('world_template', ['code' => 'city', 'kind' => 'SETTLEMENT', 'hierarchy_level' => 3]);
$template = (int)$db->getLastInsertID();
foreach ([['world', 'WORLD', null], ['north-city', 'SETTLEMENT', 'city'], ['north-village', 'SETTLEMENT', 'city'],
    ['village', 'SETTLEMENT', 'village'], ['south-city', 'SETTLEMENT', 'city']] as [$code, $type, $kind]) {
    $m->insert('world_node', ['code' => $code, 'slug' => $code, 'name' => $code, 'node_type' => $type,
        'root_id' => $rootId ?? null, 'parent_id' => $rootId ?? null, 'template_id' => $kind ? $template : null,
        'depth' => $kind ? 2 : 0, 'hierarchy_level' => $kind ? 3 : 1, 'settlement_kind' => $kind, 'created_at' => 1, 'updated_at' => 1]);
    $node = (int)$db->getLastInsertID();
    $m->insert('world_node_closure', ['ancestor_id' => $node, 'descendant_id' => $node, 'distance' => 0]);
    if (isset($rootId)) $m->insert('world_node_closure', ['ancestor_id' => $rootId, 'descendant_id' => $node, 'distance' => 1]);
    else $rootId = $node;
}
$m->update('world_registry', ['active_world_id' => $rootId], ['id' => 1]);
