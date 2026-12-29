<?php
declare(strict_types=1);

use common\modules\world\models\{Node, NodeFactory, NodeTemplate};
use common\modules\world\models\domain\{EconomyRuntime, NpcInfrastructure, PlacementProvisioner, WorldLayout, WorldTree, WorldWalk};
use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use common\modules\world\support\Locks;
use yii\db\{Connection, Expression, Query};

/** One geographical change. Never registered with migrations, application startup or a release. */
final class CountryTransfer
{
    private const ACTION = 'world.country.preserve.v1';
    private const COUNTRIES = ['north'=>['severia','Северия'], 'south'=>['yuzhnorechye','Южноречье']];
    public function __construct(private readonly Connection $db) {}

    private static function check(bool $ok, string $guard): void
    {
        if (!$ok) throw new LogicException('country.'.$guard);
    }

    /** The same 5x5 lattice on both sides. A country step is five region steps. */
    public static function layout(array $world, array $regions, array $blocked, int $count): array
    {
        self::check(in_array($count,[1,2],true) && count($regions)===2, 'count');
        $best = null;
        $result = null;
        $old = [];
        foreach ($regions as $row) $old[$row['position_x'].':'.$row['position_y']] = true;
        self::check(count($old)===2, 'overlap');
        for ($ox=-4; $ox<=0; ++$ox) for ($oy=-4; $oy<=0; ++$oy) {
            $slots = $local = [];
            foreach ($regions as $key=>$r) {
                $px = (int)$r['position_x'];
                $py = (int)$r['position_y'];
                $x = (int)floor(($px-$ox)/5);
                $y = (int)floor(($py-$oy)/5);
                $slot = "$x:$y";
                if (isset($blocked[$slot]) || !WorldLayout::contains($world,$x,$y)) continue 2;
                $slots[$slot] ??= ['x'=>$x,'y'=>$y,'country'=>$key];
                $local[$key] = ['slot'=>$slot,'position_x'=>$px-5*$x,'position_y'=>$py-5*$y];
            }
            if (count($slots)!==$count) continue;
            $dist = abs(max(array_column($slots,'x'))-min(array_column($slots,'x')))
                + abs(max(array_column($slots,'y'))-min(array_column($slots,'y')));
            $score = [$dist, abs($ox+2)+abs($oy+2), count(array_diff_key($slots,$old)), $ox, $oy];
            if ($best===null || $score<$best) {
                $best = $score;
                $result = compact('ox','oy','slots','local','dist');
            }
        }
        self::check($result!==null, 'unavailable');
        return $result;
    }

    private function nodes(int $root): array
    {
        $rows = (new Query())->from('world_node')->where(['root_id'=>$root])->orderBy('id')->indexBy('id')->all($this->db);
        self::check(isset($rows[$root]) && count($rows)<=500, 'scope');
        // Compare the entire transitive closure, including retired and non-public branches.
        $paths = [];
        foreach ($rows as $id=>$row) {
            $p = $id;
            for ($i=0; $p!==null; ++$i) {
                self::check(isset($rows[$p]) && $i<32 && (int)$rows[$p]['depth']===(int)$row['depth']-$i, 'ancestry');
                $paths["$p:$id"] = $i;
                self::check(($p==$root)===($rows[$p]['parent_id']===null), 'root');
                $p = $rows[$p]['parent_id'];
            }
        }
        $ids = array_keys($rows);
        $links = (new Query())->from('world_node_closure')->where(['or',['ancestor_id'=>$ids],['descendant_id'=>$ids]])->all($this->db);
        foreach ($links as $link) {
            $key = $link['ancestor_id'].':'.$link['descendant_id'];
            self::check(($paths[$key]??null)===(int)$link['distance'], 'closure');
            unset($paths[$key]);
        }
        self::check(!$paths, 'missing_links');
        return $rows;
    }

    private function anchors(array $ids): array
    {
        $walk = new WorldWalk($this->db);
        $anchors = [];
        foreach ($ids as $id) $anchors[$id] = $walk->anchor((int)$id);
        return $anchors;
    }

    private function visible(array $nodes): array
    {
        $visible = [];
        foreach (array_unique([0,...array_column($nodes,'owner_user_id')]) as $viewer) {
            $visible[(int)$viewer] = Node::visibleTo((int)$viewer)->select('id')
                ->andWhere(['id'=>array_keys($nodes)])->orderBy('id')->column($this->db);
        }
        return $visible;
    }

