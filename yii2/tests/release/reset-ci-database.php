<?php
require_once __DIR__ . '/fixtures/database.php';
if (getenv('ABL_TEST_DSN') !== FIXTURE_POSTGRES) {
    throw new RuntimeException('Reset requires the dedicated loopback PostgreSQL fixture.');
}
$config = fixtureDatabase();
$db = new PDO($config['dsn'], $config['username'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ((int)$db->getAttribute(PDO::ATTR_SERVER_VERSION) !== 16) {
    throw new RuntimeException('The isolated ablakin_ci database must run PostgreSQL 16.');
}
$db->beginTransaction();
$db->exec('DROP SCHEMA public CASCADE');
$db->exec('CREATE SCHEMA public AUTHORIZATION CURRENT_USER');
$db->commit();
