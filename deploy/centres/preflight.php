<?php
namespace common\modules\world\models\domain {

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

}
}
namespace {
use yii\db\{Connection,Query};
use common\modules\world\support\GameError;
use common\modules\world\models\domain\{WorldTree,SurveyLine,CampSurveyGrants};
use common\modules\world\modules\craft\models\domain\{EquipmentPlacementPolicy,StorageAccessPolicy};

/** Item slots have a separate identity and constraints. No simulation of a paid transfer. */
final class SlotProjection
{
    public function __construct(private Connection $db) {}

    private function rows(string $table,array $where): array
    {
        return (new Query())->from($table)->where($where)->all($this->db);
    }

    public function inspect(array $camp,array $node): array
    {
        $id=(int)$node['id'];
        $owner=(int)$node['owner_user_id'];
        if (!$owner || $owner!=$camp['owner_user_id'] || $node['status']!=='active') return ['why'=>'owner'];
        $stores=$this->rows('craft_storage',['node_id'=>$id,'kind'=>'placement','status'=>'active']);
        if (count($stores)!==1) return ['why'=>'storage'];
        $s=$stores[0];
        $inventory=$this->rows('craft_inventory',['storage_id'=>$s['id'],'slot'=>13]);
        if (count($inventory)!==1 || $inventory[0]['user_id']!=$owner || $s['owner_user_id']!=$owner || $inventory[0]['item_quantity']!=1) return ['why'=>'quantity_or_owner'];
        $i=$inventory[0];
        $item=$this->rows('craft_item',['id'=>$i['item_id']])[0];
        $access=new StorageAccessPolicy($this->db);
        $policy=new EquipmentPlacementPolicy($this->db);
        $slots=array_column($this->rows('world_slot',['storage_id'=>$s['id'],'status'=>'active']),null,'position');
        if (!isset($slots[13])) return ['why'=>'source_slot'];
        try {
            $access->storage($owner,(int)$s['id'],true);
            (new WorldTree($this->db))->assertFreePosition($id,0,0,null,false);
            $policy->assertAllowed($item,$s,$slots[13],false);
        } catch (GameError|\yii\web\HttpException $error) { return ['why'=>'access']; }
        $units=array_column($this->rows('craft_equipment_instance',['inventory_id'=>$i['id'],'status'=>'active']),'id');
        if ($this->rows('inventory_reservation',['inventory_id'=>$i['id'],'released_at'=>null])
            || $this->rows('equipment_reservation',['instance_id'=>$units,'released_at'=>null])
            || $this->rows('equipment_reservation_guard',['instance_id'=>$units])
            || $this->rows('world_shelter_deployment',['active_instance_id'=>$units])) return ['why'=>'reserved'];
        $containers=$this->rows('craft_storage',['container_inventory_id'=>$i['id'],'status'=>'active']);
        foreach ($containers as $inner) if ($inner['owner_user_id']!=$owner) return ['why'=>'contents'];
        $kind=$item['storage_kind']==='chest'?'chest':($this->rows('craft_station',['item_id'=>$item['id'],'active'=>1])?'station':'furniture');
        $parents=[];
        foreach ($this->rows('world_map_cell',['parent_id'=>$camp['id']]) as $c) $parents[$c['x'].':'.$c['y']]=$c;
        $source=$parents[$node['position_x'].':'.$node['position_y']]??null;
        $cells=[]; $grid=SurveyLine::EMPTY;
        foreach ($this->rows('world_map_cell',['parent_id'=>$id]) as $c) {
            $cells[$c['x'].':'.$c['y']]=$c;
            $grid[SurveyLine::index($c['x'],$c['y'])]=$c['state']==='open'?'2':'1';
        }
        if (($source['state']??null)!=='open' || ($cells['0:0']['state']??null)!=='open') return ['why'=>'source'];
        $strip=CampSurveyGrants::forCell($source,$parents,CampSurveyGrants::read($source['survey_json'],SurveyLine::EMPTY),$grid,$node);
        $used=array_column($this->rows('craft_inventory',['storage_id'=>$s['id']]),'slot');
        $tree=new WorldTree($this->db);
        $best=null;
        foreach ($slots as $pos=>$slot) {
            if ($pos<1 || $pos>min(25,$s['capacity']) || in_array($pos,$used) || $pos===13
                || $slot['exposure_class']!==$slots[13]['exposure_class'] || in_array($pos-1,$strip,true)) continue;
            $x=($pos-1)%5-2; $y=intdiv($pos-1,5)-2;
            $old=$cells[$x.':'.$y]??null;
            if ($old && ($old['survey_json']!==null || ($old['state']!=='open' && ($old['state']!=='discovered' || (float)$old['price']>0)))) continue;
            $gift=($old['state']??null)!=='open';
            try {
                $tree->assertFreePosition($id,$x,$y);
                // Closed destination is only a projection. A real release must recheck after the free grant.
                $policy->assertAllowed($item,$s,$slot,!$gift);
            } catch (GameError|\yii\web\HttpException $error) { continue; }
            $score=[$x*$x+$y*$y,(int)$gift,$y,$x];
            if (!$best || $best['score']>$score) $best=['score'=>$score,'slot'=>$pos,'kind'=>$kind,
                'prior'=>$old['state']??'unexplored','contents'=>(int)(bool)$containers];
        }
        return $best??['why'=>'no_slot'];
    }
}
}
namespace {
use yii\db\Connection;
use yii\db\Query;

/** Keep only the reversible fields in the private receipt. No account data or inventory contents. */
final class YardState
{
    private const MUTABLE=[
        'world_node'=>['position_x','position_y','footprint_json','revision','updated_at'],
        'craft_inventory'=>['slot','revision'],
        'craft_storage'=>['revision'],
    ];
    private const FIXED=[
        'world_node_closure','world_premises_purchase','world_presence','world_membership','world_slot',
        'world_slot_entitlement','world_build','world_build_work','world_source_work','world_crop_cycle',
        'world_bed_active_cycle','world_shelter_deployment','world_lodging_interval','world_furnishing_rule',
        'craft_container','craft_equipment_instance','craft_equipment_exposure','craft_equipment_wear_history',
        'craft_wear_assignment','craft_item','craft_station','equipment_reservation','equipment_reservation_guard',
        'inventory_movement','inventory_reservation','economy_account','economy_transfer','economy_budget_reservation',
        'credit_transfer_history','history_balance','game_command','world_audit',
    ];

