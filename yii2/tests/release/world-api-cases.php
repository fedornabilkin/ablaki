<?php
// The enclosing suite supplies a fully migrated disposable world with fixture member 9001.
require_once __DIR__ . '/api-response-contracts.php';
new yii\web\Application([
    'id' => 'api', 'basePath' => $yiiRoot . '/api', 'runtimePath' => $app->runtimePath,
    'vendorPath' => $yiiRoot . '/vendor', 'controllerNamespace' => 'api\\controllers',
    'bootstrap' => ['world'], 'container' => $apiConfig['container'],
    'modules' => ['world' => ['class' => common\modules\world\Module::class,
        'flags' => ['world_read' => true, 'world_write' => true, 'storage_v2' => true, 'economy_tick' => true]]],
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
    $notificationTx = $db->beginTransaction();
    try {
        $headers = ['Idempotency-Key' => 'fixture-notifications-read-all'];
        [$status, , $read] = fixtureApiRequest('POST', 'v1/notifications/read-all', 'craft-test', [], [], $headers);
        if ($status !== 200) throw new RuntimeException("Read-all returned $status");
        checkApiJsonSchema($read, 'object read_count:integer through_id:integer unread_count:integer', 'Read-all');
        [$status, , $retry] = fixtureApiRequest('POST', 'v1/notifications/read-all', 'craft-test', [], [], $headers);
        if ($status !== 200 || $retry != $read) throw new RuntimeException('Read-all replay changed its response');
    } finally {
        $notificationTx->rollBack();
    }
} finally {
    Yii::$app = $app;
}
