<?php
namespace common\modules\world\models\domain;

use yii\db\Connection;
use yii\db\Query;

/** Explicit offline CLI entry point. No site pause, world initialisation or financial commands. */
final class AtlasRollout
{
    private const LAND = 'm261228_200000_world_terrain';
    private const SURVEY = 'm261229_080000_camp_survey';

    public function __construct(private Connection $db) {}

    private function schema(string $table, string $field, string $type, bool $prepare): void
    {
        $column = $this->db->schema->getTableSchema($table, true)->getColumn($field);
        if (!$column && $prepare) {
            // Release the DDL lock before scanning or filling the first row.
            $this->db->createCommand()->addColumn($table, $field, $type.' NULL')->execute();
            $column = $this->db->schema->getTableSchema($table, true)->getColumn($field);
        }
        if (!$column || !$column->allowNull || ($type === 'varchar(25)'
            ? ($column->dbType !== 'varchar' || (int)$column->size !== 25)
            : $column->dbType !== $type)) throw new \RuntimeException('Unexpected atlas column.');
    }

    private function finish(string $version): void
    {
        $this->db->createCommand()->insert('migration', ['version'=>$version,'apply_time'=>time()])->execute();
    }

    private function terrain(): int
    {
        $db = $this->db;
        $base = (new Query())->from('world_node')->where(['terrain_v1'=>null])->andWhere(['or',
            ['node_type'=>'SETTLEMENT'], ['node_type'=>'PLOT','plot_kind'=>'campsite']]);
        $count = 0;
        while ($rows = (clone $base)->orderBy('id')->limit(25)->all($db)) {
            $db->transaction(static function () use ($db, $rows) {
                foreach ($rows as $n) {
                    $grid = WorldTerrain::grid($n);
                    $guard = array_intersect_key($n,array_flip(['id','revision','position_x','position_y','root_id','parent_id','plot_kind','node_type','terrain_v1']));
                    if ($grid === null || $db->createCommand()->update('world_node',['terrain_v1'=>$grid],$guard)->execute() !== 1)
                        throw new \RuntimeException('Terrain changed. Repeat preparation.');
                }
            });
            $count += count($rows);
        }
        return $count;
    }

