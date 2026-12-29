<?php
use common\modules\world\models\domain\{NpcInfrastructure, WorldAccessPolicy, WorldLayout, WorldQuery, WorldWalk};
use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use yii\db\Query;

if ($db->driverName !== 'pgsql') return;
require_once dirname(__DIR__,3).'/deploy/geography/CountryTransfer.php';

(static function ($db) {
    $policy = (new NpcInfrastructure($db))->policy();
    $world = (int)$policy['world_id'];
    $bot = (int)$policy['bot_user_id'];
    $transfer = new CountryTransfer($db);
    $query = fn($table)=>(new Query())->from($table);
    $before = fn()=>$query('world_node')->where(['root_id'=>$world])->orderBy('id')->indexBy('id')->all($db);
    $rows = $before();
    $root = $rows[$world];
    $regions = array_column(array_filter($rows,fn($r)=>$r['parent_id']==$world),null,'code');
    $south = $regions['south'];
    $cases = 0;
    for ($i=0;$i<25;++$i) for ($j=0;$j<25;++$j) {
        if ($i===$j) continue;
        $pair = [];
        foreach ([$i,$j] as $idx) $pair[] = ['position_x'=>$idx%5-2,'position_y'=>intdiv($idx,5)-2];
        $grid = CountryTransfer::layout($root,$pair,[],2);
        if ($grid['dist']!==1) throw new RuntimeException('Adjacent country cells required.');
        foreach ($grid['local'] as $k=>$local) foreach (['x','y'] as $axis) {
            $c = $grid['slots'][$local['slot']][$axis];
            $r = $local['position_'.$axis];
            if (5*$c+$r!==$pair[$k]['position_'.$axis] || $r<$grid['o'.$axis] || $r>=$grid['o'.$axis]+5)
                throw new RuntimeException('Non-invertible country offset.');
        }
        ++$cases;
    }
    economyCheck($cases===600,'all 600 ordered central region pairs fit two adjacent countries at unchanged physical positions');
    $expectedFailure = static function ($fn,$reason) {
        try { $fn(); } catch (LogicException $e) { if ($e->getMessage()==="country.$reason") return true; throw $e; }
        return false;
    };
    $blocked = [];
    foreach ([-1,0,1] as $x) foreach ([-1,0,1] as $y) $blocked["$x:$y"] = true;
    economyCheck($expectedFailure(fn()=>CountryTransfer::layout($root,$pair,$blocked,2),'unavailable'),
        'a protected country slot cannot be overwritten');

    $dry = $transfer->run(2);
    economyCheck(!$dry['changed'] && $before()===$rows,'read-only country projection leaves the current map unchanged');
    $other = Yii::createObject(fixtureDatabase());
    $blockedWriter = $other->beginTransaction();
    try {
        $other->createCommand('SELECT id FROM world_registry WHERE id=1 FOR UPDATE')->queryScalar();
        $timeout = false;
        try { $transfer->run(2,$dry['preview']); }
        catch (yii\db\Exception $e) { $timeout = ($e->errorInfo[0]??null)==='55P03'; }
        economyCheck($timeout && $before()===$rows,'concurrent world write causes a bounded lock timeout with no partial changes');
    } finally { $blockedWriter->rollBack(); $other->close(); }
    foreach ([[1,0,2],[0,-1,2],[-2,2,2],[4,3,2],[1,1,1]] as [$x,$y,$count]) {
        $tx = $db->beginTransaction();
        try {
            $db->createCommand()->update('world_node',['position_x'=>$x,'position_y'=>$y],['id'=>$south['id']])->execute();
            $db->createCommand()->update('world_map_cell',['x'=>$x,'y'=>$y],
                ['parent_id'=>$world,'x'=>$south['position_x'],'y'=>$south['position_y']])->execute();
            $cell = $query('world_map_cell')->where(['state'=>'open'])->andWhere(['<>','parent_id',$world])->one($db);
            $db->createCommand()->update('world_map_cell',['price'=>'7.0000'],['id'=>$cell['id']])->execute();
            $now = time();
            $db->createCommand()->update('world_presence',['walk_world_id'=>$world,'walk_from_x_mm'=>-1000,
                'walk_from_y_mm'=>300,'walk_to_x_mm'=>4000,'walk_to_y_mm'=>8000,'walk_speed_mm_s'=>1500,
                'walk_started_at'=>$now-1,'walk_arrives_at'=>$now+9])->execute();
            $old = $before();
            $walk = new WorldWalk($db);
            $positions = array_map(fn($n)=>$walk->anchor((int)$n['id']),$old);
            $wallet = fn()=>$query('persone')->select(['user_id','credit'])->orderBy('user_id')->all($db);
            $inventory = fn()=>$query('craft_inventory')->orderBy('id')->all($db);
            $balance = $wallet();
            $items = $inventory();
            $preview = $transfer->run($count);
            economyCheck($expectedFailure(fn()=>$transfer->run($count,str_repeat('0',64)),'stale') && $before()===$old,
                'a stale preview cannot write to the world');
            if ($x===1 && $y===0) {
                fixtureTrigger($db,'country_stop','UPDATE','world_node','country test failure',
                    "NEW.code='south' AND OLD.parent_id<>NEW.parent_id");
                $failed = false;
                try { $transfer->run($count,$preview['preview']); }
                catch (yii\db\Exception $e) { $failed = str_contains($e->getMessage(),'country test failure'); }
                dropFixtureTrigger($db,'country_stop','world_node');
                economyCheck($failed && $before()===$old && $transfer->run(2)===$preview && $wallet()===$balance,
                    'failure at the second region rolls back both countries and allows retry');
            }
            $done = $transfer->run($count,$preview['preview']);
            $after = $before();
            $cards = new WorldQuery($db,new WorldAccessPolicy(35001));
            $budget = new EconomyHierarchy($db);
            foreach ($regions as $region) {
                $id = (int)$region['id'];
                $country = $after[$after[$id]['parent_id']];
                $parent = (int)$country['id'];
                $path = $cards->snapshot($id,true);
                economyCheck($country['node_type']==='COUNTRY' && $country['owner_user_id']==$bot
                    && !$cards->node($parent)['permissions']['manage'] && $path['children'][0]['id']===$parent
                    && $path['children'][0]['children'][0]['id']===$id
                    && WorldLayout::contains($country,(int)$after[$id]['position_x'],(int)$after[$id]['position_y'])
                    && $budget->recordedRule($id)['parent_node_id']===$world && (float)$budget->accounts($parent)['budget']['amount']===0.0,
                    'the original link opens through a public bot country and the recorded regional payee stays unchanged');
            }
            $new = array_map(fn($n)=>$walk->anchor((int)$n['id']),$old);
            $pairs = 0;
            foreach ($positions as $a=>$from) foreach ($positions as $b=>$to) if ($a<$b) {
                if (WorldWalk::route($from,$to,$b,false)!==WorldWalk::route($new[$a],$new[$b],$b,false))
                    throw new RuntimeException('Route distance or duration changed.');
                ++$pairs;
            }
            $again = $transfer->run($count,$preview['preview']);
            economyCheck($done['changed'] && $done['verified'] && !$again['changed'] && $again['verified']
                && $done['pairs']===$pairs && $done['paid']>0 && $wallet()===$balance && $inventory()===$items && $before()===$after,
                "country transfer ($x,$y) preserves $pairs distances, times, land, private access, inventory and wallets on retry");
        } finally { $tx->rollBack(); }
    }
})($db);
