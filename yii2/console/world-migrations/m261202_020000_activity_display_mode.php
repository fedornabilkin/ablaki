<?php
use common\modules\world\support\WorldMigration;

class m261202_020000_activity_display_mode extends WorldMigration
{
    public function safeUp()
    {
        if (!$this->db->getTableSchema('world_activity',true)->getColumn('display_mode')) {
            $this->addColumn('world_activity','display_mode',$this->string(12)->notNull()->defaultValue('ranked'));
        }
    }
}
