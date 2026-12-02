<?php
/**
 * Created by PhpStorm.
 * User: TOSHIBA-PC
 * Date: 27.05.2018
 * Time: 15:57
 */

namespace common\modules\games\controllers;


use common\actions\TestAction;
use common\controllers\FrontendController;

/**
 * @deprecated
 */
class AbstractGamesController extends FrontendController
{
    protected $model;

    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) return false;
        // These deprecated HTML handlers write game rows without reserving/refunding stakes.
        // They must not bypass the current transactional API once the exact wallet is active.
        if (\common\modules\world\modules\economy\models\domain\WalletSchema::ready(\Yii::$app->db)
            && in_array($action->id, ['create', 'remove', 'remove-all', 'start', 'play', 'double'], true)) {
            throw new \yii\web\GoneHttpException('Этот старый игровой маршрут закрыт. Используйте текущую страницу игры.');
        }
        try {
            $casino = new \common\modules\world\models\domain\Casino(\Yii::$app->db);
            if (in_array($action->id, ['index', 'my', 'history', 'last'], true)) {
                $node = $casino->building();
                $section = $action->id === 'index' ? '' : '/' . ($action->id === 'last' ? 'history' : $action->id);
                $query = \Yii::$app->request->queryParams;
                unset($query['r']);
                $url = '/world/nodes/' . $node['id'] . '/casino/' . $this->id . $section;
                \Yii::$app->response->redirect($url . ($query ? '?' . http_build_query($query) : ''));
                return false;
            }
            $casino->requireGames((int)\Yii::$app->user->id);
        } catch (\common\modules\world\support\GameError $error) {
            throw new \yii\web\HttpException($error->status, $error->getMessage(), 0, $error);
        }
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function actions()
    {
        return array_merge(parent::actions(), [
            'test' => [
                'class' => TestAction::class,
            ],
        ]);
    }

    public function ajaxResponse($params = [])
    {
        return parent::ajaxResponse($params);
    }

    /**
     * @param array $params
     * @return array
     */
    protected function getQueryParams($params = [])
    {
        return parent::getQueryParams($params);
    }
}
