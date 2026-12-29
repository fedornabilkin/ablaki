<?php
/** Read-only production preflight; no application actions or credential output. */
defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'prod');
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'Production preflight failed: ' . get_class($error) . "\n"); exit(1);
});
$root = '/web/yii2';
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';
require $root . '/common/config/bootstrap.php';
require $root . '/console/config/bootstrap.php';
$config = yii\helpers\ArrayHelper::merge(
    require $root . '/common/config/main.php', getLocalConfig($root . '/common/config/main-local.php'),
    require $root . '/console/config/main.php', getLocalConfig($root . '/console/config/main-local.php')
);
$config = productionDatabaseConfig($config);
$db = Yii::createObject($config['components']['db']);
if (!$db instanceof yii\db\Connection || $db->driverName !== 'pgsql') throw new RuntimeException('Unexpected database driver.');
$db->open();
$db->createCommand('SET default_transaction_read_only=on')->execute();
$db->createCommand('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY')->execute();
try {
    $db->createCommand("SET LOCAL lock_timeout='500ms'")->execute();
    $db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
    $db->createCommand("SET LOCAL idle_in_transaction_session_timeout='15s'")->execute();
    $report = $db->createCommand("SELECT (current_setting('transaction_read_only')='on')::int AS read_only,
        (current_setting('server_version_num')::int/10000=16)::int AS pg16,
        (current_database()='ablaki_production')::int AS expected_db")->queryOne();
    if (array_sum($report) !== 3) throw new RuntimeException();
    $history = $db->createCommand('SELECT version FROM {{%migration}}')->queryColumn();
    $old = array_map(static fn($f) => basename($f, '.php'), glob($root.'/console/world-migrations/m*.php'));
    if (!$old) throw new RuntimeException();
    $report['missing_prior_migrations'] = count(array_diff($old, $history));
    $report['already_applied'] = count(array_intersect($history, ['m261222_060000_world_player_days',
        'm261228_200000_world_terrain', 'm261229_080000_camp_survey']));
    $report += $db->createCommand(<<<'SQL'
SELECT (to_regclass('world_player_day') IS NOT NULL)::int AS day_table,
    (SELECT count(*) FROM information_schema.columns WHERE table_schema=current_schema()
        AND (table_name,column_name) IN (('world_node','terrain_v1'),('world_map_cell','survey_json'))) AS existing_new_columns,
    (SELECT count(*) FROM world_node WHERE node_type='COUNTRY' AND status='active') AS countries,
    (SELECT count(*) FROM world_node n JOIN world_node p ON p.id=n.parent_id
        WHERE n.status='active' AND n.node_type='REGION' AND p.node_type='WORLD') AS direct_regions,
    (SELECT count(*) FROM world_node n JOIN world_template t ON n.template_id=t.id
        WHERE t.code='starter-site' AND n.status='active' AND (n.plot_kind IS DISTINCT FROM 'campsite' OR n.node_type<>'PLOT')) AS unmatched_starters,
    (SELECT count(*) FROM world_node n WHERE n.status='active' AND n.node_type='SETTLEMENT'
        AND (map_width,map_height,map_origin_x,map_origin_y)<>(5,5,-2,-2)) AS old_city_shapes,
    (SELECT count(*) FROM world_map_cell c LEFT JOIN world_node n ON c.parent_id=n.id
        WHERE n.id IS NULL OR c.x<n.map_origin_x OR c.y<n.map_origin_y OR c.x>=n.map_origin_x+n.map_width
            OR c.y>=n.map_origin_y+n.map_height) AS invalid_cells,
    (SELECT count(*) FROM (SELECT 1 FROM world_map_cell GROUP BY parent_id,x,y HAVING count(*)>1) z) AS duplicate_cells,
    (SELECT count(*) FROM world_map_cell c LEFT JOIN game_operation o ON o.id=c.operation_id
        WHERE c.state NOT IN ('discovered','open') OR c.price<0 OR (c.price>0 AND (o.id IS NULL OR c.state<>'open'))) AS suspect_receipts,
    (SELECT count(*) FROM world_map_cell WHERE state='open' AND price>0) AS paid_cells,
    (SELECT count(*) FROM world_map_cell WHERE state='open') AS all_open,
    (SELECT count(*) FROM world_map_cell WHERE state='discovered') AS all_discovered,
    (SELECT count(*) FROM world_construction WHERE status IN ('constructing','paused')) AS ongoing_constructions,
    (SELECT count(*) FROM world_node WHERE node_type IN ('SETTLEMENT','PLOT')) AS terrain_candidates,
    (SELECT count(*) FROM game_quote WHERE expires_at > EXTRACT(epoch FROM now()) AND operation_id IS NULL
        AND command_type IN ('world.map.buy','world.map.explore','world.start')) AS live_quotes,
    (SELECT count(*) FROM world_presence WHERE walk_arrives_at>EXTRACT(epoch FROM now())) AS pending_walks,
    (SELECT count(*) FROM world_build WHERE status IN ('building','constructing','paused')) AS ongoing_builds,
    (SELECT count(*) FROM world_node n WHERE n.status='active' AND n.node_type='PLOT' AND n.plot_kind='campsite'
        AND NOT EXISTS(SELECT 1 FROM world_node_closure k WHERE k.ancestor_id=n.id AND k.descendant_id=n.id AND k.distance=0)) AS missing_self,
    (SELECT count(*) FROM world_node n WHERE n.node_type='PLOT' AND n.plot_kind='campsite' AND n.status='active'
        AND n.root_id IS DISTINCT FROM (SELECT active_world_id FROM world_registry WHERE id=1)) AS outside_active_world
SQL)->queryOne();
    // Check ID allocation without calling nextval or changing a sequence.
    $report += $db->createCommand(<<<'SQL'
WITH target AS (
    SELECT pg_get_serial_sequence('world_map_cell','id')::regclass AS seq,
        COALESCE(max(id),0) AS highest FROM world_map_cell
), identity_source AS (
    SELECT s.last_value,s.increment_by,s.cache_size,s.cycle,t.highest,s.max_value
    FROM target t JOIN pg_class c ON c.oid=t.seq
    JOIN pg_namespace n ON n.oid=c.relnamespace
    JOIN pg_sequences s ON s.schemaname=n.nspname AND s.sequencename=c.relname
)
SELECT (SELECT count(*) FROM identity_source) AS sequence_found,
    (SELECT count(*) FROM identity_source WHERE last_value>=highest AND increment_by=1 AND cache_size=1
        AND NOT cycle AND max_value-last_value>=200000) AS sequence_safe,
    (SELECT count(*) FROM pg_index i WHERE i.indrelid='world_map_cell'::regclass AND i.indisvalid
        AND i.indisunique AND i.indpred IS NULL AND i.indnkeyatts=3 AND
        (SELECT array_agg(a.attname::text ORDER BY a.attname) FROM pg_attribute a
        WHERE a.attrelid=i.indrelid AND a.attnum=ANY(i.indkey))=ARRAY['parent_id','x','y']) AS unique_cell_indexes,
    (SELECT count(*) FROM world_node n LEFT JOIN world_node p ON p.id=n.parent_id
        WHERE n.status='active' AND n.node_type='PLOT' AND n.plot_kind='campsite'
        AND (p.node_type IS DISTINCT FROM 'SETTLEMENT' OR p.status IS DISTINCT FROM 'active'
            OR n.position_x NOT BETWEEN -2 AND 2 OR n.position_y NOT BETWEEN -2 AND 2)) AS odd_camp_parent,
    (SELECT count(*) FROM world_map_cell c JOIN world_node n ON c.parent_id=n.id
        WHERE n.status='active' AND n.node_type='PLOT' AND n.plot_kind='campsite' AND c.price>0) AS paid_l5,
    (SELECT count(*) FROM world_map_cell c JOIN world_node n ON c.parent_id=n.id
        WHERE n.status='active' AND n.node_type='PLOT' AND n.plot_kind='campsite'
            AND (c.x IS NULL OR c.y IS NULL OR c.state IS NULL)) AS null_camp_cells
SQL)->queryOne();
    // Technical coordinates stay in memory on the database host. Only aggregate counters leave this process.
    $nodes = $db->createCommand(<<<'SQL'
WITH RECURSIVE maps AS (
    SELECT n.id, 5 AS lvl FROM world_node n WHERE n.node_type='PLOT' AND n.plot_kind='campsite' AND n.status='active'
    UNION ALL SELECT n.id, m.lvl+1 FROM maps m JOIN world_node n ON n.parent_id=m.id
    WHERE n.status<>'archived' AND m.lvl<7
)
SELECT m.lvl,n.id,n.parent_id,n.node_type,n.plot_kind,n.position_x,n.position_y,n.map_width,n.map_height,n.map_origin_x,n.map_origin_y,
    n.status,(SELECT unlocked FROM world_bed WHERE node_id=n.id) AS unlocked,n.footprint_json, (n.owner_user_id IS NULL)::int AS no_owner,
    (n.owner_user_id IS DISTINCT FROM p.owner_user_id)::int AS foreign_owner
FROM maps m JOIN world_node n USING(id) LEFT JOIN world_node p ON n.parent_id=p.id LIMIT 20001
SQL)->queryAll();
    if (count($nodes)>20000) throw new RuntimeException();
    $ids = array_column($nodes, 'id');
    $cells = $tiles = $children = $placed = [];
    if ($ids) {
        $records = (new yii\db\Query())->select(['parent_id','x','y','state'])->from('world_map_cell')
            ->where(['parent_id'=>$ids])->limit(200001)->all($db);
        if (count($records)>200000) throw new RuntimeException();
        foreach ($records as $r) $cells[$r['parent_id']][$r['x'].':'.$r['y']] = $r['state'];
        $items = (new yii\db\Query())->select(['s.node_id','i.slot'])->from(['s'=>'craft_storage'])
            ->innerJoin(['i'=>'craft_inventory'], 'i.storage_id=s.id')->where(['s.node_id'=>$ids,'s.kind'=>'placement','s.status'=>'active'])
            ->andWhere(['>','i.item_quantity',0])->limit(200001)->all($db);
        if (count($items)>200000) throw new RuntimeException();
        foreach ($items as $item) $placed[$item['node_id']][] = (int)$item['slot'];
    }
} finally {
    $db->createCommand('ROLLBACK')->execute();
}
$report += array_fill_keys(explode(' ', 'camps camp_no_owner camp_empty camp_without_center camp_open camp_discovered corner_cells l5_outside l6_outside l7_outside nonstandard_l5 nonstandard_l6 nonstandard_l7 no_fit_l6 no_full_axis_l6 shifted_rooms active_same_owner_rooms foreign_l6 foreign_l7 pending_l6 duplicate_anchor bad_footprint footprint_overlap footprint_outside anchor_without_open item_overlap item_outside item_not_open real_map_strips projected_strips other_footprint_with_strip open_l6 discovered_l6 promoted_l6 inserted_l6 saved_open_in_rooms existing_in_strip new_in_strip complete_strips incomplete_rooms saved_l7_open'), 0);
$byId = array_column($nodes, null, 'id');
$fits = static fn($n,$x,$y) => $x >= $n['map_origin_x'] && $y >= $n['map_origin_y']
    && $x < $n['map_origin_x']+$n['map_width'] && $y < $n['map_origin_y']+$n['map_height'];
foreach ($nodes as $n) {
    $id = $n['id'];
    $lvl = (int)$n['lvl'];
    $standard = $n['map_origin_x']==-2 && $n['map_origin_y']==-2 && $n['map_width']==5 && $n['map_height']==5;
    if (!$standard) $report['nonstandard_l'.$lvl]++;
    foreach ($cells[$id] ?? [] as $key=>$state) {
        [$x,$y] = array_map('intval',explode(':',$key));
        if (max(abs($x),abs($y))>2) $report['l'.$lvl.'_outside']++;
        if ($lvl===6 && in_array($state,['open','discovered'],true)) $report[$state.'_l6']++;
        if ($lvl===7 && $state==='open') $report['saved_l7_open']++;
    }
    if ($lvl===5) {
        ++$report['camps'];
        $report['camp_no_owner'] += (int)$n['no_owner'];
        if (empty($cells[$id])) $report['camp_empty']++;
        if (($cells[$id]['0:0']??null)!=='open') $report['camp_without_center']++;
        continue;
    }
    $parent = $n['parent_id'];
    $x = (int)$n['position_x']; $y = (int)$n['position_y'];
    $key = "$x:$y";
    if (($cells[$parent][$key]??null)!=='open') $report['anchor_without_open']++;
    if (isset($children[$parent][$key])) $report['duplicate_anchor']++;
    if (!isset($children[$parent][$key]) || $n['status']==='active') $children[$parent][$key]=$n;
    if ($n['foreign_owner']) $report['foreign_l'.$lvl]++;
    if ($lvl===6 && $n['status']!=='active') $report['pending_l6']++;
    try {
        $json = $n['footprint_json'];
        if ($json) {
            $p = json_decode($json,true,16,JSON_THROW_ON_ERROR);
            $xs = array_column($p,'x'); $ys = array_column($p,'y');
            if (!$xs || !$ys || count($p)>32 || (max($xs)-min($xs))*(max($ys)-min($ys))>2500) throw new RuntimeException();
        }
        $parts = common\modules\world\models\domain\WorldMapGeometry::cells($json,$x,$y);
    } catch (Throwable $e) { $report['bad_footprint']++; continue; }
    foreach ($parts as $point) {
        $k = $point['x'].':'.$point['y'];
        if (isset($tiles[$parent][$k])) $report['footprint_overlap']++;
        if (!$fits($byId[$parent],$point['x'],$point['y'])) $report['footprint_outside']++;
        $tiles[$parent][$k]=true;
    }
}
foreach ($nodes as $n) {
    $id=$n['id'];
    foreach ($placed[$id]??[] as $slot) {
        $index = $slot-1;
        if ($index<0 || $index >= $n['map_width']*$n['map_height']) { $report['item_outside']++; continue; }
        $k = ($n['map_origin_x']+$index%$n['map_width']).':'.($n['map_origin_y']+intdiv($index,$n['map_width']));
        if (isset($tiles[$id][$k])) $report['item_overlap']++;
        if (($cells[$id][$k]??null)!=='open') $report['item_not_open']++;
    }
    if ($n['lvl']!=5) continue;
    foreach ($cells[$id]??[] as $key=>$state) {
        if (!in_array($state,['open','discovered'],true)) throw new RuntimeException();
        $report['camp_'.$state]++;
        [$x,$y] = array_map('intval',explode(':',$key));
        if (abs($x)===2 && abs($y)===2) $report['corner_cells']++;
        $child = $children[$id][$key]??null;
        if (!$child || $child['status']!=='active' || $child['foreign_owner'] || $n['no_owner'] || ($child['node_type']==='PLOT' && $child['plot_kind']==='campsite')) {
            if (!$child && isset($tiles[$id][$key])) ++$report['other_footprint_with_strip'];
            $report['projected_strips']++;
            $report['new_in_strip']+=3;
            continue;
        }
        ++$report['real_map_strips'];
        $h=[$x<0 ? 1:-1,0]; $vertical=[0,$y<0 ? 1:-1];
        $order=abs($x)>=abs($y) ? [$h,$vertical] : [$vertical,$h];
        $known=[];
        foreach ([[1,0],[-1,0],[0,1],[0,-1]] as [$u,$v]) {
            if (($cells[$id][($x+$u).':'.($y+$v)]??null)==='open') $known[]=[$u,$v];
        }
        $best=-1; $line=[];
        foreach ([...$order,[-$h[0],0],[0,-$vertical[1]]] as [$dx,$dy]) {
            $a = ['0:0',"$dx:$dy",(2*$dx).':'.(2*$dy)];
            $owned = count(array_filter($a, static fn($p)=>($cells[$child['id']][$p]??null)==='open'));
            $score = 4*(int)($fits($child,0,0) && $fits($child,2*$dx,2*$dy)) + (int)($owned===3);
            if ($score>$best) { $line=$a; $best=$score; }
        }
        if (($x || $y) && count($known)===1) {
            [$u,$v]=$known[0];
            $line=['0:0',"$u:$v",(2*$u).':'.(2*$v)];
        }
        if (!(($fits($child,-2,0) && $fits($child,2,0)) || ($fits($child,0,-2) && $fits($child,0,2)))) ++$report['no_full_axis_l6'];
        if ($best<4) ++$report['no_fit_l6'];
        if ($best===5) ++$report['complete_strips'];
        if (count(array_unique($line))!==3) throw new RuntimeException();
        foreach ($line as $p) {
            [$u,$v]=array_map('intval',explode(':',$p));
            if (!$fits($child,$u,$v)) continue;
            $report[($cells[$child['id']][$p]??null)==='open' ? 'existing_in_strip' : 'new_in_strip']++;
            $prior=$cells[$child['id']][$p]??null;
            if ($prior===null) ++$report['inserted_l6'];
            if ($prior==='discovered') ++$report['promoted_l6'];
            $room=$children[$child['id']][$p]??null;
            if ($room && !$room['foreign_owner'] && $room['status']==='active') {
                ++$report['active_same_owner_rooms'];
                $report['saved_open_in_rooms'] += count(array_filter($cells[$room['id']]??[],static fn($s)=>$s==='open'));
                if (!$fits($room,-2,-2) || !$fits($room,2,2)) {
                    ++$report['incomplete_rooms'];
                    if ($room['map_width']==5 && $room['map_height']==5) ++$report['shifted_rooms'];
                }
            }
        }
    }
}
$report += ['interiors'=>0,'locked_beds'=>0,'l7_add'=>0,'l7_upgrade'=>0,'changed_rooms'=>0];
foreach ($nodes as $n) {
    if ($n['lvl']!=7 || $n['foreign_owner'] || $n['status']!=='active' || $n['no_owner']) continue;
    ++$report['interiors'];
    if ($n['node_type']==='BED' && empty($n['unlocked'])) { ++$report['locked_beds'];continue; }
    $roomCells=$cells[$n['id']]??[];
    $new=25-count($roomCells);
    $upgrade=count(array_filter($roomCells,static fn($s)=>$s==='discovered'));
    $report['l7_add']+=$new;
    $report['l7_upgrade']+=$upgrade;
    if ($new || $upgrade) ++$report['changed_rooms'];
}
echo json_encode(array_map('intval',$report), JSON_THROW_ON_ERROR),"\n";
