<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;

/** Claim the manual worker slot in the same transaction as the session and its wage. */
final class WorkSlot
{
    public static function miner(int $user, int $node, ?int $batch = null): void
    {
        $now = time();
        $row = ['user_id' => $user, 'node_id' => $node, 'accounted_at' => $now, 'last_seen_at' => $now];
        if ($batch !== null) $row['source_work_id'] = $batch;
        self::claim('world_mining_worker', $row);
    }

    public static function builder(int $user, int $work): void
    {
        self::claim('world_builder', ['user_id' => $user, 'work_id' => $work]);
    }

    private static function claim(string $table, array $row): void
    {
        if (Node::getDb()->createCommand()->insert($table, $row)->execute() !== 1) {
            throw new \RuntimeException('Work slot write failed.');
        }
    }
}
