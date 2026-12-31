<?php
// Run inside the existing PHP service. Only the checked migrations come from the archive.
define('YII_ENABLE_ERROR_HANDLER',false);
defined('YII_DEBUG') or define('YII_DEBUG',false);
defined('YII_ENV') or define('YII_ENV','prod');
set_exception_handler(static function (Throwable $error): void {
    $reason = $error instanceof yii\db\Exception ? ($error->errorInfo[0] ?? 'database') : 'guard';
    fwrite(STDERR,"Release schema stopped ($reason). Check history and locks before retry.\n");
    exit(1);
});
$root = '/web/yii2';
require "$root/vendor/autoload.php";
require "$root/vendor/yiisoft/yii2/Yii.php";
require "$root/common/config/bootstrap.php";
require __DIR__.'/ReleaseSchema.php';
if (!in_array($argv[1] ?? '',['apply','verify'],true) || getenv('PG_DB_HOST') !== 'ablaki-pg-production') exit(1);
// Yii migrations clear schema metadata through the application. No console
// commands, production bootstraps, session, cache or other application services.
$app = new yii\console\Application(productionDatabaseConfig([
    'id'=>'staged-schema','basePath'=>$root,'enableCoreCommands'=>false,
]));
$db = $app->db;
if (!$db instanceof yii\db\Connection || $db->driverName !== 'pgsql' ||
    $db->createCommand("SELECT current_database() = 'ablaki_production' AND current_user = 'ablaki_app'
        AND NOT pg_is_in_recovery() AND current_schema() = 'public'")->queryScalar() !== true) exit(1);
$result = ReleaseSchema::run($db,dirname(__DIR__).'/yii2',$argv[1] === 'apply');
echo 'Schema verified, applied '.count(array_filter($result))." of 2.\n";
