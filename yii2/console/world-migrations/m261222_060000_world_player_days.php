<?php
use common\modules\world\support\WorldMigration;

/** A foreground visit, successful manual command and autonomous work are independent signals. */
class m261222_060000_world_player_days extends WorldMigration
{
    public function safeUp()
    {
        $this->table('world_player_day', [
            'world_id'=>$this->integer()->notNull(),
            'user_id'=>$this->integer()->notNull(),
            'local_day'=>$this->integer()->notNull(),
            'kind'=>$this->string(12)->notNull(),
            'first_at'=>$this->integer()->notNull(),
            'action'=>$this->string(128),
            'PRIMARY KEY (world_id, user_id, local_day, kind)',
        ]);
    }
}
