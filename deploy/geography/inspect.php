<?php
/** Aggregate validation only. The runner also sets PGOPTIONS before opening PHP. */
defined('YII_DEBUG') or define('YII_DEBUG',false);
define('YII_ENABLE_ERROR_HANDLER',false);
define('YII_ENV','prod');
set_exception_handler(static function (Throwable $e): void {
    $guard = $e instanceof LogicException && preg_match('/^country\.[a-z_]+$/D',$e->getMessage()) ? $e->getMessage() : 'unavailable';
    echo json_encode(['guard'=>$guard]),"\n";
    exit(1);
});
$root = '/web/yii2';
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
require $root.'/common/config/bootstrap.php';
require $root.'/console/config/bootstrap.php';
$config = productionDatabaseConfig(yii\helpers\ArrayHelper::merge(
    require $root.'/common/config/main.php',getLocalConfig($root.'/common/config/main-local.php'),
    require $root.'/console/config/main.php',getLocalConfig($root.'/console/config/main-local.php')
));
$db = Yii::createObject($config['components']['db']);
$app = new yii\console\Application(['id'=>'geography-check','basePath'=>$root.'/console','components'=>['db'=>$db]]);
$app->setModule('user',['class'=>dektrium\user\Module::class]);
$app->setModule('world',['class'=>common\modules\world\Module::class]);
if (!class_exists(CountryTransfer::class,false)) require __DIR__.'/CountryTransfer.php';
$db->createCommand('SET default_transaction_read_only=on')->execute();
$report = $db->createCommand("SELECT (current_setting('transaction_read_only')='on')::int AS read_only,
    (current_setting('server_version_num')::int/10000=16)::int AS pg16,
    (current_database()='ablaki_production')::int AS expected_db")->queryOne();
if (array_sum($report)!==3) throw new LogicException('country.connection');
$plan = (new CountryTransfer($db))->run();
unset($plan['preview'],$plan['credited_cr'],$plan['debited_cr'],$plan['issued_cr']);
$report += $db->createCommand("SELECT
    count(*) FILTER(WHERE node_type='REGION' AND map_width=5 AND map_height=5 AND map_origin_x=-2 AND map_origin_y=-2) standard_regions,
    count(*) FILTER(WHERE node_type='SETTLEMENT') towns,
    count(*) FILTER(WHERE node_type='SETTLEMENT' AND map_width=5 AND map_height=5 AND map_origin_x=-2 AND map_origin_y=-2) standard_towns,
    count(*) FILTER(WHERE plot_kind='campsite' AND map_width=5 AND map_height=5 AND map_origin_x=-2 AND map_origin_y=-2) standard_camps
    FROM world_node WHERE root_id=(SELECT active_world_id FROM world_registry WHERE id=1) AND status='active'")->queryOne();
echo json_encode(array_map('intval',$report+$plan),JSON_THROW_ON_ERROR),"\n";
