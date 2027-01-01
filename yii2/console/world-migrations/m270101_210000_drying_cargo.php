<?php
use common\modules\world\support\WorldDomainMigration;

/** One link per paid root. No stock, payment or movement is created by this migration. */
final class m270101_210000_drying_cargo extends WorldDomainMigration
{
    public function safeUp()
    {
        $this->domain('world_drying_cargo', [
            'world_id'=>$this->integer()->notNull(), 'user_id'=>$this->integer()->notNull(),
            'node_id'=>$this->integer()->notNull(), 'revision'=>$this->integer()->notNull(),
            'operation'=>$this->string(32)->notNull(), 'terms'=>$this->string(64)->notNull(),
            'root_id'=>$this->integer()->notNull(), 'active_root'=>$this->integer(),
            'active_inventory'=>$this->integer(), 'arrives_at'=>$this->bigInteger()->notNull(),
            'expires_at'=>$this->bigInteger()->notNull(), 'closed_at'=>$this->bigInteger(),
            'reason'=>$this->string(12), 'close_op'=>$this->string(32),
        ], [], [['operation','root_id'],['active_root']], [['active_inventory'],['user_id','closed_at']]);
    }
}
