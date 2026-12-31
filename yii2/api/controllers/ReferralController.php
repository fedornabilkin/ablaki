<?php
namespace api\controllers;

use api\filters\Auth;
use common\services\auth\AuthRateLimit;
use common\services\referral\{ContestPrizes, Invitations, PublicWall, ReferralDashboard};
use common\modules\world\support\GameError;
use Yii;
use yii\rest\Controller;
use yii\web\{BadRequestHttpException, ForbiddenHttpException, HttpException};

final class ReferralController extends Controller
{
    public function behaviors()
    {
        $b = parent::behaviors();
        $b[Auth::class] = ['class'=>Auth::class,'except'=>['visit'],'optional'=>['wall']];
        return $b;
    }
    protected function verbs() { return ['wall'=>['GET'],'handle'=>['POST'],'visit'=>['POST'],'dashboard'=>['GET'],'preference'=>['POST'],'email'=>['POST'],'verify'=>['POST'],'claim'=>['POST']]; }

    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) return false;
        $db = Yii::$app->db;
        if (!$db->getTableSchema('referral_prize') || !$db->getTableSchema('referral_contest')?->getColumn('fund_json')
            || !$db->getTableSchema(\common\services\auth\TelegramBindings::OWNERS)) {
            throw new \yii\web\ServiceUnavailableHttpException('Реферальная программа ещё не подготовлена.');
        }
        return true;
    }

    public function actionVisit(): array
    {
        $this->limit('visit', (string)Yii::$app->request->userIP, 45);
        $choice = Yii::$app->request->post('choose',false);
        if (!is_bool($choice)) throw new BadRequestHttpException('Неверный выбор стены.');
        return ['invitation'=>$this->program()->visit($this->input('login'), $this->input('token'), $choice)];
    }

    public function actionWall(): array
    {
        $name = Yii::$app->request->get('name','');
        if (!is_string($name) || strlen($name)>255) throw new BadRequestHttpException('Неверное имя стены.');
        $wall = new PublicWall(Yii::$app->db);
        $page = Yii::$app->request->get('achievements_page');
        if ($page === null) return $wall->profile($name);
        if ((!is_string($page) && !is_int($page)) || !preg_match('/^[1-9][0-9]{0,5}$/D', (string)$page)) {
            throw new BadRequestHttpException('Некорректная страница достижений.');
        }
        return $wall->achievements($name, Yii::$app->request->get('lookup') === 'login', (int)$page);
    }
    public function actionHandle(): array
    {
        (new PublicWall(Yii::$app->db))->rename($this->actor(),$this->input('name'),time());
        return ['saved'=>true];
    }
    public function actionDashboard(): array
    {
        return (new ReferralDashboard(Yii::$app->db))->read($this->actor(),(string)Yii::$app->request->get('view','people'),
            max(1,min(1000000,(int)Yii::$app->request->get('page',1))),mb_substr((string)Yii::$app->request->get('q',''),0,100),(int)Yii::$app->request->get('level',0));
    }
    public function actionPreference(): array
    {
        $enabled = Yii::$app->request->post('enabled');
        if (!is_bool($enabled)) throw new BadRequestHttpException('Укажите участие.');
        $this->program()->preference($this->actor(),$enabled);
        return ['enabled'=>$enabled];
    }
    public function actionEmail(): array
    {
        throw new \yii\web\GoneHttpException('Подтвердите Telegram в профиле для участия в реферальной программе.');
    }
    public function actionVerify(): array
    {
        return $this->actionEmail();
    }
    public function actionClaim(): array
    {
        $id = Yii::$app->request->post('prize_id');
        if (!is_int($id) || $id<1) throw new BadRequestHttpException('Неверный номер приза.');
        try { return (new ContestPrizes(Yii::$app->db))->claim($this->actor(),$id); }
        catch (GameError $e) { throw new HttpException($e->status,$e->getMessage()); }
    }
    private function actor(): int
    {
        if (Yii::$app->user->identity->getIsBlocked()) throw new ForbiddenHttpException('Аккаунт заблокирован.');
        return (int)Yii::$app->user->id;
    }
    private function input(string $key): string
    {
        $value = Yii::$app->request->post($key,'');
        if (!is_string($value) || strlen($value)>512) throw new BadRequestHttpException('Неверное поле запроса.');
        return $value;
    }
    private function program(): Invitations { return new Invitations(Yii::$app->db); }
    private function limit(string $scope, string $key, int $amount): void
    {
        (new AuthRateLimit(Yii::$app->db))->hit('referral.'.$scope,$key,$amount);
    }
}
