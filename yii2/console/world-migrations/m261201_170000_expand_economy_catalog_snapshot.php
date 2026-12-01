<?php
use common\modules\world\support\WorldMigration;

/** A full catalog snapshot can exceed the 64 KiB MySQL TEXT limit. */
class m261201_170000_expand_economy_catalog_snapshot extends WorldMigration
{
    public function safeUp()
    {
        if ($this->db->driverName !== 'mysql') return;
        $table = 'world_economy_profile';
        $column = 'catalog_before_json';
        $schema = $this->db->getTableSchema($table, true);
        if (strtolower($schema->getColumn($column)->dbType) !== 'longtext') {
            $this->alterColumn($table, $column, 'LONGTEXT NOT NULL');
        }
    }
}
