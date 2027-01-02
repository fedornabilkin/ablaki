<?php
use common\modules\world\support\WorldMigration;

/** A read-only projection, no copy of mutable node state. Never rewrite a route or an anchor. */
final class m270102_181000_world_space_v1 extends WorldMigration
{
    public function safeUp()
    {
        $pg = $this->db->driverName === 'pgsql';
        if ($pg) {
            $this->db->createCommand('SELECT pg_advisory_xact_lock(270102,181000)')->queryScalar();
        }
        $type = $this->db->driverName === 'mysql' ? 'SIGNED' : 'BIGINT';
        $sql = "SELECT l.descendant_id AS node_id, COUNT(*) AS levels,
            CAST(SUM(CAST(a.position_x AS $type)*m.pitch) AS $type) AS x_mm,
            CAST(SUM(CAST(a.position_y AS $type)*m.pitch) AS $type) AS z_mm
            FROM world_node_closure l
            JOIN world_node a ON a.id=l.ancestor_id
            JOIN (
                SELECT n.id, CASE
                    WHEN n.parent_id IS NULL THEN 0
                    WHEN n.node_type='COUNTRY' THEN 50000000
                    WHEN p.node_type IN ('WORLD','COUNTRY') THEN 10000000
                    WHEN p.node_type='REGION' THEN 1000000
                    WHEN p.node_type='SETTLEMENT' THEN 50000
                    WHEN p.node_type='PLOT' AND g.node_type='SETTLEMENT' THEN 10000
                    WHEN p.node_type IN ('PLOT','BUILDING') THEN 2000
                    ELSE 1000 END AS pitch
                FROM world_node n LEFT JOIN world_node p ON p.id=n.parent_id
                LEFT JOIN world_node g ON g.id=p.parent_id
            ) m ON m.id=a.id
            GROUP BY l.descendant_id";
        if ($pg) {
            $exists = $this->db->createCommand("SELECT relkind FROM pg_class WHERE oid=to_regclass('world_space_v1')")->queryScalar();
            if ($exists !== false && $exists !== 'v') throw new RuntimeException('Expected the world_space_v1 view.');
        } else {
            $exists = $this->db->schema->getTableSchema('world_space_v1', true);
        }
        if (!$exists) $this->execute("CREATE VIEW world_space_v1 AS $sql");
        $this->db->createCommand('SELECT node_id, levels, x_mm, z_mm FROM world_space_v1 WHERE 1=0')->queryAll();
    }
}
