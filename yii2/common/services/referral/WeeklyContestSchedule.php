<?php
namespace common\services\referral;

use DateTimeImmutable;
use DateTimeZone;
use yii\db\{Connection, Query};

final class WeeklyContestSchedule
{
    private const TABLE = 'referral_weekly_schedule';

    public function __construct(private readonly Connection $db) {}

    public function isInstalled(): bool
    {
        return $this->db->getTableSchema(self::TABLE) !== null;
    }

    public function isEnabled(): bool
    {
        $setting = (new Query())->select('first_week')->from(self::TABLE)
            ->orderBy(['effective_from' => SORT_DESC])->limit(1)->scalar($this->db);
        return $setting !== false && $setting !== null;
    }

    public function setEnabled(bool $enabled, int $now): void
    {
        $week = self::local($now)->modify('next monday')->setTime(0, 0)->getTimestamp();
        $value = ['first_week' => $enabled ? $week : null];
        $this->db->createCommand()->upsert(self::TABLE, ['effective_from' => $week] + $value, $value)->execute();
    }

    /** Preserve the earlier calendar even when the variable was visible only to cron. */
    public function importLegacyStart(): void
    {
        if ((new Query())->from(self::TABLE)->where(['effective_from' => 0])->exists($this->db)) {
            return;
        }
        $date = getenv('REFERRAL_CONTEST_START');
        $firstWeek = null;
        if ($date !== false && $date !== '') {
            $start = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Europe/Moscow'));
            if ($start && $start->format('Y-m-d') === $date && $start->format('N') === '1') {
                $firstWeek = $start->getTimestamp();
            } else {
                \Yii::warning('REFERRAL_CONTEST_START должен быть датой понедельника.', 'referral.schedule');
            }
        }
        // Zero is the original calendar. Every admin decision starts a later interval.
        $this->db->createCommand()->upsert(self::TABLE, [
            'effective_from' => 0, 'first_week' => $firstWeek,
        ], false)->execute();
    }

    public function settle(int $now): void
    {
        $prizes = new ContestPrizes($this->db);
        $prizes->closeDue($now);
        if (!$this->isInstalled()) return;
        $this->importLegacyStart();
        $changes = (new Query())->from(self::TABLE)->orderBy('effective_from')->all($this->db);
        $thisWeek = self::local($now)->modify('monday this week')->setTime(0, 0)->getTimestamp();
        $remaining = 12;
        foreach ($changes as $i => $change) {
            $end = min($thisWeek, (int)($changes[$i + 1]['effective_from'] ?? $thisWeek));
            if ($change['first_week'] === null || (int)$change['first_week'] >= $end) {
                continue;
            }
            $start = self::local((int)$change['first_week']);
            $closed = (new Query())->select('week')->from('referral_contest')
                ->where(['>=', 'week', $start->format('Y-m-d')])->andWhere(['<', 'week', self::local($end)->format('Y-m-d')])
                ->andWhere(['>', 'closed_at', 0])->column($this->db);
            $closed = array_fill_keys($closed, true);
            for ($week = $start; $week->getTimestamp() < $end; $week = $week->modify('+1 week')) {
                $date = $week->format('Y-m-d');
                if (!isset($closed[$date])) {
                    $prizes->close($date, $now);
                    if (--$remaining === 0) return;
                }
            }
        }
    }

    private static function local(int $timestamp): DateTimeImmutable
    {
        return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('Europe/Moscow'));
    }
}
