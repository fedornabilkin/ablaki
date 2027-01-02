<?php
use common\modules\world\support\WorldDomainMigration;

/** Empty journal and physical pairs. Historic sales and existing inventories are never imported. */
final class m270101_200000_canteen_reserve extends WorldDomainMigration
{
    public function safeUp()
    {
        $this->domain('world_reserve_entry', [
            'world_id'=>$this->integer()->notNull(), 'node_id'=>$this->integer()->notNull(),
            'account_id'=>$this->integer()->notNull(), 'operation'=>$this->string(32)->notNull(),
            'kind'=>$this->string(12)->notNull(), 'transfer_id'=>$this->integer(),
            'amount'=>$this->decimal(19,4)->notNull(), 'liquid'=>$this->decimal(19,4)->notNull(),
            'commitment'=>$this->integer(), 'advance'=>$this->decimal(19,4)->notNull(),
            'roots'=>$this->integer()->notNull(), 'created_at'=>$this->integer()->notNull(),
        ], [], [['operation'],['transfer_id']], [['world_id','node_id','id']]);
        $this->domain('world_reserve_pair', [
            'world_id'=>$this->integer()->notNull(), 'node_id'=>$this->integer()->notNull(),
            'order_op'=>$this->string(32)->notNull(), 'expires_at'=>$this->integer()->notNull(),
            'slot'=>$this->integer(), 'state'=>$this->string(12)->notNull(), 'closed_op'=>$this->string(32),
        ], [], [['order_op'],['closed_op'],['node_id','slot']], [['world_id','node_id','state','expires_at']]);
    }
}