    private function preserved(array $ids): array
    {
        $q = fn($table)=>(new Query())->from($table);
        $subjects = $q('economy_subject')->select('id')->where(['node_id'=>$ids])->column($this->db);
        return [
            'cells'=>$q('world_map_cell')->where(['parent_id'=>$ids])->orderBy('id')->indexBy('id')->all($this->db),
            'accounts'=>$q('economy_account')->where(['subject_id'=>$subjects])->orderBy('id')->all($this->db),
            'rules'=>$q('economy_parent_rule')->where(['subject_id'=>$subjects])->orderBy('subject_id')->all($this->db),
            'walks'=>$q('world_presence')->where(['node_id'=>$ids])->orderBy('user_id')->all($this->db),
        ];
    }

    /** Without a preview fingerprint this is strictly a read-only operation. */
    public function run(int $count, ?string $expected = null): array
    {
        $db = $this->db;
        self::check($db===Node::getDb() && $db->driverName==='pgsql', 'database');
        $outer = $db->getTransaction();
        self::check(!$outer || $db->createCommand('SELECT current_database()')->queryScalar()==='ablakin_ci', 'transaction');
        return $db->transaction(function () use ($db,$count,$expected,$outer) {
            if (!$outer) {
                // In this Yii version the isolation argument is sent BEFORE BEGIN.
                // PostgreSQL ignores it outside a transaction. Set and verify it here.
                $mode = $expected===null ? 'READ ONLY' : '';
                $db->createCommand("SET TRANSACTION ISOLATION LEVEL SERIALIZABLE $mode")->execute();
                self::check($db->createCommand('SHOW transaction_isolation')->queryScalar()==='serializable'
                    && $db->createCommand('SHOW transaction_read_only')->queryScalar()===($expected===null ? 'on' : 'off'), 'isolation');
            }
            $db->createCommand("SET LOCAL lock_timeout='500ms'")->execute();
            $db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
            $db->createCommand("SET LOCAL idle_in_transaction_session_timeout='15s'")->execute();
            $world = EconomyRuntime::world($db);
            $bot = (int)((new NpcInfrastructure($db))->policy($world)['bot_user_id']??0);
            self::check($bot>0 && (new Query())->from('user')->where(['id'=>$bot,'username'=>'bot'])->exists($db), 'bot');
            if ($expected!==null) {
                $locks = new Locks($db);
                $locks->row('craft_meta',['id'=>1]);
                $locks->owners([$bot]);
                $registry = $locks->row('world_registry',['id'=>1]);
                self::check((int)$registry['active_world_id']===$world, 'registry');
                $db->createCommand('SELECT id FROM world_node WHERE root_id=:w ORDER BY id FOR UPDATE',[':w'=>$world])->queryColumn();
            }
            $nodes = $this->nodes($world);
            $root = $nodes[$world];
            self::check($root['code']==='ablaki' && $root['node_type']==='WORLD' && $root['status']==='active'
                && (int)$root['owner_user_id']===$bot, 'world');
            $old = (new Query())->select('after_json')->from('world_audit')->where(['node_id'=>$world,'action'=>self::ACTION])->scalar($db);
            if ($old) {
                $receipt = json_decode($old,true,512,JSON_THROW_ON_ERROR);
                self::check($receipt['countries']===$count && ($expected===null || hash_equals($receipt['preview'],$expected)), 'receipt');
                foreach ($receipt['links'] as $link) {
                    $r = $nodes[$link['region']];
                    $c = $nodes[$link['country']];
                    self::check($r['node_type']==='REGION' && (int)$r['parent_id']===(int)$c['id'] && $c['node_type']==='COUNTRY'
                        && (int)$c['parent_id']===$world && (int)$c['owner_user_id']===$bot && $c['status']==='active'
                        && $c['visibility']==='public', 'verify_link');
                }
                $anchors = $this->anchors($receipt['ids']);
                self::check($receipt['anchors']===self::digest($anchors), 'verify_positions');
                return ['changed'=>0,'verified'=>1]+$receipt['summary'];
            }
            $regions = [];
            foreach (self::COUNTRIES as $code=>[$target]) {
                $match = array_filter($nodes,fn($n)=>$n['code']===$code);
                $r = reset($match);
                self::check(count($match)===1 && $r['node_type']==='REGION' && (int)$r['parent_id']===$world
                    && (int)$r['owner_user_id']===$bot && $r['status']==='active' && $r['visibility']==='public'
                    && !$r['footprint_json'] && (int)$r['hierarchy_level']===2, 'region');
                self::check((new EconomyHierarchy($db))->recordedRule((int)$r['id'])['parent_node_id']===$world,'regional_budget');
                $regions[$code] = $r;
            }
            self::check(count(array_filter($nodes,fn($n)=>(int)$n['parent_id']===$world))===2
                && count(array_filter($nodes,fn($n)=>$n['node_type']==='REGION'))===2
                && !in_array('COUNTRY',array_column($nodes,'node_type'),true)
                && max(array_column($nodes,'depth'))<30 && !NodeTemplate::findOne(['code'=>'country'])
                && !Node::findOne(['code'=>array_column(self::COUNTRIES,0)]), 'existing');
            $ids = array_keys($nodes);
            $anchors = $this->anchors($ids);
            $visible = $this->visible($nodes);
            $keep = $this->preserved($ids);
            $blocked = $open = [];
            foreach ($keep['cells'] as $cell) if ((int)$cell['parent_id']===$world) {
                $key = $cell['x'].':'.$cell['y'];
                if ($cell['state']==='open') $open[$key] = true;
                if ($cell['state']!=='open' || (float)$cell['price']>0) $blocked[$key] = true;
            }
            foreach ((new PlacementProvisioner($db))->equipmentCells($world) as $cell) $blocked[$cell['x'].':'.$cell['y']] = true;
            foreach ($regions as $r) self::check(isset($open[$r['position_x'].':'.$r['position_y']]), 'region_cell');
            $plan = self::layout($root,$regions,$blocked,$count);
            $preview = self::digest([$world,$bot,$plan,$anchors,array_column($nodes,'parent_id'),array_column($nodes,'owner_user_id'),
                array_column($nodes,'visibility'),array_column($nodes,'status'),$keep['rules'],$keep['cells']]);
            $n = count($ids);
            $summary = ['countries'=>$count,'regions'=>2,'objects'=>$n,'pairs'=>intdiv($n*($n-1),2),
                'camps'=>count(array_filter($nodes,fn($r)=>$r['plot_kind']==='campsite' && $r['status']==='active')),
                'cells'=>count($keep['cells']),'paid'=>count(array_filter($keep['cells'],fn($c)=>$c['state']==='open' && (float)$c['price']>0)),
                'adjacent'=>(int)($plan['dist']===1),'viewers'=>count($visible),'shifted'=>0];
            foreach ($regions as $key=>$r) {
                $slot = $plan['slots'][$plan['local'][$key]['slot']];
                foreach (['x','y'] as $axis) {
                    $delta = $slot[$axis]*5+$plan['local'][$key]['position_'.$axis]-(int)$r['position_'.$axis];
                    self::check($delta===0,'projection');
                }
            }
            if ($expected===null) return ['changed'=>0,'verified'=>0,'preview'=>$preview]+$summary;
            self::check(hash_equals($preview,$expected), 'stale');
            $op = bin2hex(random_bytes(16));
            $db->createCommand()->insert('game_operation',['id'=>$op,'user_id'=>$bot,'type'=>self::ACTION,'created_at'=>time()]
                + EconomyRuntime::operationContext($db,['node_id'=>$world]))->execute();
            $links = $this->insertCountries($root,$regions,$plan,$bot,$op,$blocked);
            $after = $this->nodes($world);
            self::check(count($after)===$n+$count && $anchors===$this->anchors($ids), 'positions');
            self::check($visible===$this->visible($nodes), 'visibility');
            foreach ($links as $link) {
                $id = $link['region'];
                $nodes[$id] = array_replace($nodes[$id],$link['expected']);
            }
            foreach ($nodes as $id=>$before) {
                $current = $after[$id];
                self::check((int)$current['depth']===(int)$before['depth']+(int)($id!=$world),'depth');
                foreach (['updated_at','revision','depth'] as $column) unset($current[$column],$before[$column]);
                self::check($before===$current,'old_node');
            }
            $now = $this->preserved($ids);
            $now['cells'] = array_intersect_key($now['cells'],$keep['cells']);
            self::check($now===$keep,'protected');
            $db->createCommand()->update('world_registry',['content_revision'=>new Expression('content_revision+1')],['id'=>1])->execute();
            (new WorldTree($db))->audit($bot,self::ACTION,'Страны с сохранением географии и прежних прав',
                ['regions'=>array_map(fn($r)=>array_intersect_key($r,array_flip(['id','parent_id','position_x','position_y'])),$regions)],
                ['id'=>$world,'ids'=>$ids,'links'=>$links,'countries'=>$count,'anchors'=>self::digest($anchors),
                    'preview'=>$preview,'summary'=>$summary],$op);
            return ['changed'=>1,'verified'=>1]+$summary;
        });
    }

