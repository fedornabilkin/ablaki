<?php
use common\modules\world\support\WorldDomainMigration;

/** No import of historic purchases. One active request per cook, one slot per serving. */
final class m270101_190000_dry_pantry extends WorldDomainMigration
{
    public function safeUp()
    {
        $this->domain('world_pantry_job', [
            'world_id'=>$this->integer()->notNull(), 'node_id'=>$this->integer()->notNull(),
            'user_id'=>$this->integer()->notNull(), 'active_user'=>$this->integer(),
            'operation'=>$this->string(32)->notNull(), 'finish_op'=>$this->string(32),
            'intent'=>$this->string(10)->notNull(), 'state'=>$this->string(12)->notNull(),
            'terms'=>$this->string(64)->notNull(), 'presence_revision'=>$this->integer()->notNull(),
            'price'=>$this->decimal(20,4)->notNull(), 'started'=>$this->bigInteger()->notNull(),
            'due'=>$this->bigInteger()->notNull(), 'portion_id'=>$this->integer(),
            'last_income'=>$this->bigInteger()->notNull(), 'carry'=>$this->integer()->notNull(),
            'allowance'=>$this->decimal(20,4)->notNull(),
        ], [], [['operation'],['finish_op'],['world_id','active_user']], [['world_id','user_id','intent','state','id']]);
        $this->domain('world_pantry_input', [
            'receipt'=>$this->string(32)->notNull(), 'root_id'=>$this->integer()->notNull(),
        ], [], [['root_id']], [['receipt']]);
        $this->domain('world_pantry_portion', [
            'world_id'=>$this->integer()->notNull(), 'node_id'=>$this->integer()->notNull(),
            'owner_id'=>$this->integer()->notNull(), 'slot'=>$this->integer(),
            'receipt'=>$this->string(32)->notNull(), 'ordinal'=>$this->integer()->notNull(),
            'cost'=>$this->decimal(20,4)->notNull(), 'made'=>$this->bigInteger()->notNull(),
            'expires'=>$this->bigInteger()->notNull(), 'state'=>$this->string(12)->notNull(),
            'offer_op'=>$this->string(32), 'keep'=>$this->integer(), 'sale_op'=>$this->string(32),
            'used_op'=>$this->string(32),
        ], [], [['receipt','ordinal'],['world_id','owner_id','slot'],['sale_op'],['used_op'],['offer_op']],
            [['node_id','state','expires'],['world_id','owner_id','state','expires']]);
    }
}
