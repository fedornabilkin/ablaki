<?php
use common\modules\world\support\WorldMigration;

/** A single accepted walking segment belongs to the existing personal location row. */
class m261201_150000_world_travel extends WorldMigration
{
    public function safeUp()
    {
        $columns = [
            'walk_world_id' => $this->integer(),
            'walk_from_x_mm' => $this->bigInteger(), 'walk_from_y_mm' => $this->bigInteger(),
            'walk_to_x_mm' => $this->bigInteger(), 'walk_to_y_mm' => $this->bigInteger(),
            'walk_started_at' => $this->bigInteger(), 'walk_arrives_at' => $this->bigInteger(),
            'walk_speed_mm_s' => $this->integer(),
        ];
        foreach ($columns as $name => $type) {
            if (!$this->db->getTableSchema('world_presence', true)->getColumn($name)) {
                $this->addColumn('world_presence', $name, $type);
            }
        }
        $this->db->schema->refreshTableSchema('world_presence');
    }
}
