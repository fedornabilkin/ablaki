<?php
use common\modules\world\support\WorldMigration;
use common\services\referral\WeeklyContestSchedule;

final class m261204_180000_referral_weekly_schedule extends WorldMigration
{
    public function safeUp()
    {
        $this->table('referral_weekly_schedule', [
            'effective_from' => $this->bigInteger()->notNull(),
            'first_week' => $this->bigInteger(),
            'PRIMARY KEY ([[effective_from]])',
        ]);
        // With no deployment value, let the first cron run import its own environment.
        if (getenv('REFERRAL_CONTEST_START')) {
            (new WeeklyContestSchedule($this->db))->importLegacyStart();
        }
    }
}
