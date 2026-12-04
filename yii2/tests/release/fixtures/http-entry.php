<?php
// Router for the local PHP CLI server launched by deploy/tests/api-http.py.
$fixture = getenv('ABLAKIN_HTTP_FIXTURE');
if (PHP_SAPI !== 'cli-server' || !$fixture || !is_file($fixture . '/fixture.sqlite')) {
    http_response_code(404);
    return;
}

$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';
require $root . '/common/config/bootstrap.php';
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/referral-contest/index') {
    require __DIR__ . '/http-contest-admin.php';
    return;
}
$config = require $root . '/api/config/main.php';
$config['runtimePath'] = $fixture;
$config['extensions'] = [];
$config['components']['db'] = require __DIR__ . '/http-fixture-db.php';
$config['components']['cache'] = ['class' => yii\caching\ArrayCache::class];
$config['components']['request']['scriptUrl'] = '/index.php';
$config['modules']['user']['class'] = dektrium\user\Module::class;
foreach ([
    'exchange' => common\modules\exchange\Module::class, 'games' => common\modules\games\Module::class,
    'forum' => common\modules\forum\Module::class, 'world' => common\modules\world\Module::class,
] as $id => $class) {
    $config['modules'][$id] = ['class' => $class];
}
(new yii\web\Application($config))->run();
