<?php

use common\modules\world\models\Node;
use common\modules\world\models\domain\{AutomationElixir, NpcCanteen, NpcInfrastructure, WorldFood};

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $site = $api->site;
    $token = 'fresh-member';
    $point = ['x' => 1, 'y' => 0];
    $api->quoted("nodes/$site/map-explore", $point + ['top_up' => false], $token);
    $api->quoted("nodes/$site/map-buy", ['cells' => [$point], 'top_up' => true], $token);
    $api->supply('world-explorer-elixir', 1, 9004);
    $edge = ['x' => 2, 'y' => 0];
    $explored = $api->quoted("nodes/$site/map-explore", $edge + ['top_up' => false, 'use_elixir' => true], $token);
    economyCheck($explored->cell->x === 2 && $explored->cell->state === 'discovered', 'the elixir explores the next ring without purchasing it');
    $rename = ['expected_name' => Node::requireOne($site)->name, 'name' => 'Западная стоянка'];
    $label = $api->direct("objects/$site/rename", $rename);
    economyCheck($label->node->name === $rename['name'] && in_array($api->city(), $label->changed_node_ids, true), 'the parent sees the new site name');

    $api->supply('world-cooked-carrot', 2, 9004);
    $food = ['code' => 'world-cooked-carrot', 'health_revision' => WorldFood::state($db, 9004)['revision']];
    $meal = $api->direct('economy/food', $food);
    economyCheck($meal->health->revision === $food['health_revision'] + 1
        && $api->request('economy/food', $food, $token, 409, 'fixture-stale-food')->code === 'HEALTH_CHANGED',
        'eating advances the health revision and does not consume another portion on retry');

    $api->manager('p-admin');
    $api->publishProfile();
    $db->createCommand()->insert('user', ['id' => 9051, 'username' => 'bot'])->execute();
    $db->createCommand()->insert('persone', ['id' => 9051, 'user_id' => 9051, 'credit' => '5000.0000', 'balance' => '0.0000'])->execute();
    (new NpcInfrastructure($db))->install(9001);
    $node = (int)NpcCanteen::place($db)['id'];
    $db->createCommand()->insert('world_presence', ['user_id' => 9004, 'node_id' => $node, 'revision' => 1, 'seen_at' => time()])->execute();
    $offer = AutomationElixir::offer($db, $node);
    $elixir = $api->direct('economy/buy-elixir', ['node_id' => $node, 'unit_price' => $offer['unit_price']]);
    economyCheck($elixir->paid_cr === $offer['unit_price'] && $elixir->quantity === 1, 'exactly one dose at the displayed price');
};
