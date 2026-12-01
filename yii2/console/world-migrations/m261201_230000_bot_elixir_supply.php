<?php
use common\modules\world\support\WorldMigration;

class m261201_230000_bot_elixir_supply extends WorldMigration
{
    public function safeUp()
    {
        if (!$this->db->getTableSchema('world_npc_policy', true)->getColumn('elixir_supplied_at')) {
            $this->addColumn('world_npc_policy', 'elixir_supplied_at', $this->integer());
        }
    }
}
