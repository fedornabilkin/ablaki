<?php
use common\modules\world\support\WorldDomainMigration;

/** One canonical lot held at source until its carrier and receipt reach the depot. */
final class m270101_170000_canteen_trip extends WorldDomainMigration
{
    public function safeUp()
    {
        $this->domain('world_canteen_trip', [
            'world_id'=>$this->integer()->notNull(), 'freight_id'=>$this->integer()->notNull(),
            'worker_id'=>$this->integer()->notNull(), 'owner_id'=>$this->integer()->notNull(),
            'inventory_id'=>$this->integer()->notNull(), 'quantity'=>$this->integer()->notNull(),
            'source_id'=>$this->integer()->notNull(), 'depot_id'=>$this->integer()->notNull(),
            'opened_at'=>$this->integer()->notNull(), 'deadline'=>$this->integer()->notNull(),
            'target_node'=>$this->integer()->notNull(), 'walk_revision'=>$this->integer()->notNull(),
            'started_op'=>$this->string(32)->notNull(), 'paid_op'=>$this->string(32),
            'receipt_id'=>$this->integer(), 'closed_at'=>$this->integer(),
            'active_order'=>$this->integer(), 'active_worker'=>$this->integer(), 'active_inventory'=>$this->integer(),
        ], [], [['active_order'],['active_worker'],['active_inventory'],['started_op'],['paid_op'],['receipt_id']], [
            ['world_id','closed_at','deadline'], ['worker_id','freight_id','id'],
        ]);
    }
}
