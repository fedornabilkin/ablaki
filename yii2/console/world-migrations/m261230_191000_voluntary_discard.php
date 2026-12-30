<?php
use common\modules\world\support\WorldMigration;

final class m261230_191000_voluntary_discard extends WorldMigration
{
    public function safeUp()
    {
        // NULL includes every legacy stack, random loss and unclaimed find.
        if (!$this->db->schema->getTableSchema('world_ground_item', true)->getColumn('voluntary')) {
            $this->addColumn('world_ground_item', 'voluntary', $this->smallInteger()->null());
        }
        $this->table('world_cleanup', [
            'user_id'=>$this->integer()->notNull()->append('PRIMARY KEY'),
            'lot_id'=>$this->bigInteger()->null()->unique(),
            'expires_at'=>$this->integer()->notNull(),
            'city_id'=>$this->bigInteger()->notNull(),
            'cargo_json'=>$this->text()->null(),
        ]);
    }
}
