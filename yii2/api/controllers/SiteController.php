<?php
namespace api\controllers;

use api\filters\Auth;
use api\models\LoginForm;
use dektrium\user\models\RegistrationForm;
use dektrium\user\Module;
use Yii;
use yii\base\Exception;
use yii\base\InvalidConfigException;
use yii\rest\Controller;
use yii\web\NotFoundHttpException;

/**
 * Site controller
 */
class SiteController extends Controller
{
    /**
     * @inheritdoc
     */
    public function behaviors()
    {
        $behaviors = parent::behaviors();
        $behaviors[Auth::class] = [
            'class' => Auth::class,
            'except' => ['login', 'login-key'],
            'only' => ['logout'],
        ];
        return $behaviors;
    }

    /**
     * @inheritdoc
     */
    public function actions()
    {
        return [
            'error' => [
                'class' => 'yii\web\ErrorAction',
            ],
        ];
    }

    public function actionLoginKey(string $key)
    {
        $model = Yii::createObject(LoginForm::class);
        if ($model->loginKey($key)) {
            $response = $model->responseApi();
        } else {
            Yii::$app->response->setStatusCode(401);
            $response['errors'] = 'invalid authenticate';
        }

        return $response;
    }

    /**
     * Logs in a user.
     *
     * @return mixed
     * @throws Exception
     */
    public function actionLogin()
    {
        $model = Yii::createObject(LoginForm::class);
        if ($model->load(Yii::$app->request->post(), '') && $model->login()) {
            $response = $model->responseApi();
        } else {
            Yii::$app->response->setStatusCode(401);
            $response['errors'] = $model->getFirstErrors();
        }

        return $response;
    }

    /**
     * @return bool
     * @throws InvalidConfigException
     */
    public function actionLogout()
    {
        $model = Yii::createObject(LoginForm::class);
        return $model->logout();
    }

    /**
     * @return array
     * @throws InvalidConfigException
     * @throws NotFoundHttpException
     */
    public function actionRegistration(): array
    {
        $response['result'] = false;

        /** @var Module $module */
        $module = Yii::$app->getModule('user');
        if ($module && !$module->enableRegistration) {
            throw new NotFoundHttpException();
        }

        /** @var RegistrationForm $model */
        $model = Yii::createObject(RegistrationForm::class);

        $body = Yii::$app->request->getBodyParams();
        $token = $body['wall_visit_token'] ?? null;
        if ($model->load($body, '') && Yii::$app->db->transaction(function () use ($model, $token) {
            if (!$model->register()) return false;
            if (is_string($token) && strlen($token) === 64) {
                $id = (new \yii\db\Query())->select('id')->from('user')->where(['username'=>$model->username])->scalar(Yii::$app->db);
                (new \common\services\referral\Invitations(Yii::$app->db))->attach((int)$id,$token);
            }
            return true;
        })) {
            $response['result'] = true;
            $response['user'] = ['username' => $model->username, 'email' => $model->email];
        } elseif (!$model->validate() || $model->hasErrors()) {
            $response['errors'] = $model->getFirstErrors();
        }

//        defined( 'STDIN' ) or define( 'STDIN', fopen( 'php://stdin', 'r' ) );
//        defined( 'STDOUT' ) or define( 'STDOUT', fopen( 'php://stdout', 'w' ) );

//        $post = Yii::$app->request->post();
//        $ctrl = new CreateController('Registration', Yii::$app);
//        $ctrl->actionIndex($post['email'], $post['username'], $post['password']);

        return $response;
    }
}
