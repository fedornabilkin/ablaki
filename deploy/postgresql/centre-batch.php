<?php
use common\modules\world\models\domain\{TerritoryCentre,WorldMapGeometry};
use yii\db\{Connection,Query,Transaction};

/** Offline operator only. Snapshots and receipts must stay on the same host as the DB. */
final class CentreBatch
{
    private TerritoryCentre $centre;
    public function __construct(private Connection $db) { $this->centre = new TerritoryCentre($db); }

    private static function check(bool $valid): void
    {
        if (!$valid) throw new RuntimeException('Centre precondition failed.');
    }

    private function maps(): array
    {
        return (new Query())->select('n.id')->from(['n'=>'world_node'])
            ->innerJoin(['c'=>'world_node'],'c.id=n.parent_id')
            ->where(['c.status'=>'active','c.node_type'=>'PLOT','c.plot_kind'=>'campsite'])
            ->andWhere(['<>','n.status','archived'])->orderBy('n.id')->column($this->db);
    }

    private function snapshot(array $plans): array
    {
        $ids = $parents = [];
        foreach ($plans as $plan) {
            array_push($ids,$plan['camp'],$plan['parent'],$plan['node']);
            $parents[] = $plan['parent'];
        }
        $nodes = (new Query())->from('world_node')->where(['id'=>$ids])->orderBy('id')->indexBy('id')->all($this->db);
        $cells = (new Query())->from('world_map_cell')->where(['parent_id'=>$parents])->orderBy('id')->indexBy('id')->all($this->db);
        $positions = [];
        foreach ($nodes as $id=>$row) {
            // Store only the columns that can change, plus a digest of the rest.
            $positions[$id] = array_intersect_key($row,array_flip(['revision','position_x','position_y','footprint_json','updated_at']));
            $positions[$id]['rest'] = hash('sha256',serialize(array_diff_key($row,$positions[$id])));
        }
        return ['nodes'=>$positions,'cells'=>$cells];
    }

    public function preview(): array
    {
        $plans = [];
        $counts = ['maps'=>0,'clear'=>0,'move'=>0,'gift'=>0,'unexplored'=>0,'discovered'=>0,
            'already_owned'=>0,'orthogonal'=>0,'diagonal'=>0,'farther'=>0,'exceptions'=>0];
        foreach ($this->maps() as $id) {
            ++$counts['maps'];
            $p = $this->centre->plan((int)$id);
            if ($p['status'] === 'clear') { ++$counts['clear']; continue; }
            if ($p['status'] !== 'move') {
                ++$counts['exceptions'];
                $reason = 'skip_'.$p['status'];
                $counts[$reason] = ($counts[$reason] ?? 0)+1;
                continue;
            }
            $plans[] = $p;
            ++$counts['move'];
            $d = $p['x']**2+$p['y']**2;
            ++$counts[$d===1?'orthogonal':($d===2?'diagonal':'farther')];
            if (!$p['grants']) ++$counts['already_owned'];
            foreach ($p['grants'] as $g) {
                ++$counts['gift'];
                ++$counts[$g['previous']?'discovered':'unexplored'];
            }
        }
        return ['counts'=>$counts, 'plans'=>$plans, 'before'=>$this->snapshot($plans)];
    }

