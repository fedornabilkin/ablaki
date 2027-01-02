<?php
use common\modules\world\support\WorldDomainMigration;

/** No changes to existing buildings, budgets or templates. */
final class m270102_030000_estate_receipts extends WorldDomainMigration
{
    public function safeUp()
    {
        $this->domain('world_estate_receipt', [
            'world_id'=>$this->integer()->notNull(),'site_id'=>$this->integer()->notNull(),
            'house_id'=>$this->integer()->notNull(),'user_id'=>$this->integer()->notNull(),
            'build_id'=>$this->integer()->notNull(),'kind'=>$this->string(12)->notNull(),
            'number'=>$this->smallInteger()->notNull(),'version'=>$this->integer()->notNull(),
            'operation'=>$this->string(32)->notNull(),'terms_digest'=>$this->string(64)->notNull(),
            'estimate_json'=>$this->text()->notNull(),'goods_json'=>$this->text()->notNull(),
            'price'=>$this->decimal(20,4)->notNull(),'work_to'=>$this->integer()->notNull(),
            'ready_at'=>$this->bigInteger()->notNull(),
            'paused'=>$this->smallInteger()->notNull()->defaultValue(0),
            'created_at'=>$this->bigInteger()->notNull(),'finished_at'=>$this->bigInteger(),
        ],[],[['operation'],['build_id','number'],['world_id','site_id','kind','number']],
            [['world_id','site_id','house_id','kind','version']]);
    }
}
