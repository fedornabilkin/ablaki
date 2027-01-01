<?php
use common\modules\world\support\WorldDomainMigration;

/** One prepared serving per row. Never infer stock from old payments or undated inventory. */
final class m270101_160000_canteen_lots extends WorldDomainMigration
{
    public function safeUp()
    {
        $this->domain('world_canteen_lot', [
            'world_id'=>$this->integer()->notNull(), 'owner_id'=>$this->integer()->notNull(),
            'kitchen_id'=>$this->integer()->notNull(), 'source_node'=>$this->integer()->notNull(),
            'item_id'=>$this->integer()->notNull(), 'inventory_id'=>$this->integer()->notNull(),
            'inventory_revision'=>$this->integer()->notNull(), 'recipe_revision'=>$this->integer()->notNull(),
            'roots'=>$this->integer()->notNull(), 'cooked_op'=>$this->string(32)->notNull(),
            'cooked_at'=>$this->integer()->notNull(), 'expires_game_at'=>$this->bigInteger()->notNull(),
            'delivered_op'=>$this->string(32), 'delivered_at'=>$this->integer(),
            'state'=>$this->string(16)->notNull(), 'remaining'=>$this->integer()->notNull(),
            'closed_at'=>$this->integer(), 'sale_op'=>$this->string(32), 'transfer_id'=>$this->integer(),
            'paid_cr'=>$this->decimal(20,4), 'net_cr'=>$this->decimal(20,4),
        ], [], [['cooked_op'],['delivered_op'],['sale_op'],['transfer_id']], [
            ['kitchen_id','state','expires_game_at'], ['world_id','state','expires_game_at'],
        ]);
        $this->domain('world_canteen_freight', [
            'world_id'=>$this->integer()->notNull(), 'kitchen_id'=>$this->integer()->notNull(),
            'source_transfer'=>$this->integer()->notNull(), 'commitment_id'=>$this->integer()->notNull(),
            'state'=>$this->string(16)->notNull(), 'roots'=>$this->integer()->notNull(),
            'rate_cr'=>$this->decimal(20,4)->notNull(), 'expires_game_at'=>$this->bigInteger()->notNull(),
            'closed_at'=>$this->integer(),
        ], [], [['source_transfer'],['commitment_id']], [['kitchen_id','state'],['world_id','state','expires_game_at']]);
    }
}
