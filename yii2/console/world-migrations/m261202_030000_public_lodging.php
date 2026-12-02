<?php
use common\modules\world\support\WorldMigration;

class m261202_030000_public_lodging extends WorldMigration
{
    public function safeUp()
    {
        $this->table('world_inn_stay', [
            'id' => $this->primaryKey(), 'inn_id' => $this->integer()->notNull(),
            'actor_id' => $this->integer()->notNull(), 'policy_id' => $this->integer()->notNull(),
            'sequence' => $this->integer()->notNull(), 'bed' => $this->integer()->notNull(),
            'operation_id' => $this->string(32)->notNull(), 'price_cr' => $this->decimal(12, 4)->notNull(),
            'checked_in_at' => $this->integer()->notNull(),
        ]);
        $this->index('ux_inn_actor_night', 'world_inn_stay', ['actor_id', 'policy_id', 'sequence'], true);
        $this->index('ux_inn_bed_night', 'world_inn_stay', ['inn_id', 'policy_id', 'sequence', 'bed'], true);
        if (!isset($this->db->getTableSchema('game_notification', true)->columns['absence_period_id']))
            $this->addColumn('game_notification', 'absence_period_id', $this->integer()->null());
    }
}
