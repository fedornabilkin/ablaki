<?php
declare(strict_types=1);

use common\modules\world\models\{Node, NodeFactory, NodeTemplate};
use common\modules\world\models\domain\{EconomyRuntime, NpcInfrastructure, PlacementProvisioner, WorldAccessPolicy, WorldLayout, WorldQuery, WorldTree, WorldWalk};
use common\modules\world\modules\economy\models\domain\{BudgetFunding, EconomyHierarchy, WalletSchema};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\Locks;
use yii\db\{Connection, Expression, Query};

/** One geographical change. Never registered with migrations, application startup or a release. */
final class CountryTransfer
{
    private const ACTION = 'world.country.preserve.v1';
    private const CODE = 'ablakia';
    public function __construct(private readonly Connection $db) {}

    private static function check(bool $ok, string $guard): void
    {
        if (!$ok) throw new LogicException('country.'.$guard);
    }

    /** Origin zero is the only allowed country slot. Never move a regional anchor. */
    public static function layout(array $world, array $regions, array $blocked): array
    {
        self::check(count($regions)===2 && !isset($blocked['0:0']) && WorldLayout::contains($world,0,0),'unavailable');
        $bounds = WorldLayout::defaults('COUNTRY');
        $used = [];
        foreach ($regions as $row) {
            $x = (int)$row['position_x'];
            $y = (int)$row['position_y'];
            self::check(WorldLayout::contains($bounds,$x,$y) && !isset($used["$x:$y"]),'outside_country');
            $used["$x:$y"] = true;
        }
        return $bounds;
    }

    private function wallet(int $bot): Money
    {
        $raw = (new Query())->select('credit')->from('persone')->where(['user_id'=>$bot])->scalar($this->db);
        $balance = Money::parse((string)$raw);
        self::check(!$balance->isNegative(),'wallet');
        return $balance;
    }

    /** Historical maps have no plot limit. Verify size and original NPC contribution separately. */
    private function capital(int $world, int $bot): array
    {
        WalletSchema::requireReady($this->db);
        $towns = (new Query())->select(['n.id','n.code','n.owner_user_id','n.plot_limit','n.map_width','n.map_height',
                'n.map_origin_x','n.map_origin_y','account'=>'a.id'])
            ->from(['n'=>'world_node'])->innerJoin(['r'=>'world_node'],'r.id=n.parent_id')
            ->innerJoin(['s'=>'economy_subject'],'s.node_id=n.id')
            ->innerJoin(['a'=>'economy_account'],'a.subject_id=s.id')
            ->where(['n.root_id'=>$world,'n.node_type'=>'SETTLEMENT','n.status'=>'active',
                'r.node_type'=>'REGION','r.parent_id'=>$world,'a.role'=>'budget','a.currency'=>'Cr'])
            ->orderBy('n.code')->all($this->db);
        self::check(array_column($towns,'code')===['north-city','north-village','south-city','south-village'],'settlements');
        $size = 0;
        foreach ($towns as $town) {
            self::check((int)$town['owner_user_id']===$bot && $town['plot_limit']===null && (int)$town['map_width']===5
                && (int)$town['map_height']===5 && (int)$town['map_origin_x']===-2 && (int)$town['map_origin_y']===-2,'capacity');
            $size += $town['map_width']*$town['map_height'];
        }
        $seed = (new Query())->select(['destination_account_id','amount'])->from('economy_transfer')
            ->where(['source_user_id'=>$bot,'destination_account_id'=>array_column($towns,'account'),
                'kind'=>'personal_investment'])->all($this->db);
        self::check(count($seed)===1 && $seed[0]['destination_account_id']==$towns[0]['account']
            && Money::parse($seed[0]['amount'])->decimal()==='25000.0000','reference');
        $target = Money::parse($seed[0]['amount'])->divideExact(25)->multiply($size);
        self::check($target->decimal()==='100000.0000','ceiling');
        $wallet = $this->wallet($bot);
        $debit = $wallet->compare($target)<0 ? $wallet : $target;
        return ['credited_cr'=>$target->decimal(),'debited_cr'=>$debit->decimal(),'issued_cr'=>$target->subtract($debit)->decimal()];
    }

