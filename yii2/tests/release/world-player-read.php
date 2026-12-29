<?php
require_once __DIR__ . '/fixtures/database.php';
// Projection contracts only: an isolated in-memory fixture, no gameplay or production database.
defined('YII_ENABLE_ERROR_HANDLER') || define('YII_ENABLE_ERROR_HANDLER', false);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
Yii::setAlias('@common', dirname(__DIR__, 2) . '/common');
$app = new yii\console\Application(['id' => 'player-read-test', 'basePath' => dirname(__DIR__, 2),
    'components' => ['db' => fixtureDatabase()]]);
$db = $app->db;
foreach ([
    'craft_category (id INTEGER PRIMARY KEY, name TEXT)',
    'craft_skill (user_id INTEGER, category_id INTEGER, experience INTEGER)',
    'game_actor (id INTEGER PRIMARY KEY, user_id INTEGER, kind TEXT)',
    'profession (id INTEGER PRIMARY KEY, name TEXT)',
    'actor_profession (actor_id INTEGER, profession_id INTEGER, level INTEGER, xp INTEGER)',
    "world_node (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT, hierarchy_level INTEGER, root_id INTEGER, status TEXT DEFAULT 'active', visibility TEXT DEFAULT 'public', owner_user_id INTEGER)",
    'world_node_closure (ancestor_id INTEGER, descendant_id INTEGER, distance INTEGER, PRIMARY KEY (ancestor_id, descendant_id))',
    'world_mining_worker (user_id INTEGER, node_id INTEGER, last_seen_at INTEGER)',
    'world_build (id INTEGER PRIMARY KEY, node_id INTEGER, status TEXT)',
    'world_build_work (id INTEGER PRIMARY KEY, build_id INTEGER, ended_at INTEGER)',
    'world_builder (user_id INTEGER, work_id INTEGER)',
] as $schema) $db->createCommand('CREATE TABLE ' . $schema)->execute();
$db->createCommand("INSERT INTO craft_category VALUES (1, 'Дерево')")->execute();
$db->createCommand('INSERT INTO craft_skill VALUES (1,1,150),(2,1,900)')->execute();
$db->createCommand("INSERT INTO game_actor VALUES (1,1,'player'),(2,2,'player'),(3,1,'npc')")->execute();
$db->createCommand("INSERT INTO profession VALUES (1,'Исследователь')")->execute();
$db->createCommand('INSERT INTO actor_profession VALUES (1,1,2,50),(2,1,8,900),(3,1,99,999)')->execute();
$db->createCommand("INSERT INTO world_node (id, code, name) VALUES (10,'mine-10','Шахта')")->execute();
$db->createCommand('INSERT INTO world_mining_worker VALUES (1,10,1000)')->execute();
$db->createCommand("INSERT INTO world_build VALUES (1,10,'constructing'),(2,20,'constructing')")->execute();
$db->createCommand('INSERT INTO world_build_work VALUES (1,1,1000),(2,2,1000)')->execute();
$db->createCommand('INSERT INTO world_builder VALUES (1,1),(2,2)')->execute();
$reader = new common\modules\world\models\domain\WorldPlayerRead($db);
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks) { if (!$ok) throw new RuntimeException($message); $checks++; };
$state = $reader->overview(1);
$check($state['progression']['craft'] === [['name' => 'Дерево', 'level' => 2, 'xp' => 150]], 'craft belongs to the requested player');
$check($state['progression']['professions'] === [['name' => 'Исследователь', 'level' => 2, 'xp' => 50]], 'NPC and other players are excluded');
$check($state['progression']['extraction_work']['node_id'] === 10, 'mining projection is nested in progression');
$check($state['construction']['active'] === null && $reader->activeConstruction(2) === null, 'ended work is not active');
$check($reader->overview(3)['construction']['active'] === null && $reader->progression(3)['craft'] === [], 'new players have explicit empty and null states');
$db->createCommand('UPDATE world_build_work SET ended_at=1001 WHERE id=1')->execute();
$check($reader->activeConstruction(1) === null, 'completed work is not returned as active');

