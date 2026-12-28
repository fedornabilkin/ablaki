<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\Locks;
use yii\db\{Connection,Expression,Query};

/** One authorised terrain-only regeneration. Entrypoint requires the verified test cluster. */
final class TestTerrainRefresh
{
    private const ACTION = 'world.test.terrain.v2';

    public function __construct(private readonly Connection $db) {}

    public function run(): array
    {
        $db = $this->db;
        return $db->transaction(function () use ($db) {
            $db->createCommand("SET LOCAL lock_timeout='3s'")->execute();
            $world = EconomyRuntime::world($db);
            $registry = (new Locks($db))->row('world_registry', ['id'=>1]);
            if (!$world || (int)$registry['active_world_id'] !== $world) throw new \RuntimeException('Active world changed.');
            $bot = (int)(new NpcInfrastructure($db))->policy($world)['bot_user_id'];
            if (!$bot) throw new \RuntimeException('Missing active world bot.');
            $done = (new Query())->select('after_json')->from('world_audit')->where(['action'=>self::ACTION,'node_id'=>$world])->scalar($db);
            if ($done) return ['changed'=>false] + json_decode($done,true,512,JSON_THROW_ON_ERROR)['summary'];

            $rows = $db->createCommand("SELECT id, root_id, parent_id, node_type, plot_kind, position_x, position_y, terrain_v1
                FROM world_node WHERE root_id=:world AND status<>'archived'
                AND (node_type='SETTLEMENT' OR (node_type='PLOT' AND plot_kind='campsite'))
                ORDER BY id FOR UPDATE", [':world'=>$world])->queryAll();
            $before = $cities = $after = [];
            foreach ($rows as $row) {
                $before[$row['id']] = $row['terrain_v1'];
                unset($row['terrain_v1']);
                if ($row['node_type'] === 'SETTLEMENT') $cities[$row['id']] = WorldTerrain::grid($row);
            }
            if (!$cities) throw new \RuntimeException('No cities on test.');
            foreach ($rows as $row) {
                $id = $row['id'];
                unset($row['terrain_v1']);
                $land = $cities[$id] ?? WorldTerrain::grid($row, $cities[$row['parent_id']] ?? throw new \RuntimeException('Missing settlement.'));
                if (!preg_match('/^[0-5]{25}$/D', $land)) throw new \RuntimeException('Invalid terrain.');
                $after[$id] = $land;
                if ($land !== $before[$id]) {
                    $count = $db->createCommand()->update('world_node', ['terrain_v1'=>$land], ['id'=>$id,'root_id'=>$world])->execute();
                    if ($count !== 1) throw new \RuntimeException('Terrain update lost.');
                }
            }
            $saved = (new Query())->select(['terrain_v1','id'])->from('world_node')->where(['id'=>array_keys($after)])->indexBy('id')->column($db);
            if ($saved != $after) throw new \RuntimeException('Terrain verification failed.');
            $summary = ['cities'=>count($cities),'camps'=>count($rows)-count($cities),'updated'=>count(array_diff_assoc($after,$before))];
            $op = bin2hex(random_bytes(16));
            $db->createCommand()->insert('game_operation', ['id'=>$op,'user_id'=>$bot,'type'=>self::ACTION,'created_at'=>time()]
                + EconomyRuntime::operationContext($db,['node_id'=>$world]))->execute();
            (new WorldTree($db))->audit($bot,self::ACTION,'Обновление рельефа на test', ['tiles'=>$before],
                ['id'=>$world,'summary'=>$summary,'tiles'=>$after],$op);
            $db->createCommand()->update('world_registry',['content_revision'=>new Expression('content_revision+1')],['id'=>1])->execute();
            return ['changed'=>true]+$summary;
        });
    }
}
