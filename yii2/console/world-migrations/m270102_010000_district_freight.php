<?php
use common\modules\world\support\WorldDomainMigration;

/** No import or adjustment of existing inventory or wallets. Null active keys preserve closed receipts. */
final class m270102_010000_district_freight extends WorldDomainMigration
{
    public function safeUp()
    {
        $this->domain('world_pantry_trip', [
            'world_id'=>$this->integer()->notNull(), 'origin'=>$this->integer()->notNull(),
            'destination'=>$this->integer()->notNull(), 'active_destination'=>$this->integer(),
            'carrier'=>$this->integer()->notNull(), 'active_carrier'=>$this->integer(),
            'operation'=>$this->string(32)->notNull(), 'departure'=>$this->string(32),
            'state'=>$this->string(16)->notNull(), 'route'=>$this->string(64)->notNull(),
            'fee'=>$this->decimal(20,4)->notNull(), 'revision'=>$this->integer()->notNull(),
            'distance_mm'=>$this->bigInteger()->notNull(), 'seconds'=>$this->integer()->notNull(),
            'deadline'=>$this->bigInteger()->notNull(), 'arrives'=>$this->bigInteger(),
            'closed_at'=>$this->bigInteger(),
        ], [], [['operation'],['departure'],['active_destination'],['active_carrier']], [['world_id','state','deadline']]);
        $this->domain('world_pantry_fare', [
            'trip_id'=>$this->integer()->notNull(), 'buyer'=>$this->integer()->notNull(),
            'active_buyer'=>$this->integer(), 'slot'=>$this->integer()->notNull(),
            'seller'=>$this->integer()->notNull(), 'portion'=>$this->integer()->notNull(),
            'active_portion'=>$this->integer(), 'portion_terms'=>$this->string(64)->notNull(),
            'operation'=>$this->string(32)->notNull(), 'state'=>$this->string(16)->notNull(),
            'created_at'=>$this->bigInteger()->notNull(), 'closed_at'=>$this->bigInteger(),
            'price'=>$this->decimal(20,4)->notNull(), 'fare'=>$this->decimal(20,4)->notNull(),
            'after_hold'=>$this->decimal(20,4)->notNull(),
        ], [], [['operation'],['active_buyer'],['active_portion']], [['trip_id','state']]);
    }
}
