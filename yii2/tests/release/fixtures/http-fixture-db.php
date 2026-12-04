<?php
/** Only included by the isolated HTTP router and its CLI fixture. */
$dsn = getenv('ABLAKIN_HTTP_TEST_DSN');
if (!$dsn) return ['class' => yii\db\Connection::class, 'dsn' => 'sqlite:' . $fixture . '/fixture.sqlite'];
if (!in_array($dsn, ['mysql:host=127.0.0.1;port=3306;dbname=ablakin_ci',
    'pgsql:host=127.0.0.1;port=5432;dbname=ablakin_ci'], true)) {
    throw new RuntimeException('An isolated loopback CI database is required.');
}
return ['class' => yii\db\Connection::class, 'dsn' => $dsn, 'username' => 'ablakin_ci', 'password' => 'ci-only-password'];
