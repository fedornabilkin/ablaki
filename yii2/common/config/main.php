<?php

use common\helpers\Env;
use common\models\user\User;
use common\modules\forum\Module;
use yii\redis\Cache;

$config = [
    'bootstrap' => [\common\services\user\FinancialMaintenanceBootstrap::class, \common\modules\world\modules\economy\models\domain\WalletMaintenanceBootstrap::class],
    'language' => 'ru-RU',
    'charset' => 'UTF-8',
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm' => '@vendor/npm-asset',
    ],
    'vendorPath' => dirname(__DIR__, 2) . '/vendor',
    'components' => [
        'db' => [
            'class' => 'yii\db\Connection',
            'dsn' => 'pgsql:host=' . getenv('PG_DB_HOST') . ';dbname=' . getenv('PG_DB_NAME'),
            'username' => getenv('PG_DB_USER'),
            'password' => getenv('PG_DB_PASSWORD'),
            'charset' => 'utf8',
            // Each web application has its own cache; CLI migrations cannot invalidate all of them.
            // Read the current schema on each request so newly migrated tables are immediately visible.
            'enableSchemaCache' => false,
        ],
        'cache' => [
            'class' => 'yii\caching\FileCache',
        ],
        'mailer' => [
            // dektrium/yii2-user 0.9.13 declares the old Yii adapter but uses
            // only Yii's MailerInterface. This component replaces it for all callers.
            // During the atomic test vendor exchange the previous checkout may still serve a request.
            'class' => class_exists(\yii\symfonymailer\Mailer::class) ? \yii\symfonymailer\Mailer::class : \yii\swiftmailer\Mailer::class,
            // Keep registration functional in environments without SMTP.
            // The transport can be replaced by deployment configuration later.
            'useFileTransport' => true,
        ],
        'redis' => [
            'class' => Cache::class,
            'keyPrefix' => 'blk:cache',
            'redis' => [
                'hostname' => Env::redisHost(),
                'port' => Env::redisPort(),
                'database' => Env::redisCacheDatabase(),
                'password' => Env::redisPassword(),
            ],
        ],
        'authManager' => [
            'class' => 'yii\rbac\DbManager',
        ],
        'formatter' => [
            'class' => 'yii\i18n\Formatter',
            'defaultTimeZone' => 'UTC',
            'timeZone' => 'Europe/Moscow',
        ],
    ],

    'modules' => [
        'world' => [
            'class' => \common\modules\world\Module::class,
            // Per-installation switches can be changed without restarting FPM or running entrypoint migrations.
            'flags' => is_file(__DIR__ . '/world-local.php') ? require __DIR__ . '/world-local.php' : [],
        ],
        'user' => [
            'class' => 'dektrium\user\Module',
            'enableFlashMessages' => false,
            'enableRegistration' => true,
            'modelMap' => [
                'User' => User::class,
            ],
        ],
        'exchange' => [
            'class' => \common\modules\exchange\Module::class,
        ],
        'games' => [
            'class' => \common\modules\games\Module::class,
        ],
        'forum' => [
            'class' => Module::class
        ],
    ],
];

foreach (glob(__DIR__ . '/components/*.php') as $file) {
    $componentName = str_replace('.php', '', basename($file));
    $config['components'][$componentName] = require $file;
}

return $config;