    public function __construct(private Connection $db) {}

    public function lock(): void {
        $tables=array_merge(array_keys(self::MUTABLE),self::FIXED,['world_map_cell','persone','user']);
        sort($tables);
        $tables=array_map($this->db->quoteTableName(...),$tables);
        $this->db->createCommand('LOCK TABLE '.implode(',',$tables).' IN SHARE ROW EXCLUSIVE MODE NOWAIT')->execute();
    }

    private function digest(string $table,string $where='',array $params=[]): string {
        // The large legacy ledger is locked against concurrent DML during the transfer.
        // Check the indexed bounds and file identity across readers. Every ledger write
        // in our transaction, including in-place changes, is forbidden by assertWriteScope.
        if ($table==='history_balance') {
            $bounds=$this->db->createCommand("SELECT min(id),max(id),pg_relation_filenode('history_balance'::regclass)
                FROM history_balance")->queryOne();
            return hash('sha256',serialize($bounds));
        }
        // Hash each row in the database. Stream a sorted multiset of fixed-length digests.
        $sql='SELECT sha256(convert_to(row_to_json(t)::text,\'UTF8\')) AS v FROM '.$table.' t '.$where.' ORDER BY v';
        $h=hash_init('sha256');
        foreach ($this->db->createCommand("SELECT encode(v,'hex') AS rowhash FROM ($sql) q",$params)->query() as $row)
            hash_update($h,$row['rowhash']);
        return hash_final($h);
    }

    public function capture(array $changes): array {
        $ids=array_fill_keys(array_keys(self::MUTABLE),[]);
        $maps=[];
        foreach ($changes as $p) {
            $maps[]=$p['parent'];
            array_push($ids['world_node'],$p['parent'],$p['camp']);
            if ($p['kind']==='node') $ids['world_node'][]=$p['node'];
            else {
                $ids['craft_inventory'][]=$p['inventory'];
                $ids['craft_storage'][]=$p['store'];
            }
        }
        $out=[];
        foreach ($ids as $table=>$list) {
            $out[$table]=[];
            foreach ((new Query())->from($table)->where(['id'=>$list])->orderBy('id')->all($this->db) as $row) {
                $part=array_intersect_key($row,array_flip(self::MUTABLE[$table]));
                $part['fixed']=hash('sha256',serialize(array_diff_key($row,$part)));
                $out[$table][$row['id']]=$part;
            }
            $out['guard'][$table]=$this->except($table,'id',$list);
        }
        $out['cells']=(new Query())->from('world_map_cell')->where(['parent_id'=>$maps])->orderBy('id')->indexBy('id')->all($this->db);
        $out['guard']['world_map_cell']=$this->except('world_map_cell','parent_id',$maps);
        foreach (self::FIXED as $table) $out['guard'][$table]=$this->digest($table);
        $out['guard']['wallet']=$this->digest('(SELECT id,user_id,credit,balance FROM persone)');
        return $out;
    }

    private function except(string $table,string $field,array $list): string {
        $values=implode(',',array_map('intval',array_unique($list)));
        return $this->digest($table,$values===''?'':"WHERE $field NOT IN ($values)");
    }
}
}
namespace {
use common\modules\world\models\domain\{TerritoryCentre,WorldTree,PlacementProvisioner};
use common\modules\world\modules\craft\models\domain\EquipmentPlacementPolicy;
use yii\db\{Connection,Query,Expression};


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
}

}
namespace {
use yii\db\Query;
use common\services\user\FinancialMaintenance as Maintenance;

if (PHP_SAPI!=='cli') exit(2);
define('YII_DEBUG',false);
define('YII_ENABLE_ERROR_HANDLER',false);
define('YII_ENV','prod');
umask(0077);
$phase='bootstrap';
set_exception_handler(static function (Throwable $e) use (&$phase): void {
    // No queries, IDs, logs, prices per player or connection details leave the host.
    $line=basename($e->getFile())==='Standard input code'?$e->getLine():0;
    $code=$e instanceof yii\db\Exception ? ($e->errorInfo[0]??'') : '';
    echo 'YARD_STOP ',$phase,' ',$line,' ',preg_match('/^[A-Z0-9]{5}$/D',$code)?$code:'guard',"\n";
    exit(1);
});
$root = '/web/yii2';
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
require $root.'/common/config/bootstrap.php';
require $root.'/console/config/bootstrap.php';
$config = productionDatabaseConfig(\yii\helpers\ArrayHelper::merge(
    require $root.'/common/config/main.php',getLocalConfig($root.'/common/config/main-local.php'),
    require $root.'/console/config/main.php',getLocalConfig($root.'/console/config/main-local.php')
));
$db = Yii::createObject($config['components']['db']);
$app = new \yii\console\Application(['id'=>'centres-check','basePath'=>$root.'/console','components'=>['db'=>$db]]);
$app->setModule('user',['class'=>\dektrium\user\Module::class]);
$app->setModule('world',['class'=>\common\modules\world\Module::class]);
$mode=getenv('YARD_MODE');
$sha=(string)getenv('YARD_SHA');
$phase='context';
if ($mode!=='preview' || getenv('PG_DB_HOST')!=='ablaki-pg-production'
    || getenv('WORLD_TEST_MODE')==='1' || getenv('WORLD_TERRITORY_DEMO')
    || $db->driverName!=='pgsql' || PHP_VERSION!=='8.3.36') throw new LogicException();
$read=true;
if ($read) $db->createCommand('SET default_transaction_read_only=on')->execute();
$db->createCommand("SET statement_timeout='5s'")->execute();
$db->createCommand("SET lock_timeout='650ms'")->execute();
$db->createCommand("SET idle_in_transaction_session_timeout='15s'")->execute();
$valid=$db->createCommand("SELECT (current_database()='ablaki_production' AND current_user='ablaki_app'
    AND current_setting('server_version_num')::int/10000=16 AND NOT pg_is_in_recovery()
    AND EXISTS (SELECT 1 FROM ablaki_cutover.receipt WHERE id=1 AND completed IS NOT NULL)
    AND current_setting('transaction_read_only')=:ro)::int",[':ro'=>$read?'on':'off'])->queryScalar();
if ((int)$valid!==1) throw new LogicException();
$phase='schema';
$days=(new Query())->from('migration')->where(['version'=>'m261222_060000_world_player_days'])->exists($db);
if ($days!==($db->schema->getTableSchema('world_player_day')!==null) || $days!==($mode!=='preview')
    || !(new Query())->from('migration')->where(['version'=>'m261229_080000_camp_survey'])->exists($db))
    throw new LogicException();
$sites=(new Query())->select('id')->from('world_node')->where(['node_type'=>'PLOT','plot_kind'=>'campsite','status'=>'active'])
    ->orderBy('id')->column($db);
if (count($sites)!==5) throw new LogicException();
$operator=new YardBatch($db,$sites);
$initial=['maps'=>41,'clear'=>23,'node'=>14,'slot'=>4,'new'=>15,'surveyed'=>3];
$final=['maps'=>41,'clear'=>41,'node'=>0,'slot'=>0,'new'=>0,'surveyed'=>0];
$check=function (array $plan,bool $after) use ($db,$initial,$final) {
    if ($plan['counts']!==($after?$final:$initial)) throw new LogicException();
    if (!$after && count(array_unique(array_column($plan['plans'],'camp')))!==3) throw new LogicException();
    foreach ($plan['plans'] as $p) {
        $old=$p['kind']==='node'?$plan['before']['world_node'][$p['node']]:['position_x'=>0,'position_y'=>0];
        if ($old['position_x']!=0 || $old['position_y']!=0 || count($p['grants'])!==1
            || abs($p['x'])+abs($p['y'])!==1 || $p['x']!=$p['grants'][0]['x'] || $p['y']!=$p['grants'][0]['y'])
            throw new LogicException();
    }
    $totals=$db->createCommand("WITH RECURSIVE tree(id,lvl) AS (
        SELECT id,5 FROM world_node WHERE node_type='PLOT' AND plot_kind='campsite' AND status='active'
        UNION ALL SELECT n.id,t.lvl+1 FROM world_node n INNER JOIN tree t ON t.id=n.parent_id
         WHERE n.status<>'archived' AND t.lvl<7
    ) SELECT lvl,count(*) FILTER (WHERE state='open'),count(*) FILTER (WHERE state='discovered'),
        count(*) FILTER (WHERE price>0) FROM world_map_cell c JOIN tree t ON t.id=c.parent_id GROUP BY lvl ORDER BY lvl")
        ->queryAll(PDO::FETCH_NUM);
    if (array_map('intval',array_merge(...$totals))!==[5,61,12,40,6,$after?151:133,$after?23:26,5,7,450,0,0])
        throw new LogicException();
};
$phase='plan';
$plan=$operator->preview();
$phase='counts';
$check($plan,$mode==='verify');
if ($mode!=='preview' || !$read) throw new LogicException();
$phase='permissions';
if ($db->createCommand('SHOW track_counts')->queryScalar()!=='on') throw new LogicException();
foreach (array_merge(array_keys((new ReflectionClass(YardState::class))->getConstant("MUTABLE")),
    (new ReflectionClass(YardState::class))->getConstant("FIXED"),['world_map_cell','user','persone']) as $table)
    if (!$db->createCommand("SELECT has_table_privilege(quote_ident(:t),'UPDATE,DELETE,TRUNCATE')::int",[':t'=>$table])->queryScalar())
        throw new LogicException();
echo "YARD_PREVIEW 5 41 23 14 4 15 3 45 450\n";
}
