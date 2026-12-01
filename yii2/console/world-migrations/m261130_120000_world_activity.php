<?php
use common\modules\world\support\WorldMigration;

/** DDL is restartable on MySQL; no transaction spanning schema and data. */
class m261130_120000_world_activity extends WorldMigration
{
    public function up()
    {
        $this->table('notification_read_command', [
            'user_id' => $this->integer()->notNull(), 'request_key' => $this->string(80)->notNull(),
            'result_json' => $this->text()->notNull(), 'created_at' => $this->integer()->notNull(),
            'PRIMARY KEY ([[user_id]], [[request_key]])',
        ]);
        if (!$this->db->schema->getTableSchema('world_activity_clock', true)) {
            $this->createTable('world_activity_clock', ['id' => $this->integer()->notNull()->append('PRIMARY KEY'), 'value' => $this->bigInteger()->notNull()->defaultValue(0)]);
        }
        $this->db->createCommand()->upsert('world_activity_clock', ['id' => 1, 'value' => 0], false)->execute();
        if (!$this->db->schema->getTableSchema('world_activity', true)) {
            $this->createTable('world_activity', [
                'id' => $this->bigInteger()->notNull()->append('PRIMARY KEY'),
                'source_id' => $this->string(64)->notNull(),
                'scope' => $this->string(20)->notNull(),
                'world_id' => $this->integer(), 'node_id' => $this->integer(),
                'user_id' => $this->integer(),
                'event_type' => $this->string(80)->notNull(),
                'payload_json' => $this->text()->notNull(),
                'created_at' => $this->integer()->notNull(),
            ]);
        }
        foreach (['activity_source_scope' => [['source_id', 'scope'], true], 'activity_node' => [['node_id', 'id'], false], 'activity_user' => [['user_id', 'id'], false]] as $name => [$columns, $unique]) {
            $this->index($name, 'world_activity', $columns, $unique);
        }
    }
    public function down() { echo "Activity history must be preserved.\n"; return false; }
}
