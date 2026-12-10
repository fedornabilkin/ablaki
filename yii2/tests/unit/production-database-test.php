<?php

require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
require dirname(__DIR__, 2) . '/common/config/bootstrap.php';

$base = ['components' => ['db' => ['dsn' => 'previous'], 'cache' => ['class' => 'cache']]];
putenv('MYSQL_DB_HOST');
putenv('PG_DB_HOST=postgres');
if (productionDatabaseConfig($base) !== $base) {
    throw new RuntimeException('Unexpected override for the test installation.');
}
foreach (['HOST' => 'ablaki-pg-production', 'PORT' => '6543', 'NAME' => 'example', 'USER' => 'example_user',
          'PASSWORD' => 'test-only'] as $name => $value) {
    putenv("PG_DB_$name=$value");
}
$config = productionDatabaseConfig($base);
$db = $config['components']['db'];
if ($db['dsn'] !== 'pgsql:host=ablaki-pg-production;port=6543;dbname=example'
    || $db['username'] !== 'example_user' || $db['password'] !== 'test-only'
    || $config['components']['cache'] !== $base['components']['cache']) {
    throw new RuntimeException('Production DB must use all five environment variables.');
}
foreach (['MYSQL_DB_HOST=old', 'PG_DB_PORT=99999', 'PG_DB_PASSWORD'] as $invalid) {
    putenv($invalid);
    try {
        productionDatabaseConfig($base);
    } catch (RuntimeException $expected) {
        putenv('MYSQL_DB_HOST');
        putenv('PG_DB_PORT=6543');
        continue;
    }
    throw new RuntimeException('Invalid environment accepted.');
}
