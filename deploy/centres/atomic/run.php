<?php
/** Only disposable loopback clones. No application configuration or production entry point. */
use yii\db\Connection;
use common\services\user\FinancialMaintenance as Maintenance;

$web=PHP_SAPI==='cli-server' && ($_SERVER['REMOTE_ADDR']??'')==='127.0.0.1'
    && getenv('YARD_PROBE') && hash_equals(getenv('YARD_PROBE'),$_SERVER['HTTP_X_YARD_PROBE']??'');
define('YII_ENABLE_ERROR_HANDLER',(bool)$web);
umask(0077);
$root=dirname(__DIR__,3).'/yii2';
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
require $root.'/tests/release/fixtures/database.php';
if ((!$web && PHP_SAPI!=='cli') || getenv('ABL_TEST_DSN')!==FIXTURE_POSTGRES || getenv('WORLD_PRODUCTION_UPGRADE')
    || !preg_match('/^yard_rehearse_([a-z0-9]{4,16})$/D',(string)getenv('YARD_DB'),$suffix)) exit(2);
Yii::setAlias('@common',$root.'/common');
Yii::setAlias('@api',$root.'/api');
error_reporting(E_ALL & ~E_DEPRECATED);
function database(bool $restore=false): Connection {
    global $suffix;
    $name=($restore?'yard_rollback_':'yard_rehearse_').$suffix[1];
    $config=fixtureDatabase();
    $config['dsn']='pgsql:host=127.0.0.1;port=5432;dbname='.$name;
    $db=Yii::createObject($config);
    if ($db->createCommand("SELECT current_database() WHERE current_user='ablakin_ci' AND inet_server_addr()='127.0.0.1'
        AND current_setting('server_version_num')::int/10000=16")->queryScalar()!==$name) exit(3);
    return $db;
}
$db=database();
if ($web) {
    require __DIR__.'/http.php';
    exit;
}
$app=new yii\console\Application(['id'=>'yard-local','basePath'=>$root,'runtimePath'=>'/tmp',
    'components'=>['db'=>$db,'authManager'=>['class'=>yii\rbac\DbManager::class]]]);
$app->setModule('world',['class'=>common\modules\world\Module::class]);
require __DIR__.'/../equipment.php';
foreach (['YardBatch','WriterGate'] as $class) require_once __DIR__.'/'.$class.'.php';
function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$dir=Maintenance::directory();
$mode=$argv[1]??'';
function scopeIds($db) {return $db->createCommand("SELECT id FROM world_node WHERE code LIKE 'yard-%' AND plot_kind='campsite' ORDER BY id")->queryColumn();}
if ($mode==='seed') {
    require __DIR__.'/seed.php';
    exit;
}
if ($mode==='plan') {
    $preview=(new YardBatch($db,scopeIds($db)))->preview();
    echo json_encode($preview['counts']),PHP_EOL;
    exit;
}
if ($mode==='test') {
    require __DIR__.'/tests.php';
    exit;
}
if ($mode==='worker') {
    require __DIR__.'/worker.php';
    exit;
}
exit(2);
