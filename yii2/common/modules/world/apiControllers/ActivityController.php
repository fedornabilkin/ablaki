<?php
namespace common\modules\world\apiControllers;

use common\modules\world\models\domain\WorldActivity;
use common\modules\world\support\GameError;
use Yii;

class ActivityController extends CoreController
{
    public function actionIndex(): array
    {
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        $scope = Yii::$app->request->get('scope', 'object');
        $cursor = Yii::$app->request->get('cursor');
        $after = Yii::$app->request->get('after');
        if (!is_string($scope) || ($cursor !== null && !is_string($cursor))
            || ($after !== null && (!is_string($after) || !preg_match('/^[0-9]{1,15}$/D', $after)))) throw new GameError('INVALID_CURSOR', 'Некорректный запрос истории.', 422);
        return (new WorldActivity(Yii::$app->db))->history((int)Yii::$app->user->id, $scope,
            $scope === 'personal' ? null : $this->id(Yii::$app->request->get('node_id')), $cursor, $after === null ? null : (int)$after);
    }
}
