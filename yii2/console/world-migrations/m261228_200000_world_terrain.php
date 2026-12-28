<?php
use common\modules\world\models\domain\WorldTerrain;
use common\modules\world\support\WorldMigration;
use yii\db\Query;

class m261228_200000_world_terrain extends WorldMigration
{
    public function safeUp()
    {
        $schema = $this->db->schema->getTableSchema('world_node', true);
        if (!$schema->getColumn('terrain_v1')) {
            $this->addColumn('world_node', 'terrain_v1', $this->string(25)->null());
        }
        $query = (new Query())->from('world_node')->where(['terrain_v1' => null, 'node_type' => ['SETTLEMENT', 'PLOT']])->orderBy('id');
        if (!$schema->getColumn('plot_kind') && $this->db->schema->getTableSchema('world_plot')) {
            $query->select(['world_node.*', 'p.plot_kind'])->leftJoin(['p' => 'world_plot'], 'p.node_id=world_node.id');
        }
        foreach ($query->each(200, $this->db) as $row) {
            $grid = WorldTerrain::grid($row);
            if ($grid !== null) $this->db->createCommand()->update('world_node', ['terrain_v1' => $grid],
                ['id' => $row['id'], 'terrain_v1' => null])->execute();
        }
    }
}
