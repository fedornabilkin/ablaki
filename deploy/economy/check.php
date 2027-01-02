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
require __DIR__.'/EconomySchemaStep.php';
if (!in_array($argv[1] ?? '',['apply','verify'],true) || getenv('PG_DB_HOST') !== 'ablaki-pg-production') exit(1);
// Yii migrations clear schema metadata through the application. No console
// commands, production bootstraps, session, cache or other application services.
$app = new yii\console\Application(productionDatabaseConfig([
    'id'=>'staged-schema','basePath'=>$root,'enableCoreCommands'=>false,
]));
$db = $app->db;
$target = static fn(yii\db\Connection $conn) => $conn->driverName === 'pgsql' &&
    $conn->createCommand("SELECT current_database()='ablaki_production' AND current_user='ablaki_app'
        AND current_setting('server_version_num')::int/10000=16 AND NOT pg_is_in_recovery()
        AND current_schema()='public'")->queryScalar() === true;
if (!$target($db) || getenv('WORLD_GARDEN_MULCH_FIBRE')) exit(1);
$db->createCommand("SET lock_timeout='1s'")->execute();
$db->createCommand("SET statement_timeout='8s'")->execute();
$prior = ['m261231_080000_telegram_channel'];
foreach (glob(dirname(__DIR__,2).'/yii2/console/world-migrations/m*.php') as $path) {
    $v = basename($path, '.php');
    if ($v < 'm270101_160000_canteen_lots') $prior[] = $v;
}
if (count($prior) !== 91 || (int)(new yii\db\Query())->from('migration')
        ->where(['version'=>$prior])->count('*', $db) !== 91) exit(1);
$runner = new EconomySchemaStep($db, $target);
$check = static function () use ($db): void {
    $ok = $db->createCommand("SELECT NOT EXISTS (SELECT FROM pg_locks WHERE NOT granted
        AND mode='AccessExclusiveLock') AND NOT EXISTS (SELECT FROM craft_inventory WHERE item_quantity<0)
        AND NOT EXISTS (SELECT FROM economy_account WHERE reserved<0 OR reserved>amount)
        AND NOT EXISTS (SELECT FROM game_job WHERE status='dead' AND created_at>=extract(epoch FROM now())-86400)")->queryScalar();
    if ($ok !== true) throw new RuntimeException('Preflight');
};
$check();
$done = $runner->inspect();
echo "Economy catalog $done/9 verified on PostgreSQL 16.\n";
if ($argv[1] === 'apply') {
    for ($step = $done+1; $step <= 9; ++$step) {
        $check();
        if (!$runner->run($step) || $runner->inspect() !== $step) exit(1);
        echo "Economy stage $step/9 committed and verified.\n";
    }
}
$check();
if ($runner->inspect() !== 9) exit(1);
echo "Economy schema verified 9/9.\n";
