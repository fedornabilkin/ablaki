<?php
// Only loaded by the ephemeral loopback PHP server with a random probe header and a validated fixture DB.
final class YardSite extends yii\web\Controller
{
    public $enableCsrfValidation=false;
    public function actionIndex(): array {
        if (Yii::$app->request->isGet) return ['read'=>(int)Yii::$app->db->createCommand('SELECT 1')->queryScalar()];
        if (!Yii::$app->request->isPost) throw new yii\web\MethodNotAllowedHttpException();
        return ['written'=>Yii::$app->db->createCommand(
            'UPDATE world_map_cell SET state=state WHERE id=(SELECT min(id) FROM world_map_cell)')->execute()];
    }
}

(new yii\web\Application(['id'=>'yard-probe','basePath'=>$root,'runtimePath'=>dirname($root),
    'bootstrap'=>[common\services\user\FinancialMaintenanceBootstrap::class],
    'controllerMap'=>['site'=>YardSite::class],
    'components'=>['db'=>$db,'request'=>['scriptUrl'=>'/index.php','cookieValidationKey'=>getenv('YARD_PROBE')],
        'response'=>['format'=>'json']]]))->run();
