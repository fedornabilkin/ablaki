<?php
namespace console\controllers;

use common\services\referral\{ContestPrizes, ReferralRewards};
use Yii;
use yii\console\{Controller, ExitCode};
use yii\db\Query;

final class ReferralController extends Controller
{
    /** Hourly reconciliation also catches missed ticks and newly verified accounts. */
    public function actionSettle(): int
    {
        $db = Yii::$app->db;
        if (!$db->getTableSchema('referral_prize')) return ExitCode::OK;
        $now = time();
        $db->createCommand()->delete('referral_visit',['<=','expires_at',$now])->execute();
        $rewards = new ReferralRewards($db);
        $failed = false;
        foreach ((new Query())->select('user_id')->from('referral_link')->where(['review'=>'active'])->orderBy('user_id')->each(200,$db) as $row) {
            try { $rewards->process((int)$row['user_id'],$now); }
            catch (\Throwable $e) { $failed = true; Yii::error($e,'referral.settle'); }
        }
        if (!$failed) $this->actionWeekly();
        return $failed ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /** Set the first participating Monday to opt in. Missed weeks are closed in order. */
    public function actionWeekly(): int
    {
        (new ContestPrizes(Yii::$app->db))->closeDue(time());
        $configured = getenv('REFERRAL_CONTEST_START');
        if (!$configured) return ExitCode::OK;
        $zone = new \DateTimeZone('Europe/Moscow');
        $week = \DateTimeImmutable::createFromFormat('!Y-m-d',$configured,$zone);
        if (!$week || $week->format('Y-m-d') !== $configured || $week->format('N') !== '1') {
            throw new \InvalidArgumentException('REFERRAL_CONTEST_START должен быть датой понедельника.');
        }
        $thisWeek = (new \DateTimeImmutable('now',$zone))->modify('monday this week')->setTime(0,0);
        $closed = (new Query())->select('week')->from('referral_contest')->where(['>=','week',$configured])->andWhere(['>','closed_at',0])->column(Yii::$app->db);
        $closed = array_fill_keys($closed,true);
        $contests = new ContestPrizes(Yii::$app->db);
        $count = 0;
        while ($week < $thisWeek && $count < 12) {
            $key = $week->format('Y-m-d');
            if (!isset($closed[$key])) { $contests->close($key,time()); $count++; }
            $week = $week->modify('+1 week');
        }
        return ExitCode::OK;
    }

    /** Explicitly finalize a completed contest week. Re-running returns the same round. */
    public function actionContest(string $monday): int
    {
        $id = (new ContestPrizes(Yii::$app->db))->close($monday,time());
        $this->stdout("Тираж #".$id.PHP_EOL);
        return ExitCode::OK;
    }

    public function actionHold(int $user, string $reason): int
    {
        if (trim($reason)==='' || mb_strlen($reason)>255) throw new \InvalidArgumentException('Укажите основание проверки.');
        Yii::$app->db->createCommand()->update('referral_link',['review'=>'hold','reason'=>$reason],['user_id'=>$user,'review'=>'active'])->execute();
        return ExitCode::OK;
    }

    public function actionResume(int $user): int
    {
        Yii::$app->db->createCommand()->update('referral_link',['review'=>'active','reason'=>null],['user_id'=>$user,'review'=>'hold'])->execute();
        return ExitCode::OK;
    }

    public function actionReview(int $user, string $reason): int
    {
        $this->actionHold($user,$reason);
        (new ReferralRewards(Yii::$app->db))->reject($user,$reason,time());
        return ExitCode::OK;
    }

    /** Read-only audit. No backfill or retroactive reward is issued for legacy links. */
    public function actionAudit(): int
    {
        $parents = (new Query())->select(['refovod','user_id'])->from('persone')->indexBy('user_id')->column(Yii::$app->db);
        $duplicates = (new Query())->select('user_id')->from('persone')->groupBy('user_id')->having('COUNT(*) > 1')->column(Yii::$app->db);
        foreach ($duplicates as $id) $this->stdout("duplicate ".$id.PHP_EOL);
        foreach ($parents as $user=>$parent) {
            $seen = [$user=>true];
            while ($parent > 0) {
                if (isset($seen[$parent]) || !array_key_exists($parent,$parents)) {
                    $this->stdout((isset($seen[$parent])?'cycle ':'orphan ').$user.' -> '.$parent.PHP_EOL);
                    break;
                }
                $seen[$parent] = true;
                $parent = $parents[$parent];
            }
        }
        return ExitCode::OK;
    }
}
