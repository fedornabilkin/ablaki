<?php
/**
 * Created by PhpStorm.
 * User: TOSHIBA-PC
 * Date: 13.05.2018
 * Time: 20:59
 */

namespace frontend\controllers\user;


use common\controllers\FrontendController;
use common\models\user\User;
use common\services\cookies\CookieService;

class WallController extends FrontendController
{

    public function actionIndex($login)
    {
        $user = User::findOne(['username' => $login]);

        if (!$user) throw new \yii\web\NotFoundHttpException();
        if (\Yii::$app->user->isGuest && User::getDb()->getTableSchema('referral_visit')) {
            $first = \Yii::$app->request->cookies->getValue('wall_visit_token');
            $visit = (new \common\services\referral\Invitations(User::getDb()))->visit($login,$first,false);
            if ($visit && $first !== $visit['token']) {
                \Yii::$app->response->cookies->add(new \yii\web\Cookie(['name'=>'wall_visit_token','value'=>$visit['token'],'expire'=>$visit['expires_at'],'httpOnly'=>true]));
            }
        } else {
            new CookieService([
                'name' => $this->cookieParams['refovod']['name'],
                'value' => $user->id,
                'expire' => $this->cookieParams['refovod']['expire'],
            ]);
        }

        return $this->render('index', ['user' => $user]);
    }
}