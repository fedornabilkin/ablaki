<?php
namespace common\modules\world\models\domain;

use yii\db\{Connection, Query};

/** Both return detection and movement run under the existing player lock. */
final class AbsencePeriods
{
    public function __construct(private readonly Connection $db) {}

    public function returned(int $user, int $previous, int $now): void
    {
        $member = (new Query())->select('m.*')->from(['m' => 'world_membership'])
            ->innerJoin(['r' => 'world_registry'], 'r.active_world_id=m.world_id')
            ->where(['r.id' => 1, 'm.user_id' => $user])->one($this->db);
        if (!$member) return;
        $start = max($previous, (int)$member['joined_at']);
        $threshold = EconomyRuntime::current($this->db)['profile']['automation']['absence_seconds'] ?? 300;
        if ($now - $start < $threshold) return;
        $this->seed($member);
        $this->db->createCommand()->insert('world_absence', [
            'world_id' => $member['world_id'], 'user_id' => $user, 'started_at' => $start, 'ended_at' => $now,
        ])->execute();
        AbsenceSummary::enqueue($this->db, $user, (int)$this->db->getLastInsertID());
    }

    /** The old presence row retains the last accepted arrival even after its lease expires. */
    private function seed(array $member): void
    {
        $key = ['world_id' => $member['world_id'], 'user_id' => $member['user_id']];
        if ((new Query())->from('world_absence_stay')->where($key)->exists($this->db)) return;
        $old = (new Query())->from('world_presence')->where(['user_id' => $member['user_id']])->one($this->db);
        $node = (int)($old['node_id'] ?? $member['starter_site_id']);
        $at = max((int)$member['joined_at'], (int)($old['walk_arrives_at'] ?? $old['seen_at'] ?? 0));
        $this->beginStay($key, $node, $at);
    }

    private function beginStay(array $key, int $node, int $at): void
    {
        if (!(new Query())->from('world_node')->where(['id' => $node, 'root_id' => $key['world_id']])->exists($this->db)) return;
        $this->db->createCommand()->insert('world_absence_stay', $key + ['node_id' => $node, 'arrived_at' => $at])->execute();
    }

    public function depart(int $user, int $world, int $target, int $now, int $arrival): void
    {
        if (!$this->db->getTableSchema('world_absence_stay')) return;
        $key = ['world_id' => $world, 'user_id' => $user];
        $member = (new Query())->from('world_membership')->where($key)->one($this->db);
        if (!$member) return;
        $this->seed($member);
        $open = $key + ['left_at' => null];
        // An interrupted journey never occupied its former destination.
        $this->db->createCommand()->delete('world_absence_stay', ['and', $open, ['>=', 'arrived_at', $now]])->execute();
        $this->db->createCommand()->update('world_absence_stay', ['left_at' => $now], $open)->execute();
        $this->beginStay($key, $target, $arrival);
    }
}
