<?php
/** Aggregate validation only. The runner also sets PGOPTIONS before opening PHP. */
defined('YII_DEBUG') or define('YII_DEBUG',false);
define('YII_ENABLE_ERROR_HANDLER',false);
define('YII_ENV','prod');
set_exception_handler(static function (Throwable $e): void {
    $guard = $e instanceof LogicException && preg_match('/^centres\.[a-z_]+$/D',$e->getMessage()) ? $e->getMessage() : 'unavailable';
    echo json_encode(['guard'=>$guard,'source'=>(basename($e->getFile())==='Standard input code' ? (int)$e->getLine() : 0)]),"\n";
    exit(1);
});
$root = '/web/yii2';
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
require $root.'/common/config/bootstrap.php';
require $root.'/console/config/bootstrap.php';
$config = productionDatabaseConfig(\yii\helpers\ArrayHelper::merge(
    require $root.'/common/config/main.php',getLocalConfig($root.'/common/config/main-local.php'),
    require $root.'/console/config/main.php',getLocalConfig($root.'/console/config/main-local.php')
));
$db = Yii::createObject($config['components']['db']);
$app = new \yii\console\Application(['id'=>'centres-check','basePath'=>$root.'/console','components'=>['db'=>$db]]);
$app->setModule('user',['class'=>\dektrium\user\Module::class]);
$app->setModule('world',['class'=>\common\modules\world\Module::class]);
$db->createCommand('SET default_transaction_read_only=on')->execute();
$tx=$db->beginTransaction(\yii\db\Transaction::REPEATABLE_READ);
$db->createCommand('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY')->execute();
$db->createCommand("SET LOCAL lock_timeout='400ms'")->execute();
$db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
$db->createCommand("SET LOCAL idle_in_transaction_session_timeout='8s'")->execute();
$r=$db->createCommand("SELECT (current_setting('transaction_read_only')='on')::int AS read_only,
    (current_setting('server_version_num')::int/10000=16)::int AS pg16,
    (current_database()='ablaki_production' AND current_user='ablaki_app')::int AS expected_db")->queryOne();
if (array_sum($r)!==3) throw new LogicException('centres.connection');
$done=(new Query())->select('version')->from('migration')->column($db);
$versions=array_map(static fn($f)=>basename($f,'.php'),glob($root.'/console/world-migrations/m*.php'));
if (!$versions) throw new LogicException('centres.versions');
$r['current_pending']=count(array_diff($versions,$done));
$r['atlas_done']=(int)in_array('m261229_080000_camp_survey',$done,true);
$r['days_done']=(int)in_array('m261222_060000_world_player_days',$done,true);
$r['days_exists']=(int)($db->schema->getTableSchema('world_player_day')!==null);
$r['demo_mode']=(int)(getenv('WORLD_TEST_MODE')==='1' || (bool)getenv('WORLD_TERRITORY_DEMO'));
