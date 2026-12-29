<?php
use common\modules\world\support\WorldMigration;

final class m261229_080000_camp_survey extends WorldMigration
{
    public function safeUp()
    {
        if (!$this->db->schema->getTableSchema('world_map_cell', true)->getColumn('survey_json')) {
            $this->addColumn('world_map_cell', 'survey_json', $this->text()->null());
        }
    }
}
