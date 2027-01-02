<?php
use common\modules\world\support\WorldDomainMigration;

/** Shadow provenance of new purchases only. Never a second source of inventory. */
final class m270101_180000_paid_root_units extends WorldDomainMigration
{
    public function safeUp()
    {
        $this->domain('world_paid_root_unit', [
            'world_id'=>$this->integer()->notNull(), 'buyer_id'=>$this->integer()->notNull(),
            'purchase_op'=>$this->string(32)->notNull(), 'transfer_id'=>$this->bigInteger()->notNull(),
            'ordinal'=>$this->integer()->notNull(), 'movement_id'=>$this->bigInteger()->notNull(),
            'harvested_at'=>$this->integer()->notNull(), 'source_node'=>$this->integer()->notNull(),
            'cost_cr'=>$this->decimal(20,4)->notNull(), 'item_id'=>$this->integer()->notNull(),
            'active_inventory'=>$this->bigInteger(), 'location_id'=>$this->bigInteger()->notNull(),
            'row_revision'=>$this->integer()->notNull(), 'stack_size'=>$this->integer()->notNull(),
            'closed_at'=>$this->integer(), 'closed_as'=>$this->string(24),
        ], [], [['transfer_id','ordinal'],['purchase_op','ordinal']], [
            ['active_inventory','harvested_at','id'], ['world_id','buyer_id','location_id','active_inventory']
        ]);
    }
}