require dirname(__DIR__, 2) . '/console/world-migrations/m261130_120000_world_activity.php';
ob_start();
(new m261130_120000_world_activity(['db' => $db]))->up();
require dirname(__DIR__,2).'/console/world-migrations/m261202_020000_activity_display_mode.php';
(new m261202_020000_activity_display_mode(['db'=>$db]))->safeUp();
ob_end_clean();
$feed = new common\modules\world\models\domain\WorldActivity($db);
// A public chain through seven levels, a private sibling campsite, and a second world.
$paths = [8 => [1, 2, 3, 8], 9 => [1, 2, 3, 8, 9], 11 => [11]];
for ($id = 1; $id <= 7; $id++) $paths[$id] = range(1, $id);
foreach ($paths as $id => $path) {
    $db->createCommand()->insert('world_node', ['id' => $id, 'code' => "node-$id", 'name' => "Node $id", 'root_id' => $path[0],
        'hierarchy_level' => count($path), 'owner_user_id' => 1, 'visibility' => $id === 8 ? 'private' : 'public'])->execute();
    foreach (array_reverse($path) as $distance => $ancestor) {
        $db->createCommand()->insert('world_node_closure', ['ancestor_id' => $ancestor, 'descendant_id' => $id, 'distance' => $distance])->execute();
    }
}
$publish = static function (int $node, string $type, string $id, string $mode = 'ranked') use ($db, $feed) {
    $payload = ['activity' => $feed::context($db, $node, $mode)];
    $db->transaction(fn() => $feed->consume($payload, ['id' => $id, 'event_type' => $type, 'created_at' => time()]));
};
$publish(1, 'world.mining.completed', 'world-local');
$publish(4, 'world.construction.finished', 'camp');
$finish = ['id'=>'camp','event_type'=>'world.construction.finished','created_at'=>time(),'event_version'=>1];
$context = $feed::context($db, 4);
$db->transaction(fn() => $feed->consume(['activity'=>$context], $finish));
$check((new yii\db\Query())->from('world_activity')->where(['source_id'=>'camp','scope'=>'object'])->count('*', $db) == 1, 'completion replay preserves a single object row');
$sample = ['activity'=>$context,'actor'=>['name'=>'private'],'items'=>[['name'=>'secret']],'balance'=>'100'];
$db->transaction(fn() => $feed->consume($sample, ['id'=>'future','event_version'=>2] + $finish));
$check(!(new yii\db\Query())->from('world_activity')->where(['source_id'=>'future'])->exists($db), 'unknown completion schema cannot be published as v1');
$trial = $db->beginTransaction();
try {
    $db->transaction(fn() => $feed->consume($sample, ['id'=>'sample'] + $finish));
    $body = json_decode((new yii\db\Query())->select('payload_json')->from('world_activity')->where(['source_id'=>'sample'])->scalar($db), true);
    $expectedBody = ['version'=>1,'type'=>'world.construction.finished','server_time'=>$finish['created_at']]
        + array_intersect_key($context, array_flip(['node_id','node_name','world_id'])) + ['actor'=>null,'items'=>[]];
    ksort($expectedBody); ksort($body);
    $check($body === $expectedBody, 'v1 completion preserves the public projection and excludes private data');
} finally { $trial->rollBack(); }
$publish(6, 'world.construction.finished', 'room');
$publish(7, 'world.source.completed', 'source');
$publish(7, 'world.mining.completed', 'batch');
$publish(8, 'world.construction.finished', 'private-camp');
$publish(9, 'world.construction.finished', 'private-building');
$publish(11, 'world.construction.finished', 'other-world');
$primaryKey = $db->getQueryBuilder()->getColumnType('pk');
$db->createCommand('CREATE TABLE world_registry (id ' . $primaryKey . ', active_world_id INTEGER, schema_version INTEGER, world_read INTEGER)')->execute();
$db->createCommand()->insert('world_registry', ['id' => 1, 'active_world_id' => 1, 'schema_version' => common\modules\world\models\domain\WorldFlags::SCHEMA_VERSION, 'world_read' => 1])->execute();
$modes = $db->beginTransaction();
try {
    $publish(7,'world.mining.completed','forced','force');
    $publish(9,'world.mining.completed','private-forced','force');
    $publish(4,'world.construction.finished','local','local');
    $publish(7,'world.mining.completed','secret','mute');
    $public = $feed->history(0, 'chronicle', null);
    $expected = ['forced:object','batch:object','source:object','room:object','camp:object','world-local:object'];
    $check(array_column($public['items'], 'id') === $expected, 'guest chronicle includes all public ranks in the active world');
    $check(array_column($feed->history(1, 'chronicle', 9)['items'], 'id') === $expected, 'signing in or supplying a private node does not widen the public feed');
    $check(array_column($feed->history(0, 'chronicle', null, null, 0)['items'], 'id') === array_reverse($expected), 'socket replay uses the same public audience as guest history');
    $db->createCommand()->update('world_node', ['visibility'=>'private'], ['id'=>6])->execute();
    $check(array_column($feed->history(0,'chronicle',null)['items'], 'id') === ['camp:object','world-local:object'], 'hiding a parent hides its previously public descendants');
    $db->createCommand()->update('world_node', ['visibility'=>'public'], ['id'=>6])->execute();
    foreach ([1,2,3,4,5,6,7] as $node) {
        $page = $feed->history(2,'object',$node);
        $ids = array_column($page['items'],'id');
        $check(in_array('forced:object',$ids,true) && !in_array('private-forced:object',$ids,true)
            && !in_array('secret:object',$ids,true) && in_array('local:object',$ids,true) === ($node === 4),'per-event propagation at level '.$node);
        if ($node <= 3) {
            $sample = $page['spotlight'];
            $check($sample && in_array($sample['id'],['room:object','source:object','batch:object'],true)
                && !in_array($sample['id'],$ids,true) && $sample === $feed->history(2,'object',$node,null,$page['cursor'])['spotlight'],
                'sample respects audience and rank, and reconnects consistently at level '.$node);
        } else $check($page['spotlight'] === null,'no extra sample below city');
    }
    $check(in_array('secret:object',array_column($feed->history(1,'object',7)['items'],'id'),true)
        && !in_array('secret:object',array_column($feed->history(1,'object',1)['items'],'id'),true)
        && array_column($feed->history(1,'personal',null)['items'],'id') === ['secret:object']
        && !$feed->history(2,'personal',null)['items'],'mute belongs to the owner at the source and in their personal feed');
    $db->createCommand()->update('world_node',['owner_user_id'=>2],['id'=>7])->execute();
    $check(!$feed->history(1,'personal',null)['items'] && !$feed->history(2,'personal',null)['items'],'transferring an object does not transfer private history');
    $check($feed->history(2,'world',11)['spotlight'] === null && count($feed->history(2,'world',11)['items']) === 1,'no sample borrowed from another world');
} finally { $modes->rollBack(); }
$expected = [
    1 => ['camp' => 1, 'world-local' => 4],
    2 => ['camp' => 1],
    3 => ['room' => 2, 'camp' => 1],
    4 => ['room' => 2, 'camp' => 1],
    5 => ['source' => 3, 'room' => 2],
    6 => ['source' => 3, 'room' => 2],
    7 => ['batch' => 4, 'source' => 3],
];
foreach ($expected as $node => $events) {
    $scope = $node === 1 ? 'world' : 'object';
    $history = $feed->history(2, $scope, $node);
    $ids = array_map(fn($id) => $id . ':object', array_keys($events));
    $check(array_column($history['items'], 'id') === $ids && array_column($history['items'], 'rank') === array_values($events), "ranked history for level $node");
    $live = $feed->history(2, $scope, $node, null, 0);
    $check($live['items'] === array_reverse($history['items']), "ranked replay for level $node");
}
$ownerCity = $feed->history(1, 'object', 3);
$check(in_array('private-building:object', array_column($ownerCity['items'], 'id'), true), 'owner can see a private descendant');
$db->createCommand()->update('world_node', ['visibility' => 'public'], ['id' => 8])->execute();
$check(count($feed->history(2, 'object', 3)['items']) === 2, 'old private events stay private after opening the campsite');
$db->createCommand()->update('world_node', ['status' => 'archived'], ['id' => 6])->execute();
$check($feed->history(2, 'object', 5)['items'] === [], 'archived branch is excluded from parent history');
for ($i = 1; $i <= 32; $i++) {
    $publish(5, 'world.construction.finished', "build-$i");
    $publish(5, 'world.mining.completed', "mining-$i");
}
$first = $feed->history(2, 'object', 4);
$publish(5, 'world.construction.finished', 'new-build');
$second = $feed->history(2, 'object', 4, $first['next_cursor']);
$expectedIds = array_map(fn($i) => "build-$i:object", range(32, 1));
$expectedIds[] = 'camp:object';
$check(count($first['items']) === 30 && array_column(array_merge($first['items'], $second['items']), 'id') === $expectedIds,
    'pagination filters before the limit and preserves the snapshot');