    private function fund(int $id, int $bot, string $op, array $amounts): void
    {
        $db = $this->db;
        $wallet = $this->wallet($bot);
        $debit = Money::parse($amounts['debited_cr']);
        $issue = Money::parse($amounts['issued_cr']);
        $target = Money::parse($amounts['credited_cr']);
        self::check(!$issue->isNegative() && !$debit->isNegative() && $issue->add($debit)->compare($target)===0,'funding');
        if (!$debit->isZero()) {
            (new BudgetFunding($db))->contribute($bot,$id,$debit,'Стартовый взнос бота в бюджет страны',$op);
        }
        $account = (new EconomyHierarchy($db))->accounts($id)['budget'];
        self::check(Money::parse($account['amount'])->compare($debit)===0 && Money::parse($account['reserved'])->isZero()
            && $this->wallet($bot)->compare($wallet->subtract($debit))===0, 'debit');
        if (!$issue->isZero()) {
            self::check($this->wallet($bot)->isZero(),'shortfall');
            $changed = $db->createCommand()->update('economy_account',
                ['amount'=>$target->decimal(),'revision'=>new Expression('revision+1')],
                ['id'=>$account['id'],'revision'=>$account['revision'],'amount'=>$debit->decimal(),'reserved'=>'0.0000'])->execute();
            self::check($changed===1,'credit');
            self::check($db->createCommand()->insert('economy_transfer',[
                'operation_id'=>$op,'line_code'=>'country-capital','kind'=>'country_issue',
                'source_account_id'=>null,'source_user_id'=>null,'source_after'=>'0.0000',
                'destination_account_id'=>$account['id'],'amount'=>$issue->decimal(),'destination_after'=>$target->decimal(),
                'purpose'=>'Дополнительный капитал страны','created_at'=>time(),
            ])->execute()===1,'issue');
        }
        $this->verifyFunding($id,$op,$amounts);
    }