    private function protectedState(): array
    {
        $result=[];
        foreach (['economy_account','economy_transfer','craft_storage','craft_inventory','world_node_closure',
            'world_premises_purchase','world_presence','world_build','world_crop_cycle','world_slot_entitlement',
            'world_membership','inventory_movement','world_build_work','world_bed_active_cycle','credit_transfer_history'] as $table) {
            if (!$this->db->schema->getTableSchema($table)) continue;
            $result[$table] = $this->db->createCommand("SELECT md5(string_agg(h,'' ORDER BY h)) FROM
                (SELECT md5(row_to_json(t)::text) h FROM {$table} t) q")->queryScalar();
        }
        $result['balances']=$this->db->createCommand("SELECT md5(string_agg(h,'' ORDER BY h)) FROM
            (SELECT md5(json_build_array(id,user_id,balance,credit)::text) h FROM persone) q")->queryScalar();
        return $result;
    }

    public function begin(bool $write): void
    {
        $this->db->beginTransaction($write ? Transaction::SERIALIZABLE : Transaction::REPEATABLE_READ);
        if (!$write) $this->db->createCommand('SET TRANSACTION READ ONLY')->execute();
        $this->db->createCommand("SET LOCAL lock_timeout='650ms'")->execute();
        $this->db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
        $this->db->createCommand("SET LOCAL idle_in_transaction_session_timeout='10s'")->execute();
        if ($write) {
            // Never wait behind a player or run concurrently with another batch.
            $this->db->createCommand('LOCK TABLE world_node,world_node_closure,world_map_cell,craft_storage,
                craft_inventory,world_presence,world_premises_purchase IN SHARE ROW EXCLUSIVE MODE NOWAIT')->execute();
        }
    }

    public function apply(array $backup): array
    {
        self::check($this->preview()===$backup);
        $plans=$backup['plans'];
        $protected = $this->protectedState();
        $expected = $backup['before'];
        $gifts = [];
        foreach ($plans as $p) {
            $this->centre->apply($p);
            foreach (['camp','parent','node'] as $key) ++$expected['nodes'][$p[$key]]['revision'];
            $n = &$expected['nodes'][$p['node']];
            $n['position_x']=$p['x']; $n['position_y']=$p['y']; $n['footprint_json']=$p['polygon'];
            unset($n);
            foreach ($p['grants'] as $g) {
                $where=['parent_id'=>$p['parent'],'x'=>$g['x'],'y'=>$g['y']];
                $cell=(new Query())->from('world_map_cell')->where($where)->one($this->db);
                self::check($cell && $cell['state']==='open' && (float)$cell['price']===0.0);
                if ($g['previous']) {
                    $old=$g['previous']; $old['state']='open'; $old['updated_at']=$cell['updated_at'];
                    self::check($old===$cell);
                } else self::check(!$cell['operation_id'] && !$cell['survey_json']);
                $expected['cells'][$cell['id']]=$cell;
                $gifts[$cell['id']]=$g['previous'];
            }
        }
        $after=$this->snapshot($plans);
        foreach ($after['nodes'] as $id=>$n) $expected['nodes'][$id]['updated_at']=$n['updated_at'];
        ksort($expected['cells']);
        self::check($expected===$after && $protected===$this->protectedState());
        self::check($this->preview()['counts']['move']===0);
        return ['after'=>$after, 'gifts'=>$gifts, 'protected'=>$protected];
    }

    /** Operator-only inverse before reopening writes. Refuse any intervening changes. */
    public function undo(array $backup,array $receipt): void
    {
        self::check($this->snapshot($backup['plans'])===$receipt['after']);
        self::check($receipt['protected']===$this->protectedState());
        foreach ($backup['plans'] as $p) {
            $old=$backup['before']['nodes'][$p['node']];
            $restore=array_intersect_key($old,array_flip(['position_x','position_y','footprint_json']));
            self::check($this->db->createCommand()->update('world_node',$restore,['id'=>$p['node'],
                'parent_id'=>$p['parent'],'position_x'=>$p['x'],'position_y'=>$p['y']])->execute()===1);
        }
        foreach ($receipt['gifts'] as $id=>$old) {
            $where=['id'=>$id,'state'=>'open','price'=>'0.0000'];
            $cmd=$this->db->createCommand();
            self::check(($old ? $cmd->update('world_map_cell',['state'=>'discovered','updated_at'=>$old['updated_at']],$where)
                : $cmd->delete('world_map_cell',$where))->execute()===1);
        }
        $this->db->createCommand()->update('world_node',['revision'=>new \yii\db\Expression('revision+1'),'updated_at'=>time()],
            ['id'=>array_keys($backup['before']['nodes'])])->execute();
        self::check($this->snapshot($backup['plans'])['cells']===$backup['before']['cells']);
    }
}
