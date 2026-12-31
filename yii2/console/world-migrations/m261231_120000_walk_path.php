<?php
use common\modules\world\support\WorldMigration;

/** A NULL snapshot is a legacy linear walk, including any walk already in flight. */
final class m261231_120000_walk_path extends WorldMigration
{
    public function safeUp()
    {
        $table = $this->db->schema->getTableSchema('world_presence', true);
        if (!$table || !$table->getColumn('walk_arrives_at')) throw new RuntimeException('Timed presence is required.');
        if (!$table->getColumn('walk_path_json')) {
            $this->addColumn('world_presence', 'walk_path_json', $this->text()->null());
        }
        $col = $this->db->schema->getTableSchema('world_presence', true)->getColumn('walk_path_json');
        if (!$col->allowNull || strtolower($col->dbType) !== 'text' || $col->defaultValue !== null) {
            throw new RuntimeException('Incompatible walk snapshot column.');
        }
    }
}
