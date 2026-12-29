<?php
/** Synthetic loopback fixture after world-domain-regression only. All changes roll back. */
define('YII_ENABLE_ERROR_HANDLER',false);
$root=dirname(getcwd(),2);
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
require getcwd().'/fixtures/database.php';
if (getenv('ABL_TEST_DSN')!==FIXTURE_POSTGRES) throw new Exception('Disposable loopback fixture only.');
Yii::setAlias('@common',$root.'/common');
Yii::setAlias('@api',$root.'/api');
$app=new yii\console\Application(['id'=>'slot-fixture','basePath'=>$root,'runtimePath'=>'/tmp','components'=>['db'=>fixtureDatabase(),'authManager'=>['class'=>yii\rbac\DbManager::class]]]);
$db=$app->db;
$db->open();
if ($db->createCommand('SELECT current_database()')->queryScalar()!=='ablakin_ci') throw new Exception('Fixture only.');
use common\modules\world\models\domain\{TerritoryCentre,PlacementProvisioner};
function checkSlot(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
