<?php
use common\modules\world\support\WorldMigration;

class m261201_210000_world_absence extends WorldMigration
{
    public function safeUp()
    {
        $this->table('world_absence_stay', [
            'id' => $this->primaryKey(), 'world_id' => $this->integer()->notNull(),
            'user_id' => $this->integer()->notNull(), 'node_id' => $this->integer()->notNull(),
            'arrived_at' => $this->integer()->notNull(), 'left_at' => $this->integer(),
        ]);
        $this->index('absence_stay_time', 'world_absence_stay', ['world_id', 'user_id', 'arrived_at']);
        $this->table('world_absence_move', [
            'id' => $this->primaryKey(), 'node_id' => $this->integer()->notNull(),
            'old_parent' => $this->integer()->notNull(), 'moved_at' => $this->integer()->notNull(),
        ]);
        $this->index('absence_node_move', 'world_absence_move', ['node_id', 'moved_at', 'id']);
        foreach (['occurred_at', 'source_parent', 'source_grandparent', 'diary_user'] as $name) {
            if (!$this->db->getTableSchema('world_activity', true)->getColumn($name)) {
                $this->addColumn('world_activity', $name, $this->integer());
            }
        }
        $this->index('absence_activity_time', 'world_activity', ['world_id', 'scope', 'occurred_at']);
        $this->index('absence_automation_time', 'world_automation_log', ['world_id', 'user_id', 'created_at']);
        // Creating this table last also gates the return hook during rolling upgrades.
        $this->table('world_absence', [
            'id' => $this->primaryKey(), 'world_id' => $this->integer()->notNull(),
            'user_id' => $this->integer()->notNull(), 'started_at' => $this->integer()->notNull(),
            'ended_at' => $this->integer()->notNull(), 'read_log' => $this->integer(), 'read_activity' => $this->bigInteger(),
        ]);
        $this->index('absence_user_period', 'world_absence', ['world_id', 'user_id', 'ended_at'], true);
    }
}
