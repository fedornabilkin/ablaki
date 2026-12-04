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
    // The production release runner also requires this existing activation receipt.
    // Test installations use PG_DB_PORT for the published host port.
    if (!is_file(dirname(__DIR__) . '/runtime/financial-maintenance/world-activation-verified.json')
        && getenv('PG_DB_HOST') !== 'ablaki-pg-production') {
        return $config;
    }
    $host = getenv('PG_DB_HOST');
    $port = filter_var(getenv('PG_DB_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    $name = getenv('PG_DB_NAME');
    $user = getenv('PG_DB_USER');
    $password = getenv('PG_DB_PASSWORD');
    if (!$port || !preg_match('/^[a-zA-Z0-9.:-]+$/D', (string)$host)
        || !preg_match('/^[a-zA-Z0-9_-]+$/D', (string)$name) || $user === false || $user === ''
        || $password === false || $password === '' || getenv('MYSQL_DB_HOST')) {
        throw new \RuntimeException('Invalid production PostgreSQL environment.');
    }
    $config['components']['db'] = [
        'class' => \yii\db\Connection::class,
        'dsn' => "pgsql:host=$host;port=$port;dbname=$name",
        'username' => $user,
        'password' => $password,
        'charset' => 'utf8',
        'enableSchemaCache' => false,
    ];
    return $config;
}

Yii::setAlias('@common', dirname(__DIR__));
Yii::setAlias('@api', dirname(__DIR__, 2) . '/api');
Yii::setAlias('@frontend', dirname(__DIR__, 2) . '/frontend');
Yii::setAlias('@backend', dirname(__DIR__, 2) . '/backend');
Yii::setAlias('@console', dirname(__DIR__, 2) . '/console');
