<?php

// todo remove this function
function getLocalConfig(string $path): array
{
    if (file_exists($path)) {
        return require $path;
    }
    return [];
}

// Applied after all per-application overrides, including the console used by cron.
function productionDatabaseConfig(array $config): array
{
    $dir = __DIR__;
    if (is_file($dir . '/postgresql-cutover.pending')) {
        if (PHP_SAPI === 'cli') {
            throw new \RuntimeException('Database maintenance in progress.');
        }
        http_response_code(503);
        header('Retry-After: 60');
        exit('Database maintenance in progress.');
    }
    if (is_file($dir . '/postgresql-production.json')) {
        $credentials = json_decode(file_get_contents($dir . '/postgresql-production.json'), true, 4, JSON_THROW_ON_ERROR);
        $config['components']['db'] = [
            'class' => \yii\db\Connection::class,
            'dsn' => 'pgsql:host=ablaki-pg-production;dbname=ablaki_production',
            'username' => 'ablaki_app',
            'password' => $credentials['password'],
            'charset' => 'utf8',
            'enableSchemaCache' => false,
        ];
    }
    return $config;
}

Yii::setAlias('@common', dirname(__DIR__));
Yii::setAlias('@api', dirname(__DIR__, 2) . '/api');
Yii::setAlias('@frontend', dirname(__DIR__, 2) . '/frontend');
Yii::setAlias('@backend', dirname(__DIR__, 2) . '/backend');
Yii::setAlias('@console', dirname(__DIR__, 2) . '/console');
