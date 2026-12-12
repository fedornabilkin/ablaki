<?php
// The enclosing suite supplies a fully migrated disposable world with fixture member 9001.
require_once __DIR__ . '/api-response-contracts.php';
new yii\web\Application([
    'id' => 'api', 'basePath' => $yiiRoot . '/api', 'runtimePath' => $app->runtimePath,
    'vendorPath' => $yiiRoot . '/vendor', 'controllerNamespace' => 'api\\controllers',
    'bootstrap' => ['world'], 'container' => $apiConfig['container'],
    'modules' => [
        'user' => $apiConfig['modules']['user'] + ['class' => dektrium\user\Module::class],
        'world' => [
            'class' => common\modules\world\Module::class,
            'flags' => ['world_read' => true, 'world_write' => true, 'storage_v2' => true, 'economy_tick' => true],
        ],
    ],
    'components' => [
        'user' => ['class' => yii\web\User::class, 'identityClass' => CraftIdentity::class, 'enableSession' => false],
        'db' => $db, 'authManager' => $app->authManager,
        'request' => ['cookieValidationKey' => 'fixture', 'scriptFile' => __FILE__, 'scriptUrl' => '/index.php', 'hostInfo' => 'http://fixture.invalid'],
        'response' => ['class' => FixtureJsonResponse::class],
        'urlManager' => $apiConfig['components']['urlManager'],
        'cache' => ['class' => yii\caching\ArrayCache::class],
    ],
]);
try {
    runApiResponseContracts('world', 'craft-test');
    [$status, , $activity] = fixtureApiRequest('GET', 'v1/world/activity', 'craft-test', ['scope' => 'personal']);
    if ($status !== 200) throw new RuntimeException("Personal activity returned $status");
    checkApiJsonSchema($activity, 'object items:list cursor:integer', 'Personal activity');
    require_once __DIR__ . '/notification-api-cases.php';
    require_once __DIR__ . '/object-rename-api-cases.php';
    checkObjectRenameApiCases($db, 'craft-test');
    checkNotificationApiCases($db, 'craft-test');
    require_once $yiiRoot . '/console/world-migrations/m261031_120000_world_presence.php';
    require_once $yiiRoot . '/console/world-migrations/m261201_150000_world_travel.php';
    (new m261031_120000_world_presence(['db' => $db]))->up();
    (new m261201_150000_world_travel(['db' => $db]))->up();
    $presencePath = "v1/world/nodes/$siteId/presence";
    $users = ['view' => 'users', 'envelope' => '1'];
    $starter = (int)(new yii\db\Query())->select('starter_site_id')->from('world_membership')->where(['user_id' => $freshUser])->scalar($db);
    [$status, , $initial] = fixtureApiRequest('GET', "v1/world/nodes/$starter/presence", 'craft-test', $users);
    economyCheck($status === 200 && in_array($freshUser, array_column($initial->items, 'id'), true),
        'a member awaiting their first move appears at their starter site');
    $db->createCommand()->insert('world_presence', [
        'user_id' => 9001, 'node_id' => $forestId, 'revision' => 1, 'seen_at' => time() - 600,
    ])->execute();
    [$status, , $presence] = fixtureApiRequest('GET', $presencePath, 'craft-test');
    $counts = array_column($presence->items, 'count', 'node_id');
    economyCheck($status === 200 && $counts[$siteId] > 0 && !isset($presence->items[0]->username), 'ordinary presence refreshes only expose counts');
    [$status, , $list] = fixtureApiRequest('GET', $presencePath, 'craft-test', $users);
    economyCheck($status === 200 && $list->node_id === $siteId && $list->_meta->totalCount === $counts[$siteId]
        && in_array(9001, array_column($list->items, 'id'), true), 'presence list matches the counter including offline characters in visible children');
    $username = (new yii\db\Query())->select('username')->from('user')->where(['id' => 9001])->scalar($db);
    [$status, , $filtered] = fixtureApiRequest('GET', $presencePath, 'craft-test', $users + ['q' => strtoupper($username)]);
    economyCheck($status === 200 && (array)$filtered->items[0] === ['id' => 9001, 'username' => $username],
        'the list searches public usernames without exposing other user fields or routes');
    [$status] = fixtureApiRequest('GET', $presencePath, 'craft-test', $users + ['page' => '0']);
    economyCheck($status === 422, 'invalid presence list page is rejected');
    $db->createCommand()->update('world_presence', ['walk_arrives_at' => time() + 600], ['user_id' => 9001])->execute();
    [$status, , $moving] = fixtureApiRequest('GET', $presencePath, 'craft-test', $users);
    economyCheck($status === 200 && $moving->_meta->totalCount === $counts[$siteId] - 1
        && !in_array(9001, array_column($moving->items, 'id'), true), 'a character in transit is absent from the list');
    $db->createCommand()->update('world_presence', ['walk_arrives_at' => time() - 1], ['user_id' => 9001])->execute();
    $db->createCommand()->update('world_node', ['visibility' => 'private', 'owner_user_id' => 9002], ['id' => $forestId])->execute();
    [$status, , $hidden] = fixtureApiRequest('GET', $presencePath, 'craft-test', $users);
    economyCheck($status === 200 && !in_array(9001, array_column($hidden->items, 'id'), true), 'an invisible subtree is excluded from a public list');
    [$status] = fixtureApiRequest('GET', "v1/world/nodes/$forestId/presence", 'craft-test', $users);
    economyCheck($status === 404, 'an invisible object cannot be queried directly');
    $players = $positions = [];
    foreach (range(91001, 91021) as $id) {
        $players[] = [$id, 'Visitor' . $id];
        $positions[] = [$id, $siteId, 1, time()];
    }
    $db->createCommand()->batchInsert('user', ['id', 'username'], $players)->execute();
    $db->createCommand()->batchInsert('world_presence', ['user_id', 'node_id', 'revision', 'seen_at'], $positions)->execute();
    [$status, , $last] = fixtureApiRequest('GET', $presencePath, 'craft-test', $users + ['q' => 'Visitor', 'page' => '2']);
    economyCheck($status === 200 && $last->_meta->totalCount === 21 && $last->_meta->pageCount === 2
        && array_column($last->items, 'id') === [91001], 'presence list pages have a stable order and filtered totals');
} finally {
    Yii::$app = $app;
}