    private static function digest(array $data): string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
    }

    private function insertCountries(array $root, array $regions, array $plan, int $bot, string $op, array $blocked): array
    {
        $db = $this->db;
        $world = (int)$root['id'];
        $tree = new WorldTree($db);
        $db->createCommand()->insert('world_template',['code'=>'country','kind'=>'COUNTRY','name'=>'Страна','hierarchy_level'=>2,
            'enabled'=>1,'player_buildable'=>0,'materials_json'=>'{}','defaults_json'=>'{}','build_seconds'=>1])->execute();
        $template = NodeTemplate::requireOne(['code'=>'country']);
        $db->createCommand()->insert('world_template_parent',['template_id'=>$template->id,'parent_template_id'=>$root['template_id']])->execute();
        foreach (array_unique(array_column($regions,'template_id')) as $type) {
            $db->createCommand()->insert('world_template_parent',['template_id'=>$type,'parent_template_id'=>$template->id])->execute();
        }
        // Free only overlaps for normal NodeFactory validation, inside the same transaction.
        // No temporary map cells, coordinate swaps, receipt rewrites or out-of-bounds positions.
        foreach ($regions as $r) $blocked[$r['position_x'].':'.$r['position_y']] = true;
        foreach ($regions as $r) {
            if (!isset($plan['slots'][$r['position_x'].':'.$r['position_y']])) continue;
            $moved = false;
            for ($x=(int)$root['map_origin_x']; $x<$root['map_origin_x']+$root['map_width']; ++$x) {
                for ($y=(int)$root['map_origin_y']; $y<$root['map_origin_y']+$root['map_height']; ++$y) {
                    if (isset($blocked["$x:$y"]) || isset($plan['slots']["$x:$y"])) continue;
                    $tree->assertFreePosition($world,$x,$y);
                    $moved = $db->createCommand()->update('world_node',['position_x'=>$x,'position_y'=>$y],
                        ['id'=>$r['id'],'parent_id'=>$world])->execute()===1;
                    $blocked["$x:$y"] = true;
                    break 2;
                }
            }
            self::check($moved,'no_staging_space');
        }
        $geo = [];
        $parent = Node::requireOne($world);
        $budget = new EconomyHierarchy($db);
        foreach ($plan['slots'] as $slot=>$position) {
            [$code,$name] = self::COUNTRIES[$position['country']];
            $country = NodeFactory::create($template,$parent,$bot,$name,$code,$position);
            $id = (int)$country->id;
            $bounds = ['map_origin_x'=>$plan['ox'],'map_origin_y'=>$plan['oy'],'map_width'=>5,'map_height'=>5];
            WorldLayout::resize($db,$id,$bounds);
            self::check($db->createCommand()->update('world_node',$bounds,['id'=>$id])->execute()===1,'bounds');
            $accounts = $budget->provision($id,$op);
            self::check((float)$accounts['budget']['amount']===0.0 && $budget->recordedRule($id)['parent_node_id']===$world,'budget');
            $geo[$slot] = $id;
        }
        $links = [];
        $touch = ['revision'=>new Expression('revision+1'),'updated_at'=>time()];
        foreach ($regions as $code=>$r) {
            $region = (int)$r['id'];
            $local = $plan['local'][$code];
            $id = $geo[$local['slot']];
            unset($local['slot']);
            $tree->assertFreePosition($id,$local['position_x'],$local['position_y']);
            $expected = ['parent_id'=>$id]+$local;
            $branch = (new Query())->select(['descendant_id','distance'])->from('world_node_closure')->where(['ancestor_id'=>$region])->all($db);
            $ids = array_column($branch,'descendant_id');
            self::check($db->createCommand()->update('world_node',$expected,['id'=>$region,'parent_id'=>$world])->execute()===1,'attach');
            self::check($db->createCommand()->update('world_node',['depth'=>new Expression('depth+1')]+$touch,
                ['id'=>$ids])->execute()===count($ids),'branch');
            self::check($db->createCommand()->update('world_node_closure',['distance'=>new Expression('distance+1')],
                ['ancestor_id'=>$world,'descendant_id'=>$ids])->execute()===count($ids),'paths');
            $db->createCommand()->batchInsert('world_node_closure',['ancestor_id','descendant_id','distance'],
                array_map(fn($v)=>[$id,$v['descendant_id'],1+(int)$v['distance']],$branch))->execute();
            $where = ['parent_id'=>$id,'x'=>$local['position_x'],'y'=>$local['position_y']];
            if (!(new Query())->from('world_map_cell')->where($where)->exists($db)) {
                $db->createCommand()->insert('world_map_cell',$where+['state'=>'open','price'=>'0.0000','operation_id'=>$op,
                    'created_at'=>time(),'updated_at'=>time()])->execute();
            }
            $links[] = ['country'=>$id,'region'=>$region,'expected'=>$expected];
        }
        $db->createCommand()->update('world_node',$touch,['id'=>$world])->execute();
        return $links;
    }
}
