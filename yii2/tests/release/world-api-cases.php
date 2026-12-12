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
    require_once __DIR__ . '/presence-api-cases.php';
    checkPresenceApiCases($db, 'craft-test', $siteId, $forestId, $freshUser);
    checkObjectRenameApiCases($db, 'craft-test');
    checkNotificationApiCases($db, 'craft-test');
} finally {
    Yii::$app = $app;
}
