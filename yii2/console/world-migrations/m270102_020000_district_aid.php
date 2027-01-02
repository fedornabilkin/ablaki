<?php
use common\modules\world\support\WorldDomainMigration;

/** Empty by design. The first explicit choice can only assess subsequent payments. */
final class m270102_020000_district_aid extends WorldDomainMigration
{
    public function safeUp()
    {
        $this->domain('world_aid_choice', [
            'world_id'=>$this->integer()->notNull(),'city_id'=>$this->integer()->notNull(),
            'user_id'=>$this->integer()->notNull(),'enabled'=>$this->smallInteger()->notNull(),
            'operation'=>$this->string(32)->notNull(),'after_transfer'=>$this->bigInteger()->notNull(),
            'created_at'=>$this->bigInteger()->notNull(),
        ],[],[['operation']],[['world_id','user_id','id']]);
        $this->domain('world_aid_entry', [
            'world_id'=>$this->integer()->notNull(),'city_id'=>$this->integer()->notNull(),
            'user_id'=>$this->integer()->notNull(),'choice_id'=>$this->integer()->notNull(),
            'kind'=>$this->string(12)->notNull(),'game_at'=>$this->bigInteger()->notNull(),
            'basis_id'=>$this->bigInteger(),'transfer_id'=>$this->bigInteger()->notNull(),
            'need'=>$this->string(64),'starts'=>$this->bigInteger(),
            'amount'=>$this->decimal(20,4)->notNull(),'created_at'=>$this->bigInteger()->notNull(),
        ],[],[['basis_id'],['transfer_id'],['need']],[['world_id','user_id','kind','id'],['world_id','city_id','id']]);
    }
}