$after = $feed->history(2, 'object', 4, null, $first['cursor']);
$check(array_column($after['items'], 'id') === ['new-build:object'], 'parent receives a new ranked descendant after the snapshot');

$payload = ['activity' => $feed::context($db, 5), 'body' => 'Draft story',
    'actor' => ['id' => 1, 'name' => 'demix', 'title' => 'Private title'],
    'items' => [['code' => 'stone', 'name' => 'Камень', 'quantity' => 2, 'description' => 'Draft description']]];
$source = ['id' => 'story-fixture', 'event_type' => 'world.source.completed', 'created_at' => 12345];
$db->transaction(fn() => $feed->consume($payload, $source));
$stored = (new yii\db\Query())->select('payload_json')->from('world_activity')->where(['source_id' => $source['id']])->scalar($db);
$fact = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
$check($fact === ['version' => 1, 'type' => $source['event_type'], 'server_time' => 12345, 'node_id' => 5,
    'world_id' => 1, 'node_name' => 'Node 5', 'actor' => ['id' => 1, 'name' => 'demix'],
    'items' => [['code' => 'stone', 'name' => 'Камень', 'quantity' => 2]]], 'only factual fields are written to the chronicle');

foreach ([
    '{{user}} (id INTEGER PRIMARY KEY, blocked_at INTEGER)',
    'persone (user_id INTEGER PRIMARY KEY)',
    'game_outbox (id TEXT PRIMARY KEY, event_type TEXT)',
    'game_notification (id ' . $primaryKey . ', user_id INTEGER, notification_type TEXT, source_event_id TEXT, title TEXT NOT NULL, body TEXT NOT NULL, created_at INTEGER, read_at INTEGER)',
    'notification_preference (user_id INTEGER, notification_type TEXT, channel TEXT, enabled INTEGER)',
] as $schema) $db->createCommand('CREATE TABLE ' . $schema)->execute();
$db->createCommand()->insert('user', ['id' => 1])->execute();
$module = new common\modules\world\Module('world', $app, ['flags' => ['world_read' => true]]);
$flags = new common\modules\world\models\domain\WorldFlags($db, $module);
$notices = new common\modules\world\models\domain\WorldNotifications($db, $flags);
$center = new common\modules\world\models\domain\NotificationCenter($db);
$event = ['id' => 'build-fixture', 'event_type' => 'world.construction.finished'];
$db->createCommand()->insert('game_outbox', $event)->execute();
for ($i = 0; $i < 2; $i++) $db->transaction(fn() => $notices->consume(['body' => 'Draft'], $event + ['user_id' => 1]));
$rows = (new yii\db\Query())->from('game_notification')->all($db);
$check(count($rows) === 1 && $rows[0]['title'] === '' && $rows[0]['body'] === '' && $rows[0]['source_event_id'] === $event['id'],
    'a retried delivery stores one reference and no wording');
