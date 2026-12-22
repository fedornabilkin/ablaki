<?php
namespace common\modules\world\models\domain;

use yii\db\Connection;
use yii\db\Query;

/** One row per signal and Moscow day. No tokens, request contents or synthetic historical visits. */
final class PlayerDays
{
    public const MIGRATION = 'm261222_060000_world_player_days';

    public static function day(int $at): int
    {
        return (int)(new \DateTimeImmutable('@'.$at))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Ymd');
    }

    public static function record(Connection $db, int $user, string $kind, ?string $action = null): void
    {
        if ($user < 1) return;
        try {
            if (!$db->getTableSchema('world_player_day')) return;
            // Keep a failed metric out of the game transaction, including inside the worker.
            if ($db->getTransaction()) {
                $db->transaction(static fn() => self::insert($db, $user, $kind, $action));
            } else {
                self::insert($db, $user, $kind, $action);
            }
        } catch (\Throwable $error) {
            \Yii::warning('Player observation unavailable (' . get_class($error) . ').', __METHOD__);
        }
    }

    private static function insert(Connection $db, int $user, string $kind, ?string $action): void
    {
        $now = time();
        // Filter non-members and resolve the active world in the same statement as the insert.
        $db->createCommand('INSERT INTO world_player_day (world_id,user_id,local_day,kind,first_at,action)
            SELECT m.world_id,m.user_id,:day,:kind,:at,:action FROM world_membership m
            INNER JOIN world_registry r ON r.active_world_id=m.world_id
            WHERE r.id=1 AND m.user_id=:user
            ON CONFLICT (world_id,user_id,local_day,kind) DO NOTHING', [
                ':day'=>self::day($now), ':kind'=>$kind, ':at'=>$now, ':action'=>$action, ':user'=>$user,
            ])->execute();
    }

    public static function coverage(Connection $db): ?int
    {
        if (!$db->getTableSchema('world_player_day') || !$db->getTableSchema('migration')) return null;
        $at = (new Query())->select('apply_time')->from('migration')->where(['version'=>self::MIGRATION])->scalar($db);
        return $at === false ? null : (int)$at;
    }

    public static function retention(Connection $db, int $world, int $user, int $joined, int $now, ?int $since, array $economicDays): array
    {
        $start = (new \DateTimeImmutable('@'.$joined))->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(0, 0);
        $windows = [];
        foreach ([1,7,30] as $offset) {
            $date = $start->modify("+$offset days");
            $windows[(int)$date->format('Ymd')] = ['name'=>'D'.$offset, 'start'=>$date->getTimestamp(),
                'end'=>$date->modify('+1 day')->getTimestamp()];
        }
        $signals = [];
        if ($db->getTableSchema('world_player_day')) {
            $rows = (new Query())->from('world_player_day')->where([
                'world_id'=>$world, 'user_id'=>$user, 'local_day'=>array_keys($windows),
            ])->all($db);
            foreach ($rows as $row) $signals[$row['local_day']][$row['kind']] = $row;
        }
        $result = [];
        foreach ($windows as $day=>$window) {
            $rows = $signals[$day] ?? [];
            $manual = $rows['manual'] ?? null;
            $visits = array_column(array_intersect_key($rows, ['visit'=>true, 'manual'=>true]), 'first_at');
            $eligible = $window['end'] <= $now && $since !== null && $window['start'] >= $since;
            $result[$window['name']] = [
                'eligible'=>$eligible, 'returned'=>$visits ? true : ($eligible ? false : null),
                'first_visit_at'=>$visits ? (int)min($visits) : null,
                'first_action'=>$manual ? ['at'=>(int)$manual['first_at'], 'code'=>$manual['action']] : null,
                'automatic_work'=>isset($rows['automatic']), 'economic_activity'=>isset($economicDays[$day]),
            ];
        }
        return $result;
    }
}
