<?php
use common\modules\world\models\domain\BuilderElixir;
use common\modules\world\support\{Locks, WorldMigration};

class m261204_140000_builder_elixir extends WorldMigration
{
    public function safeUp()
    {
        $this->db->transaction(function () {
            (new Locks($this->db))->row('craft_meta', ['id' => 1]);
            BuilderElixir::seed($this->db);
        });
    }
}