$legacy = ['user_id' => 1, 'source_event_id' => 'legacy-build', 'notification_type' => 'construction',
    'title' => 'Старая запись', 'body' => 'Сохранённое сообщение', 'created_at' => 1];
$db->createCommand()->insert('game_outbox', ['id' => 'legacy-build', 'event_type' => $event['event_type']])->execute();
$db->createCommand()->insert('game_notification', $legacy)->execute();
$items = $center->listing(1, null)['items'];
$check($items[0]['body'] === $legacy['body'] && $items[1]['body'] === 'Постройка готова к использованию.', 'history preserves legacy copy and renders new facts');
$check($center->listing(2, null)['items'] === [], 'personal stories belong to the recipient');
$search = $center->page(1, 1, 'ГОТОВА', 'unread', 'construction');
$check($search['_meta']['totalCount'] === 1 && $search['items'][0]['title'] === $items[1]['title'], 'search matches the rendered notice only');
$check($center->page(1, 1, 'Сохранённое', 'all', '')['items'][0]['body'] === $legacy['body'], 'legacy wording stays searchable');
$read = $center->read(1, $items[1]['id']);
$check($read['item']['body'] === $items[1]['body'] && $read['item']['read_at'] !== null && $read['unread_count'] === 1, 'marking a fact-based notice read returns the same text');
$filtered = $center->page(1, 1, 'ГОТОВА', 'read', 'construction');
$check($filtered['items'] === [$read['item']] && $filtered['_meta']['totalCount'] === 1 && $filtered['unread_count'] === 1,
    'full inbox combines text, status and category and keeps the global badge count');
