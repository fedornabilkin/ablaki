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

    /** The (parent_id,0,0) cell points at the map itself, never a self-child in the tree. */
    public function binding(array $map, array $parent, array $cells, array $equipment): ?int
    {
        if ($map['status'] !== 'active' || !self::standard($map) || $parent['node_type'] !== 'PLOT'
            || ($parent['plot_kind'] ?? null) !== 'campsite' || $parent['status'] !== 'active'
            || $map['parent_id'] != $parent['id'] || $map['root_id'] != $parent['root_id']) return null;
        $owned = false;
        foreach ($cells as $p) if (!$p['x'] && !$p['y']) $owned = $p['state'] === 'open';
        if (!$owned) return null;
        foreach ($equipment as $p) if (!$p['x'] && !$p['y']) return null;
        // A hidden child also occupies its footprint. Do not send its ID or status.
        $possible = (new Query())->select(['position_x','position_y','footprint_json'])->from('world_node')
            ->where(['parent_id'=>$map['id']])->andWhere(['<>','status','archived'])
            ->andWhere(['or',['position_x'=>0,'position_y'=>0],['not',['footprint_json'=>null]]])->all($this->db);
        foreach ($possible as $c) if (WorldMapGeometry::covers($c['footprint_json'], $c['position_x'], $c['position_y'], 0, 0)) return null;
        return (int)$map['id'];
    }

    private function safeTarget(array $node): bool
    {
        $id = (int)$node['id'];
        $subtree = (new Query())->select('descendant_id')->from('world_node_closure')->where(['ancestor_id'=>$id]);
        if ((new Query())->from('world_premises_purchase')->where(['room_id'=>$subtree])
            ->andWhere(['<>','user_id',$node['owner_user_id']])->exists($this->db)) return false;
        if ((new Query())->from('world_node')->where(['id'=>$subtree])->andWhere(['<>','status','archived'])
            ->andWhere(['or',['owner_user_id'=>null],['<>','owner_user_id',$node['owner_user_id']]])->exists($this->db)) return false;
        return !(new Query())->from('world_presence')->where(['node_id'=>$subtree])
            ->andWhere(['>','walk_arrives_at',time()])->exists($this->db);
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
        $cells = $this->cells($id);
        if (($cells['0:0']['state'] ?? null) !== 'open') return ['status'=>'missing'];
        if (!$target) return ['status'=>'clear'];
        if (!$camp || !$camp['owner_user_id'] || $camp['owner_user_id'] != $map['owner_user_id']
            || $target['owner_user_id'] != $map['owner_user_id']) return ['status'=>'owner'];
        if ($target['status'] !== 'active' || ($target['node_type'] === 'BED' && empty($target['unlocked']))) return ['status'=>'locked'];
        if (!$this->safeTarget($target)) return ['status'=>'dependency'];
        foreach ([[$camp, $map], [$map, $target]] as [$ancestor, $child]) {
            if ($ancestor['root_id'] != $child['root_id'] || !(new Query())->from('world_node_closure')
                ->where(['ancestor_id'=>$ancestor['id'],'descendant_id'=>$child['id'],'distance'=>1])->exists($this->db))
                return ['status'=>'link'];
        }
        $rows = $this->cells($camp['id']);
        $source = $rows[$map['position_x'].':'.$map['position_y']] ?? null;
        if (!$source || $source['state'] !== 'open') return ['status'=>'parent'];
        $data = CampSurveyGrants::read($source['survey_json'], SurveyLine::EMPTY);
        $real = SurveyLine::EMPTY;
        foreach ($cells as $p) {
            if (!WorldLayout::contains($map, $p['x'], $p['y'])) return ['status'=>'bounds'];
            $real[SurveyLine::index($p['x'],$p['y'])] = $p['state'] === 'open' ? '2' : '1';
        }
        $strip = CampSurveyGrants::forCell($source, $rows, $data, $real, $map);
        // A missing historic strip is not a request for extra gifts. Keep its axis clear.
        // Minimise the actual displacement of the whole footprint, not its bounding ring.
        $best = $score = null;
        for ($y=-2;$y<=2;++$y) for ($x=-2;$x<=2;++$x) {
            $dx = $x - $target['position_x']; $dy = $y - $target['position_y'];
            $grants = [];
            foreach ($footprint as $p) {
                $a = $p['x']+$dx; $b = $p['y']+$dy; $key = "$a:$b";
                if (isset($occupied[$key]) || !WorldLayout::contains($map,$a,$b)
                    || in_array(SurveyLine::index($a,$b), $strip, true)) continue 2;
                $old = $cells[$key] ?? null;
                // Leave paid or surveyed nested plots independently accessible.
                if ($old && (!in_array($old['state'],['open','discovered'],true) || $old['survey_json'] !== null
                    || ($old['state'] === 'discovered' && (float)$old['price'] > 0))) continue 2;
                if (!$old || $old['state'] !== 'open') $grants[] = ['x'=>$a,'y'=>$b,'previous'=>$old];
            }
            $candidate = [$dx*$dx + $dy*$dy, count($grants), $y, $x];
            if ($score !== null && $score <= $candidate) continue;
            $score = $candidate;
            $json = null;
            if ($target['footprint_json']) {
                $vertices = json_decode($target['footprint_json'],true,16,JSON_THROW_ON_ERROR);
                foreach ($vertices as &$v) { $v['x'] += $dx; $v['y'] += $dy; }
                $json = WorldMapGeometry::normalize(CanonicalJson::encode($vertices),$x,$y);
            }
            $best = ['status'=>'move','camp'=>(int)$camp['id'],'parent'=>$id,'node'=>(int)$target['id'],
                'revision'=>(int)$target['revision'],'map_revision'=>(int)$map['revision'],'owner'=>(int)$map['owner_user_id'],
                'x'=>$x,'y'=>$y,'polygon'=>$json,'grants'=>$grants];
        }
        return $best ?? ['status'=>'full'];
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
            if ($db->driverName === 'pgsql') {
                $db->createCommand('SELECT id FROM world_map_cell WHERE parent_id IN (:camp,:map) ORDER BY id FOR UPDATE',
                    [':camp'=>$plan['camp'], ':map'=>$plan['parent']])->queryColumn();
            }
            $checked = $this->plan($plan['parent']);
            if ($checked['status'] === 'clear') {
                $same = (new Query())->from('world_node')->where(['id'=>$plan['node'],'parent_id'=>$plan['parent'],
                    'owner_user_id'=>$plan['owner'],'position_x'=>$plan['x'],'position_y'=>$plan['y'],
                    'footprint_json'=>$plan['polygon'],'revision'=>$plan['revision']+1,'status'=>'active'])->exists($db);
                if ($same) { $transaction->commit(); return; }
            }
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
