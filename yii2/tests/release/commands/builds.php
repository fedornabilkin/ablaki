<?php

use common\modules\world\models\NodeTemplate;
use common\modules\world\models\domain\EconomyConstruction;

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $template = NodeTemplate::requireOne(['code' => 'forest-plot']);
    $body = ['parent_id' => $api->site, 'template_id' => (int)$template->id, 'name' => 'Пробный лес',
        'labor_budget' => '2', 'top_up' => true, 'terms_digest' => EconomyConstruction::terms($template)['terms_digest']];
    $api->request('builds', ['terms_digest' => str_repeat('0', 64)] + $body, 'fresh-member', 409, 'fixture-old-template');
    $created = $api->direct('builds', $body);
    $id = $created->build->id;
    $path = "builds/$id";
    economyCheck($created->node->parent_id === $api->site && $created->node->id === $created->build->node_id
        && $created->changed_node_ids === [$created->node->id], 'new project and object share the same parent and identity');
    $settings = ['expected_name' => $body['name'], 'name' => 'Общий лес', 'labor_budget' => '4', 'top_up' => true];
    $api->request("$path/settings", $settings, 'craft-test', 403, 'fixture-foreign-build');
    $saved = $api->direct("$path/settings", $settings);
    economyCheck($saved->node->name === $settings['name'] && $saved->build->id === $id && $saved->build->labor_budget === "4.0000",
        'only the owner can update the name and increase the budget');
    $cancelled = $api->direct("$path/cancel");
    economyCheck($cancelled->build->status === 'cancelled' && $cancelled->return_node_id === $api->site
        && $cancelled->build->result->released_cr === "4.0000" && $cancelled->build->result->material_refund_percent === 70 && !isset($cancelled->node), 'cancellation returns to the parent');
    $db->createCommand()->update('world_node', ['condition' => 1000], ['id' => $api->forest])->execute();
    $repair = $api->direct("objects/$api->forest/repair");
    economyCheck($api->request("objects/$api->forest/repair", [], "fresh-member", 409, "fixture-other-repair")->code === "REPAIR_ALREADY_STARTED", "another key cannot start a second repair");
    $db->createCommand()->insert('world_presence', ['user_id' => 9004, 'node_id' => $api->forest, 'revision' => 1, 'seen_at' => time()])->execute();
    $path = "builds/{$repair->build->id}";
    $session = $api->direct("$path/start");
    $past = time() - 180;
    $db->createCommand()->update('world_build_work', ['started_at' => $past, 'accounted_at' => $past,
        'last_seen_at' => $past], ['id' => $session->work->id])->execute();
    $pulse = $api->direct("$path/heartbeat");
    economyCheck($repair->node->id === $api->forest && $pulse->build->id === $repair->build->id
        && $pulse->work->seconds === min($repair->build->required_seconds, 60) && $pulse->work->seconds === $pulse->build->worked_seconds,
        'repair and its heartbeat share one project and credit the last minute once');
};