$check($center->page(2, 1, '', 'all', '')['items'] === [] && $center->page(1, 1, '', 'all', 'quest')['items'] === [],
    'full inbox isolates the recipient and category');
$check($center->page(1, 2, '', 'all', '')['items'] === [] && $center->page(1, 1, 'ГОТОВА', 'unread', '')['items'] === [],
    'full inbox paginates filtered rows and removes read notices from unread results');
$db->createCommand()->update('game_outbox', ['event_type' => 'world.future'], ['id' => $event['id']])->execute();
$fallback = $center->page(1, 1, 'новое уведомление', 'read', '')['items'];
$check(count($fallback) === 1 && $fallback[0]['title'] === 'Событие мира', 'the fallback for an unknown event is searchable');

$db->createCommand()->update('world_node', ['status' => 'active'], ['id' => 6])->execute();
$db->createCommand()->update('world_node', ['visibility' => 'private'], ['id' => 8])->execute();
$cursor = $feed->history(2, 'object', 7)['cursor'];
$ranks = ['world.construction.started' => 2, 'world.repair.started' => 4, 'world.building.repaired' => 3,
    'world.crop.dig' => 4, 'world.crop.sow' => 4, 'world.crop.harvested' => 3];
foreach ($ranks as $type => $rank) {
    foreach ([7, 9] as $node) {
        $event = ['id' => "$node/$type", 'event_type' => $type, 'created_at' => time()];
        $facts = ['activity' => $feed::context($db, $node)] + $payload;
        $db->transaction(fn() => $feed->consume($facts, $event));
        $db->transaction(fn() => $feed->consume($facts, $event));
    }
}
$local = $feed->history(2, 'object', 7, null, $cursor)['items'];
$check(count($local) === 6 && array_column($local, 'rank', 'type') === $ranks, 'all six local events replay once with their ranks');
foreach ($local as $event) {
    $crop = in_array($event['type'], ['world.crop.dig', 'world.crop.sow', 'world.crop.harvested'], true);
    $expectedActor = $crop ? ['id' => 1, 'name' => 'demix'] : null;
    $check($event['actor'] === $expectedActor && $event['items'] === [],
        $event['type'] . ' exposes only permitted actor fields and omits inventory');
}
$check(array_column($feed->history(2, 'object', 5, null, $cursor)['items'], 'type') === ['world.construction.started', 'world.building.repaired', 'world.crop.harvested'],
    'only milestones from a deeper node reach a building');
