<?php
// The deployment pipes copy.php followed by this file into the running production PHP container.
set_exception_handler(static function (Throwable $e): void {
    // Drivers include rejected row contents in their error details. Keep those out of Actions logs.
    $message = $e instanceof PDOException ? 'SQLSTATE ' . $e->getCode() : $e->getMessage();
    fwrite(STDERR, 'PostgreSQL cutover failed: ' . $message . ' (line ' . $e->getLine() . ")\n");
    exit(1);
});
chdir('/web/yii2');
define('YII_ENV', 'prod');
define('YII_DEBUG', false);
require 'vendor/autoload.php';
require 'vendor/yiisoft/yii2/Yii.php';
require 'common/config/bootstrap.php';
require 'api/config/bootstrap.php';
$config = yii\helpers\ArrayHelper::merge(require 'common/config/main.php',
    getLocalConfig('common/config/main-local.php'), require 'api/config/main.php');
$db = Yii::createObject($config['components']['db']);
if ($db->driverName !== 'mysql' || $db->masters || $db->slaves) {
    throw new RuntimeException('Expected one production MariaDB source.');
}
$db->open();
$source = $db->pdo;
$source->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
$source->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
$source->exec('SET NAMES utf8mb4');
$password = json_decode(file_get_contents('common/config/postgresql-production.tmp'), true, 4, JSON_THROW_ON_ERROR)['password'];
$target = new PDO('pgsql:host=ablaki-pg-production;dbname=ablaki_production', 'ablaki_app', $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
copyMariaOnce($source, $target, 'ablaki', 'ablaki_production', getenv('CUTOVER_SHA'));