    private function verifyFunding(int $id, string $op, array $amounts): void
    {
        $account = (new EconomyHierarchy($this->db))->accounts($id)['budget'];
        $ledger = (new Query())->from('economy_transfer')->where(['destination_account_id'=>$account['id'],'operation_id'=>$op]);
        foreach (['personal_investment'=>'debited_cr','country_issue'=>'issued_cr'] as $kind=>$key) {
            $lines = (clone $ledger)->andWhere(['kind'=>$kind]);
            $value = Money::parse($amounts[$key]);
            self::check((int)$lines->count('*',$this->db)===(int)!$value->isZero()
                && Money::parse((string)($lines->sum('amount',$this->db)??'0'))->compare($value)===0,'journal');
        }
        $net = $this->db->createCommand('SELECT COALESCE(SUM((CASE WHEN destination_account_id=:id THEN amount ELSE 0 END)
            - (CASE WHEN source_account_id=:id THEN amount ELSE 0 END)),0) FROM economy_transfer
            WHERE destination_account_id=:id OR source_account_id=:id',[':id'=>$account['id']])->queryScalar();
        $balance = Money::parse($account['amount']);
        self::check($balance->compare(Money::parse((string)$net))===0 && $balance->compare(Money::parse($account['reserved']))>=0,
            'accounting');
    }

    private function verifyCountry(array $links): void
    {
        self::check(count($links)===2 && count(array_unique(array_column($links,'country')))===1,'links');
        $id = (int)$links[0]['country'];
        $reader = new WorldQuery($this->db,new WorldAccessPolicy(0));
        $country = $reader->snapshot($id)['children'][0];
        $bounds = $country['map'];
        self::check($country['id']===$id && $country['type']==='COUNTRY' && !$country['permissions']['manage']
            && $bounds['x']===-2 && $bounds['y']===-2 && $bounds['width']===5 && $bounds['height']===5
            && count($country['children'])===2,'country_snapshot');
        foreach ($links as $link) {
            $r = (int)$link['region'];
            $branch = $reader->snapshot($r,true)['children'][0];
            self::check($branch['id']===$id && $branch['children'][0]['id']===$r, 'region_snapshot');
        }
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
    public function run(?string $expected = null): array
    {
        $db = $this->db;
        self::check($db===Node::getDb() && $db->driverName==='pgsql', 'database');
        $outer = $db->getTransaction();
        self::check(!$outer || $db->createCommand('SELECT current_database()')->queryScalar()==='ablakin_ci', 'transaction');
        return $db->transaction(function () use ($db,$expected,$outer) {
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
            $old = (new Query())->select(['after_json','operation_id'])->from('world_audit')->where(['node_id'=>$world,'action'=>self::ACTION])->one($db);
            if ($old) {
                $receipt = json_decode($old['after_json'],true,512,JSON_THROW_ON_ERROR);
                self::check($receipt['countries']===1 && ($expected===null || hash_equals($receipt['preview'],$expected)), 'receipt');
                foreach ($receipt['links'] as $link) {
                    $r = $nodes[$link['region']];
                    $c = $nodes[$link['country']];
                    self::check($r['node_type']==='REGION' && (int)$r['parent_id']===(int)$c['id'] && $c['node_type']==='COUNTRY'
                        && (int)$c['parent_id']===$world && (int)$c['owner_user_id']===$bot && $c['status']==='active'
                        && $c['visibility']==='public', 'verify_link');
                }
                self::check(count($receipt['links'])===2 && $c['code']===self::CODE && (int)$c['position_x']===0
                    && (int)$c['position_y']===0 && array_intersect_key($c,WorldLayout::defaults('COUNTRY'))==WorldLayout::defaults('COUNTRY'), 'country');
                $this->verifyCountry($receipt['links']);
                $this->verifyFunding((int)$c['id'],$old['operation_id'],$receipt['summary']);
                $anchors = $this->anchors($receipt['ids']);
                self::check($receipt['anchors']===self::digest($anchors), 'verify_positions');
                return ['changed'=>0,'verified'=>1]+$receipt['summary'];
            }
            $regions = [];
            foreach (['north','south'] as $code) {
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
                && !Node::findOne(['code'=>self::CODE]), 'existing');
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
            $plan = self::layout($root,$regions,$blocked);
            $capital = $this->capital($world,$bot);
            $preview = self::digest([$world,$bot,$plan,$capital,$anchors,array_column($nodes,'parent_id'),array_column($nodes,'owner_user_id'),
                array_column($nodes,'visibility'),array_column($nodes,'status'),$keep['rules'],$keep['cells']]);
            $n = count($ids);
            $summary = ['countries'=>1,'regions'=>2,'objects'=>$n,'pairs'=>intdiv($n*($n-1),2),
                'camps'=>count(array_filter($nodes,fn($r)=>$r['plot_kind']==='campsite' && $r['status']==='active')),
                'cells'=>count($keep['cells']),'paid'=>count(array_filter($keep['cells'],fn($c)=>$c['state']==='open' && (float)$c['price']>0)),
                'viewers'=>count($visible),'shifted'=>0]+$capital;
            if ($expected===null) return ['changed'=>0,'verified'=>0,'preview'=>$preview]+$summary;
            self::check(hash_equals($preview,$expected), 'stale');
            $op = bin2hex(random_bytes(16));
            $db->createCommand()->insert('game_operation',['id'=>$op,'user_id'=>$bot,'type'=>self::ACTION,'created_at'=>time()]
                + EconomyRuntime::operationContext($db,['node_id'=>$world]))->execute();
            $links = $this->insertCountry($root,$regions,$bot,$op,$blocked);
            $this->verifyCountry($links);
            $country = $links[0]['country'];
            $this->fund($country,$bot,$op,$capital);
            $funded = (new EconomyHierarchy($db))->accounts($country)['budget'];
            self::check($funded['amount']===$capital['credited_cr'] && Money::parse($funded['reserved'])->isZero(),'funded');
            $after = $this->nodes($world);
            self::check(count($after)===$n+1 && $anchors===$this->anchors($ids), 'positions');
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
            (new WorldTree($db))->audit($bot,self::ACTION,'Страна с сохранением географии и прежних прав',
                ['regions'=>array_map(fn($r)=>array_intersect_key($r,array_flip(['id','parent_id','position_x','position_y'])),$regions)],
                ['id'=>$world,'ids'=>$ids,'links'=>$links,'countries'=>1,'anchors'=>self::digest($anchors),
                    'preview'=>$preview,'summary'=>$summary],$op);
            return ['changed'=>1,'verified'=>1]+$summary;
        });
    }

    private static function digest(array $data): string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
    }

    private function insertCountry(array $root, array $regions, int $bot, string $op, array $blocked): array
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
            if ((int)$r['position_x']!==0 || (int)$r['position_y']!==0) continue;
            $moved = false;
            for ($x=(int)$root['map_origin_x']; $x<$root['map_origin_x']+$root['map_width']; ++$x) {
                for ($y=(int)$root['map_origin_y']; $y<$root['map_origin_y']+$root['map_height']; ++$y) {
                    if (isset($blocked["$x:$y"])) continue;
                    $tree->assertFreePosition($world,$x,$y);
                    $moved = $db->createCommand()->update('world_node',['position_x'=>$x,'position_y'=>$y],
                        ['id'=>$r['id'],'parent_id'=>$world])->execute()===1;
                    $blocked["$x:$y"] = true;
                    break 2;
                }
            }
            self::check($moved,'no_staging_space');
        }
        $parent = Node::requireOne($world);
        $budget = new EconomyHierarchy($db);
        $country = NodeFactory::create($template,$parent,$bot,'Аблакия',self::CODE,['x'=>0,'y'=>0]);
        $id = (int)$country->id;
        $bounds = WorldLayout::defaults('COUNTRY');
        self::check(array_intersect_key($country->getAttributes(),$bounds)==$bounds,'bounds');
        $accounts = $budget->provision($id,$op);
        self::check(Money::parse($accounts['budget']['amount'])->isZero() && $budget->recordedRule($id)['parent_node_id']===$world,'budget');
        $links = [];
        $touch = ['revision'=>new Expression('revision+1'),'updated_at'=>time()];
        foreach ($regions as $code=>$r) {
            $region = (int)$r['id'];
            $local = ['position_x'=>$r['position_x'],'position_y'=>$r['position_y']];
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