$check(array_column($feed->history(2, 'object', 3, null, $cursor)['items'], 'id') === ['7/world.construction.started:object']
    && $feed->history(2, 'world', 1, null, $cursor)['items'] === [], 'settlement hides private works and world hides routine activity');
$check(count($feed->history(1, 'object', 9, null, $cursor)['items']) === 6, 'the owner sees work on a private branch');
$cursor = $feed->history(2, 'object', 7)['cursor'];
foreach (['world.character.departed' => 9, 'world.character.arrived' => 7] as $type => $node) {
    $event = ['id' => $type, 'event_type' => $type, 'created_at' => time()];
    $facts = ['activity' => $feed::context($db, $node)] + $payload;
    $db->transaction(fn() => $feed->consume($facts, $event));
    $db->transaction(fn() => $feed->consume($facts, $event));
    $rows = $feed->history(1, 'object', $node, null, $cursor)['items'];
    $check(count($rows) === 1 && $rows[0]['type'] === $type && $rows[0]['rank'] === 4
        && $rows[0]['actor'] === ['id' => 1, 'name' => 'demix'] && $rows[0]['items'] === [], 'movement replays once with the public character name');
}
$db->createCommand()->update('world_node', ['visibility' => 'public'], ['id' => 8])->execute();
$check($feed->history(2, 'object', 9, null, $cursor)['items'] === []
    && $feed->history(2, 'object', 6, null, $cursor)['items'] === [], 'private departures stay private and arrivals stay local');
$db->createCommand()->update('world_node', ['visibility' => 'private'], ['id' => 8])->execute();
$repair = ['id' => 'notice-repair', 'event_type' => 'world.building.repaired'];
$db->createCommand()->insert('game_outbox', $repair)->execute();
$db->transaction(fn() => $notices->consume([], $repair + ['user_id' => 1]));
$check($center->count(1)['unread_count'] === 1, 'legacy repairs do not generate late alerts');
$db->transaction(fn() => $notices->consume(['activity' => $feed::context($db, 7)], $repair + ['user_id' => 1]));
$check($center->page(1, 1, 'Ремонт', 'unread', 'construction')['items'][0]['title'] === 'Ремонт завершён'
    && $center->count(2)['unread_count'] === 0, 'a completed repair alerts only its owner under the construction preference');
$db->createCommand()->insert('notification_preference', ['user_id' => 1, 'notification_type' => 'construction', 'channel' => 'in_app', 'enabled' => 0])->execute();
$unread = $center->count(1);
$db->transaction(fn() => $notices->consume(['activity' => $feed::context($db, 7)], ['id' => 'muted-repair', 'event_type' => 'world.building.repaired', 'user_id' => 1]));
$check($center->count(1) === $unread, 'muting construction also mutes repairs in the bell');
$cursor = $feed->history(2, 'world', 1)['cursor'];
foreach ([7, 9] as $node) {
    foreach (['world.build.hiring', 'world.repair.hiring', 'world.mine.stock-arrived', 'world.sale.listed'] as $type) {
        $facts = ['activity' => $feed::context($db, $node), 'labor_budget' => '6.0000', 'unit_price' => '2.5000',
            'resource' => ['code' => 'ore', 'name' => 'Руда', 'inventory_id' => 999], 'balance' => 99];
        $source = ['id' => "$node/$type", 'event_type' => $type, 'created_at' => time()];
        $db->transaction(fn() => $feed->consume($facts, $source));
    }
}
$world = $feed->history(2, 'world', 1, null, $cursor)['items'];
$check(array_column($world, 'type') === ['world.build.hiring', 'world.repair.hiring'] && $world[0]['labor_budget'] === '6.0000'
    && !isset($world[0]['unit_price']) && !isset($world[0]['resource']) && !isset($world[0]['balance']), 'world shows public work terms without private finances');
