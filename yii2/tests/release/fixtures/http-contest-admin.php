<?php
/** Configuration for the privileged HTML page exercised by the loopback release suite. */
if (PHP_SAPI !== 'cli-server' || !isset($fixture) || !is_file($fixture . '/fixture.sqlite')) {
    http_response_code(404);
    return;
}

$admin = require $root . '/backend/config/main.php';
$app = new yii\web\Application([
    'id' => $admin['id'], 'basePath' => $admin['basePath'], 'runtimePath' => $fixture,
    'layout' => false, 'controllerNamespace' => $admin['controllerNamespace'],
    'modules' => ['user' => ['class' => dektrium\user\Module::class]],
    'components' => [
        'assetManager' => ['bundles' => false],
        'db' => require __DIR__ . '/http-fixture-db.php',
        'urlManager' => $admin['components']['urlManager'],
        'request' => ['scriptUrl' => '/index.php', 'cookieValidationKey' => 'local-release-suite'],
        'user' => ['identityClass' => common\models\user\User::class, 'enableSession' => false,
            'accessChecker' => new class implements yii\rbac\CheckAccessInterface {
                public function checkAccess($userId, $permissionName, $params = []) {
                    return (int)$userId === 1 && $permissionName === 'p-admin';
                }
            }],
    ],
]);
$app->user->setIdentity(new common\models\user\User(['id' => 1]));
$app->run();
