<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\{CanonicalJson, Locks};
use yii\db\{Connection, Expression, Query, Transaction};

/** One local translation. No recreation, transfer of ownership or changes to inventories. */
final class TerritoryCentre
{
    public function __construct(private Connection $db) {}

    public static function reserved(Connection $db, array $node, int $x, int $y): bool
    {
        return !$x && !$y && self::standard($node) && CampSurvey::forNode($db, $node)?->level === 6;
    }

    private static function standard(array $node): bool
    {
        return (int)$node['map_width'] === 5 && (int)$node['map_height'] === 5
            && (int)$node['map_origin_x'] === -2 && (int)$node['map_origin_y'] === -2;
    }

    private function children(int $id): array
    {
        return (new Query())->from('world_node')->where(['parent_id'=>$id])->andWhere(['<>','status','archived'])
            ->orderBy('id')->all($this->db);
    }

    private function cells(int $id): array
    {
        $cells = [];
        foreach ((new Query())->from('world_map_cell')->where(['parent_id'=>$id])->all($this->db) as $p) {
            $cells[$p['x'].':'.$p['y']] = $p;
        }
        return $cells;
    }

    /** Preview and apply both recompute the plan. A changed plan cannot be approved by an earlier preview. */
    public function plan(int $id): array
    {
        $map = (new Query())->from('world_node')->where(['id'=>$id, 'status'=>'active'])->one($this->db);
        if (!$map || !self::standard($map) || CampSurvey::forNode($this->db, $map)?->level !== 6) return ['status'=>'unsupported'];
        $camp = (new Query())->from('world_node')->where(['id'=>$map['parent_id'], 'status'=>'active'])->one($this->db);
        $occupied = [];
        foreach ((new PlacementProvisioner($this->db))->equipmentCells($id) as $p) $occupied[$p['x'].':'.$p['y']] = true;
        if (isset($occupied['0:0'])) return ['status'=>'equipment'];
        $target = null;
        foreach ($this->children($id) as $node) {
            $shape = WorldMapGeometry::cells($node['footprint_json'], $node['position_x'], $node['position_y']);
            foreach ($shape as $p) {
                $k = $p['x'].':'.$p['y'];
                if (isset($occupied[$k]) || !WorldLayout::contains($map, $p['x'], $p['y'])) return ['status'=>'overlap'];
                $occupied[$k] = true;
                if ($k === '0:0') { $target = $node; $footprint = $shape; }
            }
        }
        if (!$target) return ['status'=>'clear'];
        if (!$camp || !$camp['owner_user_id'] || $camp['owner_user_id'] != $map['owner_user_id']
            || $target['owner_user_id'] != $map['owner_user_id']) return ['status'=>'owner'];
        if ($target['status'] !== 'active' || ($target['node_type'] === 'BED' && empty($target['unlocked']))) return ['status'=>'locked'];
        $rows = $this->cells($camp['id']);
        $source = $rows[$map['position_x'].':'.$map['position_y']] ?? null;
        if (!$source || $source['state'] !== 'open') return ['status'=>'parent'];
        $data = CampSurveyGrants::read($source['survey_json'], SurveyLine::EMPTY);
        $cells = $this->cells($id);
        $real = SurveyLine::EMPTY;
        foreach ($cells as $p) {
            if (!WorldLayout::contains($map, $p['x'], $p['y'])) return ['status'=>'bounds'];
            $real[SurveyLine::index($p['x'],$p['y'])] = $p['state'] === 'open' ? '2' : '1';
        }
        $strip = CampSurveyGrants::forCell($source, $rows, $data, $real, $map);
        foreach ($strip as $i) if ($real[$i] !== '2') return ['status'=>'entry'];
        // Prefer a free plot in the inner courtyard. Keep the entire entrance unobstructed.
        foreach ([1,2] as $radius) for ($y=-2;$y<=2;++$y) for ($x=-2;$x<=2;++$x) {
            if (max(abs($x),abs($y)) !== $radius) continue;
            $dx = $x - $target['position_x']; $dy = $y - $target['position_y'];
            $grants = [];
            foreach ($footprint as $p) {
                $a = $p['x']+$dx; $b = $p['y']+$dy; $key = "$a:$b";
                if (isset($occupied[$key]) || !WorldLayout::contains($map,$a,$b)
                    || in_array(SurveyLine::index($a,$b), $strip, true)) continue 2;
                $old = $cells[$key] ?? null;
                if (!$old || $old['state'] !== 'open') $grants[] = ['x'=>$a,'y'=>$b,'previous'=>$old];
            }
            $json = null;
            if ($target['footprint_json']) {
                $vertices = json_decode($target['footprint_json'],true,16,JSON_THROW_ON_ERROR);
                foreach ($vertices as &$v) { $v['x'] += $dx; $v['y'] += $dy; }
                $json = WorldMapGeometry::normalize(CanonicalJson::encode($vertices),$x,$y);
            }
            return ['status'=>'move','camp'=>(int)$camp['id'],'parent'=>$id,'node'=>(int)$target['id'],
                'revision'=>(int)$target['revision'],'map_revision'=>(int)$map['revision'],'owner'=>(int)$map['owner_user_id'],
                'x'=>$x,'y'=>$y,'polygon'=>$json,'grants'=>$grants];
        }
        return ['status'=>'full'];
    }

    public function apply(array $plan): void
    {
        if ($plan['status'] !== 'move') return;
        $db = $this->db;
        $transaction = $db->getTransaction() ? $db->beginTransaction() : $db->beginTransaction(Transaction::SERIALIZABLE);
        try {
            $locks = new Locks($db);
            $locks->owners([$plan['owner']]);
            $locks->nodes([$plan['camp'], $plan['parent'], $plan['node']]);
            $checked = $this->plan($plan['parent']);
            if ($checked !== $plan) throw new \RuntimeException('Territory changed. Preview again.');
            foreach ($plan['grants'] as $p) {
                $where = ['parent_id'=>$plan['parent'],'x'=>$p['x'],'y'=>$p['y']];
                $values = ['state'=>'open','updated_at'=>time()];
                if (!$p['previous']) {
                    $db->createCommand()->insert('world_map_cell',$where+$values+['price'=>'0.0000','created_at'=>time()])->execute();
                } elseif ($db->createCommand()->update('world_map_cell',$values,$where+['id'=>$p['previous']['id'],'state'=>'discovered'])->execute() !== 1) {
                    throw new \RuntimeException('Cell changed.');
                }
            }
            $revision = ['updated_at'=>time(), 'revision'=>new Expression('[[revision]]+1')];
            $moved = $db->createCommand()->update('world_node',$revision+[
                'position_x'=>$plan['x'],'position_y'=>$plan['y'],'footprint_json'=>$plan['polygon']],
                ['id'=>$plan['node'],'parent_id'=>$plan['parent'],'revision'=>$plan['revision'],'owner_user_id'=>$plan['owner']])->execute();
            if ($moved !== 1 || $this->plan($plan['parent'])['status'] !== 'clear') throw new \RuntimeException('Translation failed.');
            $db->createCommand()->update('world_node',$revision,['id'=>[$plan['parent'],$plan['camp']]])->execute();
            $transaction->commit();
        } catch (\Throwable $e) { $transaction->rollBack(); throw $e; }
    }
}