$settlement = $feed->history(2, 'object', 3, null, $cursor)['items'];
$check(count($settlement) === 4 && $settlement[2]['resource'] === ['code' => 'ore', 'name' => 'Руда']
    && !isset($settlement[2]['unit_price']) && $settlement[3]['unit_price'] === '2.5000'
    && array_unique(array_column($settlement, 'node_id')) === [7], 'stock and trade reach settlement observers with separate facts and exclude private branches');
$mealCursor = $feed->history(2, 'object', 3)['cursor'];
$meal = ['activity' => $feed::context($db, 5), 'resource' => ['code' => 'carrot', 'name' => 'Морковь'], 'unit_price' => '8.0000',
    'meal_code' => 'breakfast', 'starts_at' => 100, 'ends_at' => 200, 'wallet' => 'private'];
$serving = ['id' => 'first-breakfast', 'event_type' => 'world.canteen.serving', 'created_at' => 110];
$db->transaction(fn() => $feed->consume($meal, $serving));
$db->transaction(fn() => $feed->consume($meal, $serving));
$invitations = $feed->history(2, 'object', 3, null, $mealCursor)['items'];
$check(count($invitations) === 1 && $invitations[0]['rank'] === 2 && $invitations[0]['meal_code'] === 'breakfast' && $invitations[0]['unit_price'] === '8.0000'
    && $invitations[0]['ends_at'] === 200 && !isset($invitations[0]['wallet']) && $feed->history(2, 'world', 1, null, $mealCursor)['items'] === [], 'settlement receives one actionable meal invitation without publishing any private wallet facts');
$start = $feed->history(2, 'object', 3)['cursor'];
$publish(4, 'world.construction.started', 'public-build');
$page = $feed->history(2, 'object', 3, null, $start);
$check(($page['map_change'] ?? null) === ['version'=>1,'map_id'=>3,'revision'=>$start+1], 'new visible child invalidates exactly its parent map');
$check(!isset($feed->history(2, 'object', 2, null, $start)['map_change']), 'ancestor does not receive a map change');
$start = $page['cursor'];
$publish(8, 'world.construction.started', 'private-build');
$check(!isset($feed->history(2, 'object', 3, null, $start)['map_change']), 'hidden child is not advertised');
$check(isset($feed->history(1, 'object', 3, null, $start)['map_change']), 'owner sees their private placement');
$start = $feed->history(2, 'object', 3)['cursor'];
$buy = fn() => $feed->mapPurchased('test-buy', 3);
$db->transaction($buy);
$db->transaction($buy);
foreach ([1, 2] as $viewer) {
    $page = $feed->history($viewer, 'object', 3, null, $start);
    $check($page['items'] === [] && $page['cursor'] === $start+1 && $page['map_change'] === ['version'=>1,'map_id'=>3,'revision'=>$start+1], 'one committed purchase signal without details or story');
    $check(!isset($feed->history($viewer, 'object', 3, null, $page['cursor'])['map_change']), 'no replay past cursor');
}
$trial = $db->beginTransaction();
$feed->mapPurchased('rollback', 3);
$trial->rollBack();
$check(!isset($feed->history(2, 'object', 3, null, $start+1)['map_change']), 'rollback remains invisible');
$db->transaction(fn() => $feed->mapPurchased('private-buy', 8));
$db->createCommand()->update('world_node', ['visibility'=>'public'], ['id'=>8])->execute();
$check(!isset($feed->history(2, 'object', 8, null, $start)['map_change']), 'opening a branch does not publish private purchases');
$check(!isset($feed->history(2, 'object', 3, null, $start-1)['items'][0]), 'private placement stays private after opening');
echo "World player read: $checks checks passed.\n";
