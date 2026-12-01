<?php
use common\modules\world\support\WorldMigration;
use yii\db\Query;

class m261201_190000_world_finds extends WorldMigration
{
    public function safeUp()
    {
        $this->table('world_find_policy', [
            'id' => $this->integer()->notNull()->append('PRIMARY KEY'),
            'find_percent' => $this->smallInteger()->notNull()->defaultValue(5),
            'loss_percent' => $this->smallInteger()->notNull()->defaultValue(1),
            'long_walk_seconds' => $this->integer()->notNull()->defaultValue(1800),
        ]);
        $this->table('world_ground_item', [
            'inventory_id' => $this->reference('craft_inventory') . ' NOT NULL PRIMARY KEY',
            'node_id' => $this->reference('world_node') . ' NOT NULL',
            'world_id' => $this->reference('world_node') . ' NOT NULL',
            'x_mm' => $this->bigInteger()->notNull(), 'y_mm' => $this->bigInteger()->notNull(),
            'created_at' => $this->integer()->notNull(),
        ]);
        $this->index('ground_node_items', 'world_ground_item', ['node_id', 'inventory_id']);
        $this->foreign('ground_inventory', 'world_ground_item', 'inventory_id', 'craft_inventory');
        $this->foreign('ground_node', 'world_ground_item', 'node_id', 'world_node');
        if (!(new Query())->from('world_find_policy')->where(['id' => 1])->exists($this->db))
            $this->insert('world_find_policy', ['id' => 1]);
    }
}
