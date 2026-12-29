<?php
use common\modules\world\models\domain\{TerritoryCentre,WorldTree,PlacementProvisioner};
use common\modules\world\modules\craft\models\domain\EquipmentPlacementPolicy;
use yii\db\{Connection,Query,Expression};

require_once __DIR__.'/YardState.php';
require_once __DIR__."/YardJournal.php";

final class YardBatch
{
    private TerritoryCentre $centre;
    private YardState $state;
    private SlotProjection $slots;

    public function __construct(private Connection $db,private array $sites) {
        $this->centre=new TerritoryCentre($db);
        $this->state=new YardState($db);
        $this->slots=new SlotProjection($db);
        self::require($sites!==[] && $db->driverName==='pgsql','Expected a nonempty scope on PostgreSQL');
    }
    private static function require(bool $valid,string $label): void {
        if (!$valid) throw new RuntimeException($label);
    }
    private function row(string $table,array $where): array {
        $r=(new Query())->from($table)->where($where)->one($this->db);
        self::require((bool)$r,'Missing '.$table);
        return $r;
    }
    private function change(string $table,array $values,array $where): void {
        self::require($this->db->createCommand()->update($table,$values,$where)->execute()===1,'Stale '.$table);
    }
    private function scan(): array {
        $camps=(new Query())->from('world_node')->where(['id'=>$this->sites,'node_type'=>'PLOT',
            'plot_kind'=>'campsite','status'=>'active','map_width'=>5,'map_height'=>5,'map_origin_x'=>-2,'map_origin_y'=>-2])
            ->indexBy('id')->all($this->db);
        self::require(count($camps)===count($this->sites),'Camp scope changed');
        $maps=(new Query())->from('world_node')->where(['parent_id'=>$this->sites])->andWhere(['<>','status','archived'])
            ->orderBy('id')->all($this->db);
        $counts=['maps'=>count($maps),'clear'=>0,'node'=>0,'slot'=>0,'new'=>0,'surveyed'=>0];
        $plans=[];
        foreach ($maps as $map) {
            $id=(int)$map['id'];
            $camp=$camps[$map['parent_id']];
            $p=$this->centre->plan($id);
            self::require($map['status']==='active' && $map['owner_user_id'] && $map['owner_user_id']==$camp['owner_user_id']
                && $map['root_id']==$camp['root_id'] && $this->row('world_node_closure',
                    ['ancestor_id'=>$camp['id'],'descendant_id'=>$id])['distance']==1,'Owner or link mismatch');
            self::require($this->row('world_map_cell',['parent_id'=>$camp['id'],'x'=>$map['position_x'],'y'=>$map['position_y']])['state']==='open','L5 not owned');
            if ($p['status']==='clear') {
                $cells=(new Query())->from('world_map_cell')->where(['parent_id'=>$id])->all($this->db);
                self::require($this->centre->binding($map,$camp,$cells,(new PlacementProvisioner($this->db))->equipmentCells($id))===$id,'Missing binding');
                ++$counts['clear'];
                continue;
            }
            if ($p['status']==='equipment') $p=$this->itemPlan($camp,$map);
            else {
                self::require($p['status']==='move','Unsafe yard: '.$p['status']);
                $p['kind']='node';
            }
            self::require($p['owner']==$camp['owner_user_id'] && $p['parent']==$id && $p['camp']==$camp['id'],'Plan mismatch');
            foreach ($p['grants'] as $g) {
                if ($old=$g['previous']) self::require($old['state']==='discovered' && (float)$old['price']===0.0 &&
                    $old['survey_json']===null,'Unsafe earlier grant');
            }
            $branch=(new Query())->select('descendant_id')->from('world_node_closure')->where(['ancestor_id'=>$id]);
            foreach (['world_build'=>['active_node_id'=>$branch],'world_source_work'=>['node_id'=>$branch]] as $table=>$where) {
                $q=(new Query())->from($table)->where($where);
                if ($table==='world_source_work') $q->andWhere(['not',['active_key'=>null]]);
                self::require(!$q->exists($this->db),'Active work');
            }
            self::require(!(new Query())->from('world_presence')->where(['node_id'=>$branch])->andWhere(['>','walk_arrives_at',time()])->exists($this->db),'Journey active');
            ++$counts[$p['kind']];
            foreach ($p['grants'] as $grant) ++$counts[$grant['previous']?'surveyed':'new'];
            $plans[]=$p;
        }
        return ['sites'=>$this->sites,'counts'=>$counts,'plans'=>$plans];
    }
    private function itemPlan(array $camp,array $map): array {
        $target=$this->slots->inspect($camp,$map);
        self::require(isset($target['slot']),'Equipment: '.($target['why']??'unknown'));
        $store=$this->row('craft_storage',['node_id'=>$map['id'],'kind'=>'placement','status'=>'active']);
        $item=$this->row('craft_inventory',['storage_id'=>$store['id'],'slot'=>13]);
        $x=$target['score'][3]; $y=$target['score'][2];
        $previous=(new Query())->from('world_map_cell')->where(['parent_id'=>$map['id'],'x'=>$x,'y'=>$y])->one($this->db)?:null;
        $grants=$target['prior']==='open'?[]:[compact('x','y','previous')];
        return ['kind'=>'slot','parent'=>$map['id'],'camp'=>$camp['id'],'store'=>$store['id'],'inventory'=>$item['id'],
            'owner'=>$item['user_id'],'item'=>$item['item_id'],'revision'=>$item['revision'],'store_revision'=>$store['revision'],
            'slot'=>$target['slot'],'x'=>$x,'y'=>$y,'grants'=>$grants];
    }
    private function snapshot(): array {
        $s=$this->scan();
        return $s+['before'=>$this->state->capture($s['plans'])];
    }
    private function read(callable $fn): mixed {
        self::require(!$this->db->getTransaction(),'Top-level snapshot required');
        return $this->db->transaction(function () use ($fn) {
            $this->db->createCommand('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY')->execute();
            self::require($this->db->createCommand("SELECT current_setting('transaction_isolation')||':'||
                current_setting('transaction_read_only')")->queryScalar()==='repeatable read:on','Unsafe snapshot');
            return $fn();
        });
    }
    public function preview(): array {
        return $this->read(fn()=>$this->snapshot());
    }
    private function write(WriterGate $gate,callable $fn): mixed {
        $gate->requireExclusive();
        self::require(!$this->db->getTransaction(),'Top-level transaction required');
        return $this->db->transaction(function () use ($gate,$fn) {
            // Issue SET after BEGIN. No reads before acquiring all write locks.
            $this->db->createCommand('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE')->execute();
            $this->db->createCommand("SET LOCAL synchronous_commit='on'")->execute();
            $this->db->createCommand("SET LOCAL lock_timeout='650ms'")->execute();
            $this->db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
            $this->db->createCommand("SET LOCAL idle_in_transaction_session_timeout='15s'")->execute();
            $this->state->lock();
            self::require($this->db->createCommand('SHOW transaction_isolation')->queryScalar()==='serializable','Unsafe isolation');
            $result=$fn();
            $this->state->assertWriteScope();
            $gate->requireExclusive();
            return $result;
        });
    }
    private function moveItem(array $p): void {
        $s=$this->row('craft_storage',['id'=>$p['store'],'node_id'=>$p['parent'],'owner_user_id'=>$p['owner']]);
        $slot=$this->row('world_slot',['storage_id'=>$s['id'],'position'=>$p['slot']]);
        $item=$this->row('craft_item',['id'=>$p['item']]);
        foreach ($p['grants'] as $g) {
            $loc=['parent_id'=>$p['parent'],'x'=>$g['x'],'y'=>$g['y']];
            $values=['state'=>'open','updated_at'=>time()];
            if (!$g['previous']) $this->db->createCommand()->insert('world_map_cell',$loc+$values+['price'=>'0.0000','created_at'=>time()])->execute();
            else $this->change('world_map_cell',$values,$loc+['id'=>$g['previous']['id'],'state'=>'discovered','price'=>'0.0000']);
        }
        // Re-run the full policy after the grant. Same instance, exposure class and storage.
        (new EquipmentPlacementPolicy($this->db))->assertAllowed($item,$s,$slot);
        (new WorldTree($this->db))->assertFreePosition($p['parent'],$p['x'],$p['y']);
        $inc=['revision'=>new Expression('revision+1')];
        $this->change('craft_inventory',$inc+['slot'=>$p['slot']],['id'=>$p['inventory'],'item_id'=>$p['item'],
            'user_id'=>$p['owner'],'storage_id'=>$p['store'],'revision'=>$p['revision'],'slot'=>13,'item_quantity'=>1]);
        $this->change('craft_storage',$inc,['id'=>$p['store'],'revision'=>$p['store_revision']]);
        foreach ([$p['parent'],$p['camp']] as $id)
            $this->change('world_node',$inc+['updated_at'=>time()],['id'=>$id,'owner_user_id'=>$p['owner']]);
    }
    private static function nodes(array $p): array {
        return $p['kind']==='node'?[$p['camp'],$p['parent'],$p['node']]:[$p['camp'],$p['parent']];
    }
    private function expected(array $plan,array $after): void {
        $expected=$plan['before'];
        foreach ($plan['plans'] as $p) {
            foreach (self::nodes($p) as $id) {
                ++$expected['world_node'][$id]['revision'];
                $expected['world_node'][$id]['updated_at']=$after['world_node'][$id]['updated_at'];
            }
            if ($p['kind']==='node') {
                $n=&$expected['world_node'][$p['node']];
                $n['position_x']=$p['x']; $n['position_y']=$p['y']; $n['footprint_json']=$p['polygon'];
                unset($n);
            } else {
                ++$expected['craft_inventory'][$p['inventory']]['revision'];
                $expected['craft_inventory'][$p['inventory']]['slot']=$p['slot'];
                ++$expected['craft_storage'][$p['store']]['revision'];
            }
            foreach ($p['grants'] as $g) {
                $cell=$this->row('world_map_cell',['parent_id'=>$p['parent'],'x'=>$g['x'],'y'=>$g['y']]);
                self::require($cell['state']==='open' && (float)$cell['price']===0.0,'Nonzero grant');
                if ($old=$g['previous']) {
                    $old['state']='open';
                    $old['updated_at']=$cell['updated_at'];
                    self::require($cell===$old,'Changed historic rights');
                } else self::require(!isset($expected['cells'][$cell['id']]) && $cell['operation_id']===null && $cell['survey_json']===null,'Unexpected grant');
                $expected['cells'][$cell['id']]=$cell;
            }
        }
        ksort($expected['cells']);
        self::require($expected===$after,'Unexpected changes outside the approved delta');
    }
    public function apply(WriterGate $gate,YardJournal $journal,string $seal): ?string {
        return $this->write($gate,function () use ($gate,$journal,$seal) {
            $plan=$journal->load('before',$seal);
            self::require($plan===$this->snapshot(),'Stale preview');
            if (!$plan['plans']) return null;
            foreach ($plan['plans'] as $p) {
                if ($p['kind']==='node') $this->centre->apply(array_diff_key($p,['kind'=>1]));
                else $this->moveItem($p);
            }
            $after=$this->state->capture($plan['plans']);
            $this->expected($plan,$after);
            self::require($this->scan()['counts']['clear']===$plan['counts']['maps'],'Unresolved centres');
            // Persist the matching post-image before COMMIT so a lost response is recoverable.
            return $journal->save('forward',['seal'=>$seal,'window'=>$gate->window(),'after'=>$after]);
        });
    }

    /** The caller holds the pause until fresh reads have confirmed either outcome. */
    public function resolve(YardJournal $j,string $seal,string $forward,?string $inverse=null): string {
        return $this->read(function () use ($j,$seal,$forward,$inverse) {
            $plan=$j->load('before',$seal);
            $receipt=$j->load('forward',$forward);
            self::require($receipt['seal']===$seal && $plan['sites']===$this->sites,'Unrelated receipt');
            $now=$this->state->capture($plan['plans']);
            if ($now===$plan['before']) return 'before';
            if ($now===$receipt['after']) return 'applied';
            if ($inverse!==null) {
                $back=$j->load('inverse',$inverse);
                if ($back['forward']===$forward && $back['after']===$now) return 'restored';
            }
            return 'conflict';
        });
    }

    public function undo(WriterGate $gate,YardJournal $j,string $seal,string $forward): string {
        return $this->write($gate,function () use ($gate,$j,$seal,$forward) {
            $plan=$j->load('before',$seal);
            $receipt=$j->load('forward',$forward);
            self::require(hash_equals($receipt['window'],$gate->window()),'Previous pause expired');
            self::require($receipt['seal']===$seal && $this->sites===$plan['sites'] &&
                $this->state->capture($plan['plans'])===$receipt['after'],'Intervening changes, undo denied');
            $expected=$plan['before'];
            $inc=['revision'=>new Expression('revision+1')];
            foreach (array_reverse($plan['plans']) as $p) {
                if ($p['kind']==='node') {
                    $old=$expected['world_node'][$p['node']];
                    $this->change('world_node',array_intersect_key($old,array_flip(['position_x','position_y','footprint_json'])),
                        ['id'=>$p['node'],'parent_id'=>$p['parent'],'owner_user_id'=>$p['owner'],'position_x'=>$p['x'],'position_y'=>$p['y']]);
                } else {
                    $this->change('craft_inventory',$inc+['slot'=>13],['id'=>$p['inventory'],'storage_id'=>$p['store'],'slot'=>$p['slot'],
                        'item_id'=>$p['item'],'user_id'=>$p['owner'],'revision'=>$p['revision']+1]);
                    $this->change('craft_storage',$inc,['id'=>$p['store'],'revision'=>$p['store_revision']+1]);
                    $expected['craft_storage'][$p['store']]['revision']+=2;
                    $expected['craft_inventory'][$p['inventory']]['revision']+=2;
                }
                foreach ($p['grants'] as $g) {
                    $loc=['parent_id'=>$p['parent'],'x'=>$g['x'],'y'=>$g['y'],'state'=>'open','price'=>'0.0000'];
                    $id=$this->row('world_map_cell',$loc)['id'];
                    if ($g['previous']) {
                        self::require($g['previous']['id']===$id,'Original cell changed');
                        $this->change('world_map_cell',['state'=>'discovered','updated_at'=>$g['previous']['updated_at']],$loc+['id'=>$id]);
                    } else {
                        self::require(!isset($expected['cells'][$id]) && isset($receipt['after']['cells'][$id]),'Not our grant');
                        self::require($this->db->createCommand()->delete('world_map_cell',$loc+
                            ['id'=>$id,'operation_id'=>null,'survey_json'=>null])->execute()===1,'Grant changed');
                    }
                }
            }
            // Invalidate stale quotes: business values return, revisions never go backwards.
            foreach ($expected['world_node'] as $id=>$row) {
                $n=$receipt['after']['world_node'][$id];
                $time=time();
                $this->change('world_node',$inc+['updated_at'=>$time],['id'=>$id,'revision'=>$n['revision']]);
                $expected['world_node'][$id]['revision']=$n['revision']+1;
                $expected['world_node'][$id]['updated_at']=$time;
            }
            $after=$this->state->capture($plan['plans']);
            self::require($after===$expected && $this->scan()['counts']===$plan['counts'],'Incomplete reversal');
            return $j->save('inverse',['forward'=>$forward,'after'=>$after]);
        });
    }
}
