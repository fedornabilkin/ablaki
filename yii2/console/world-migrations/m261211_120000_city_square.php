<?php
use common\modules\world\models\domain\CitySquare;
use common\modules\world\support\{Locks, WorldMigration};

class m261211_120000_city_square extends WorldMigration
{
    public function safeUp()
    {
        $this->db->transaction(function () {
            $locks = new Locks($this->db);
            $locks->row('craft_meta', ['id' => 1]);
            $locks->row('world_registry', ['id' => 1]);
            // Fresh installations of the unified tree used the city default for these starter villages.
            $this->db->createCommand()->update('world_node', ['settlement_kind' => 'village'], [
                'code' => ['north-village', 'south-village'], 'node_type' => 'SETTLEMENT', 'settlement_kind' => 'city',
            ])->execute();
            CitySquare::install($this->db);
        });
    }
}