    public function run(string $mode, string $expected = ''): array
    {
        $db = $this->db;
        if (!in_array($mode,['prepare','preview','apply','verify','preview-interiors','apply-interiors','verify-interiors'],true) || $db->driverName !== 'pgsql' || $db->getTransaction()
            || (int)$db->createCommand('SHOW server_version_num')->queryScalar() < 160000
            || !$db->createCommand('SELECT pg_try_advisory_lock(7260927,120402)')->queryScalar()) {
            throw new \RuntimeException('Expected an idle PostgreSQL release session.');
        }
        try {
            $db->createCommand("SET lock_timeout='500ms'")->execute();
            $db->createCommand("SET statement_timeout='5s'")->execute();
            $done = (new Query())->select('version')->from('migration')->column($db);
            $versions = array_map(static fn($f)=>basename($f,'.php'),glob(\Yii::getAlias('@console/world-migrations/m*.php')));
            $pending = array_values(array_diff($versions,$done));
            $prepare = $mode==='prepare';
            $this->checkSites();
            if (!$versions || !in_array('m261211_120000_city_square',$done,true)
                || ($pending && (!$prepare || !in_array($pending,[[self::LAND,self::SURVEY],[self::SURVEY]],true)))) {
                throw new \RuntimeException('Unexpected pending migrations.');
            }
            $this->schema('world_node','terrain_v1','varchar(25)',in_array(self::LAND,$pending,true));
            $changed = $prepare ? $this->terrain() : 0;
            if (in_array(self::LAND,$pending,true)) $this->finish(self::LAND);
            $this->schema('world_map_cell','survey_json','text',in_array(self::SURVEY,$pending,true));
            if (in_array(self::SURVEY,$pending,true)) $this->finish(self::SURVEY);
            if ($prepare) return ['terrain_filled'=>$changed,'migrations'=>count($pending)];
            $job = new CampSurveyBackfill($db);
            $plan = $job->run();
            if ($mode==='preview') return $plan;
            $this->guard($plan);
            if ($mode==='apply') {
                if ($expected !== implode('/',[$plan['camps'],$plan['strips'],$plan['new_level6'],$plan['real_updates']])) {
                    throw new \RuntimeException('Preview changed. Recheck before applying.');
                }
                $job->run(true, true);
            }
            $result = $job->run();
            $this->guard($result);
            if ($result['new_level6'] || $result['parent_updates'] || $result['real_updates']
                || $result['level6_verified']!==3*$result['strips'] || $result['level7_verified']!==75*$result['strips']) {
                throw new \RuntimeException('Atlas verification incomplete. Inspect and preview again.');
            }
            if (!str_ends_with($mode, '-interiors')) return $result;
            // Do not infer this second grant from the number of strips. Some rooms
            // predate their parent strip, and closed garden beds remain excluded.
            $interiors = new CampInteriorGrants($db);
            $counts = $interiors->run();
            if ($mode === 'preview-interiors') return $counts;
            if ($mode === 'apply-interiors') {
                if ($expected !== implode('/', array_values($counts))) {
                    throw new \RuntimeException('Interior preview changed. Recheck before applying.');
                }
                $interiors->run(true);
                $counts = $interiors->run();
            }
            if ($counts['changed'] || $counts['added'] || $counts['opened']) {
                throw new \RuntimeException('Interior grants incomplete.');
            }
            return $counts;
        } finally {
            $db->createCommand('SELECT pg_advisory_unlock(7260927,120402)')->queryScalar();
            $db->createCommand('RESET lock_timeout')->execute();
            $db->createCommand('RESET statement_timeout')->execute();
        }
    }

    private function checkSites(): void
    {
        $invalid = $this->db->createCommand(<<<'SQL'
WITH camps AS (
    SELECT id, owner_user_id, map_width, map_height, map_origin_x, map_origin_y
    FROM world_node
    WHERE node_type = 'PLOT' AND plot_kind = 'campsite' AND status = 'active'
), buildings AS (
    SELECT b.id, b.owner_user_id, b.map_width, b.map_height, b.map_origin_x, b.map_origin_y,
           c.owner_user_id IS NOT NULL AND b.owner_user_id IS NOT DISTINCT FROM c.owner_user_id
           AND (b.node_type = 'PLOT' AND b.plot_kind = 'campsite') IS NOT TRUE AS same_site
    FROM camps c JOIN world_node b ON b.parent_id = c.id AND b.status = 'active'
), levels AS (
    SELECT 5 AS lvl, owner_user_id IS NOT NULL AS same_site,
           map_width, map_height, map_origin_x, map_origin_y FROM camps
    UNION ALL
    SELECT 6, same_site, map_width, map_height, map_origin_x, map_origin_y FROM buildings
    UNION ALL
    SELECT 7, r.owner_user_id IS NOT DISTINCT FROM b.owner_user_id,
           r.map_width, r.map_height, r.map_origin_x, r.map_origin_y
    FROM buildings b JOIN world_node r ON r.parent_id = b.id AND r.status = 'active'
    WHERE b.same_site
)
SELECT count(*) FROM levels
WHERE NOT same_site OR (map_width,map_height,map_origin_x,map_origin_y)
    IS DISTINCT FROM (5,5,-2,-2)
SQL)->queryScalar();
        if ($invalid) throw new \RuntimeException('Review map geometry and owners before rollout.');
    }

    private function guard(array $plan): void
    {
        if ($plan['other_owner'] || $plan['short_maps'] || !$plan['camps'] || !$plan['strips'])
            throw new \RuntimeException('Manual review of map exceptions required.');
    }
}
