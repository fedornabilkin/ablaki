<?php
namespace backend\controllers;

use common\services\referral\{ContestFund, ContestPrizes, WeeklyContestSchedule};
use Yii;
use yii\db\Query;
use yii\web\{BadRequestHttpException, Controller, ForbiddenHttpException, ServiceUnavailableHttpException};

final class ReferralContestController extends Controller
{
    public function behaviors(): array
    {
        return ['verbs'=>['class'=>\yii\filters\VerbFilter::class,'actions'=>['index'=>['GET','POST']]]];
    }

    public function beforeAction($action)
    {
        if (Yii::$app->user->isGuest || !Yii::$app->user->can('p-admin')) throw new ForbiddenHttpException();
        return parent::beforeAction($action);
    }

    public function actionIndex()
    {
        $db = Yii::$app->db;
        $schedule = new WeeklyContestSchedule($db);
        if (Yii::$app->request->isPost && Yii::$app->request->post('action') === 'weekly-schedule') {
            if (!$schedule->isInstalled()) throw new ServiceUnavailableHttpException('Расписание ещё не установлено.');
            $enabled = Yii::$app->request->post('enabled');
            if (!in_array($enabled, ['0', '1'], true)) throw new BadRequestHttpException('Выберите состояние расписания.');
            $schedule->setEnabled($enabled === '1', time());
            Yii::$app->session->setFlash('success', 'Расписание еженедельных конкурсов сохранено.');
            return $this->redirect(['index']);
        }
        $weeklyEnabled = $schedule->isInstalled() ? $schedule->isEnabled() : null;
        $catalog = ContestFund::catalog($db);
        $form = Yii::$app->request->post();
        $fund = $error = $digest = null;
        if (Yii::$app->request->isPost) {
            try {
                $title = $form['title'] ?? null;
                if (!is_string($title) || trim($title)==='' || mb_strlen($title)>120) throw new \InvalidArgumentException('Укажите название конкурса до 120 символов.');
                $start = $this->date($form['start'] ?? null);
                $end = $this->date($form['end'] ?? null);
                if ($end <= $start || $end <= time()) throw new \InvalidArgumentException('Окончание должно быть в будущем и позже начала.');
                $choices = $prices = [];
                foreach (ContestFund::SHARES as $place=>$share) {
                    $codes = $form['item'][$place] ?? [];
                    if (!is_array($codes)) throw new \InvalidArgumentException('Некорректный список позиций.');
                    foreach ($codes as $index=>$code) {
                        if ($code === '') continue;
                        if (!is_string($code) || !isset($catalog[$code]) || isset($choices[$place][$code])) {
                            throw new \InvalidArgumentException('Выберите каждую позицию один раз для каждого места.');
                        }
                        $choices[$place][$code] = $form['qty'][$place][$index] ?? '';
                        $price = $form['price'][$place][$index] ?? '';
                        if ($catalog[$code]['price'] === null && $price !== '') {
                            if (isset($prices[$code]) && $prices[$code] !== $price) throw new \InvalidArgumentException('Цена одной позиции должна совпадать для всех мест.');
                            $prices[$code] = $price;
                        }
                    }
                }
                $fund = ContestFund::calculate($catalog,$choices,$prices);
                $digest = hash('sha256',json_encode([$title,$start,$end,$fund],JSON_THROW_ON_ERROR));
                if (($form['action'] ?? '')==='publish') {
                    if ($digest !== ($form['digest'] ?? null)) throw new \InvalidArgumentException('Расчёт изменился. Проверьте обновлённый фонд перед публикацией.');
                    (new ContestPrizes($db))->schedule($title,$start,$end,$fund,time());
                    Yii::$app->session->setFlash('success','Конкурс запланирован.');
                    return $this->refresh();
                }
            } catch (\InvalidArgumentException $exception) {
                $error = $exception->getMessage();
            }
        }
        $rounds = (new Query())->select(['title','week','starts_at','ends_at','closed_at','fund_json'])->from('referral_contest')->orderBy(['id'=>SORT_DESC])->limit(50)->all($db);
        return $this->render('index',compact('catalog','form','fund','digest','error','rounds','weeklyEnabled'));
    }

    private function date(mixed $raw): int
    {
        $date = is_string($raw) ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$raw,new \DateTimeZone('Europe/Moscow')) : false;
        if (!$date || $date->format('Y-m-d\TH:i') !== $raw || $date->getTimestamp()>2147483647) throw new \InvalidArgumentException('Проверьте даты и время конкурса.');
        return $date->getTimestamp();
    }
}
