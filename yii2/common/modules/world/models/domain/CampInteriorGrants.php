<?php
namespace common\modules\world\models\domain;

use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;

/** Materialise the same rights as the L7 read projection, one locked interior at a time. */
final class CampInteriorGrants
{
    public function __construct(private Connection $db) {}

    private function interiors(): Query
    {
        return (new Query())->select('r.*')->from(['r'=>'world_node'])
            ->innerJoin(['b'=>'world_node'], 'b.id=r.parent_id AND b.owner_user_id=r.owner_user_id')
            ->innerJoin(['c'=>'world_node'], 'c.id=b.parent_id AND c.owner_user_id=b.owner_user_id')
            ->where(['c.node_type'=>'PLOT', 'c.plot_kind'=>'campsite',
                'c.status'=>'active', 'b.status'=>'active', 'r.status'=>'active'])
            ->andWhere(['<>','r.node_type','BED'])->andWhere(['>','r.owner_user_id',0]);
    }

    public function run(bool $apply = false): array
    {
        $totals = ['maps'=>0, 'changed'=>0, 'added'=>0, 'opened'=>0];
        $db = $this->db;
        foreach ($this->interiors()->select('r.id')->orderBy('r.id')->column($db) as $id) {
            $process = function () use ($db, $apply, $id, &$totals) {
                $sql = $this->interiors()->andWhere(['r.id'=>$id])->createCommand($db)->rawSql;
                $lock = $apply && $db->driverName === 'pgsql' ? ' FOR UPDATE' : '';
                if ($lock) $db->createCommand("SET LOCAL lock_timeout = '2s'")->execute();
                $node = $db->createCommand($sql . $lock)->queryOne();
                if (!$node) return;
                $survey = CampSurvey::forNode($db, $node);
                if ($survey?->level !== 7) return;
                ++$totals['maps'];
                $rows = $db->createCommand('SELECT * FROM world_map_cell WHERE parent_id=:id' . $lock, [':id'=>$id])->queryAll();
                $changed = false;
                foreach ($survey->withInheritedCells($rows) as $i => $cell) {
                    if ($cell['state'] !== 'open' || ($rows[$i]['state'] ?? null) === 'open'
                        || !WorldLayout::contains($node, $cell['x'], $cell['y'])) continue;
                    $exists = isset($rows[$i]);
                    ++$totals[$exists ? 'opened' : 'added'];
                    $changed = true;
                    if (!$apply) continue;
                    $where = ['parent_id'=>$id,'x'=>$cell['x'],'y'=>$cell['y']];
                    $values = ['state'=>'open','updated_at'=>time()];
                    $count = $exists
                        ? $db->createCommand()->update('world_map_cell', $values, $where + ['id'=>$rows[$i]['id'], 'state'=>'discovered'])->execute()
                        : $db->createCommand()->insert('world_map_cell', $where + $values + ['created_at'=>time(),'price'=>'0.0000'])->execute();
                    if ($count !== 1) throw new \RuntimeException('Interior changed during grant');
                }
                if (!$changed) return;
                ++$totals['changed'];
                if ($apply) $db->createCommand()->update('world_node', ['revision'=>new Expression('[[revision]]+1'), 'updated_at'=>time()], ['id'=>$id])->execute();
            };
            if ($apply) $db->transaction($process);
            else $process();
        }
        return $totals;
    }
}
