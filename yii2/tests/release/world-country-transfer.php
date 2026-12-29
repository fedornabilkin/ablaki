<?php
use common\modules\world\models\domain\{NpcInfrastructure, WorldAccessPolicy, WorldLayout, WorldQuery, WorldWalk};
use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use common\modules\world\modules\economy\models\domain\BudgetFunding;
use common\modules\world\modules\economy\value\Money;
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
        $grid = CountryTransfer::layout($root,$pair,[]);
        foreach ($pair as $r) if (!WorldLayout::contains($grid,$r['position_x'],$r['position_y']))
            throw new RuntimeException('Unexpected country bounds.');
        ++$cases;
    }
    economyCheck($cases===600,'all 600 ordered central region pairs fit one standard country at unchanged physical positions');
    $expectedFailure = static function ($fn,$reason) {
        try { $fn(); } catch (LogicException $e) { if ($e->getMessage()==="country.$reason") return true; throw $e; }
        return false;
    };
    $blocked = [];
    foreach ([-1,0,1] as $x) foreach ([-1,0,1] as $y) $blocked["$x:$y"] = true;
    economyCheck($expectedFailure(fn()=>CountryTransfer::layout($root,$pair,$blocked),'unavailable'),
        'a protected country slot cannot be overwritten');

    economyCheck($expectedFailure(fn()=>$transfer->run(),'outside_country') && $before()===$rows,
        'a region outside the central country blocks the transfer instead of moving a map');
    $other = Yii::createObject(fixtureDatabase());
    $blockedWriter = $other->beginTransaction();
    try {
        $other->createCommand('SELECT id FROM world_registry WHERE id=1 FOR UPDATE')->queryScalar();
        $timeout = false;
        try { $transfer->run(str_repeat('0',64)); }
        catch (yii\db\Exception $e) { $timeout = ($e->errorInfo[0]??null)==='55P03'; }
        economyCheck($timeout && $before()===$rows,'concurrent world write causes a bounded lock timeout with no partial changes');
    } finally { $blockedWriter->rollBack(); $other->close(); }
    foreach ([[1,0,'100.1234','99899.8766','0.0000'],[0,-1,'0','100000.0000','0.0000'],
        [-2,2,'99999.9999','0.0001','0.0000'],[2,-2,'100000','0.0000','0.0000'],[1,1,'110000','0.0000','10000.0000']]
        as [$x,$y,$cash,$issue,$left]) {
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
            $db->createCommand()->update('world_node',['plot_limit'=>null,'map_width'=>5,'map_height'=>5,
                'map_origin_x'=>-2,'map_origin_y'=>-2],['root_id'=>$world,'node_type'=>'SETTLEMENT'])->execute();
            $town = (int)$query('world_node')->select('id')->where(['root_id'=>$world,'code'=>'north-city'])->scalar($db);
            $db->createCommand()->update('persone',['credit'=>'25000.0000'],['user_id'=>$bot])->execute();
            $seed = bin2hex(random_bytes(16));
            $db->createCommand()->insert('game_operation',['id'=>$seed,'user_id'=>$bot,'type'=>'fixture.town','created_at'=>time()])->execute();
            economyCheck($expectedFailure(fn()=>$transfer->run(),'reference'),'missing NPC reference blocks issuance');
            (new BudgetFunding($db))->contribute($bot,$town,Money::parse('25000'),'Fixture capital',$seed);
            $db->createCommand()->update('persone',['credit'=>$cash],['user_id'=>$bot])->execute();
            $old = $before();
            $walk = new WorldWalk($db);
            $positions = array_map(fn($n)=>$walk->anchor((int)$n['id']),$old);
            $wallet = fn()=>$query('persone')->select(['user_id','credit'])->orderBy('user_id')->all($db);
            $inventory = fn()=>$query('craft_inventory')->orderBy('id')->all($db);
            $balance = $wallet();
            $items = $inventory();
            $preview = $transfer->run();
            economyCheck($expectedFailure(fn()=>$transfer->run(str_repeat('0',64)),'stale') && $before()===$old,
                'a stale preview cannot write to the world');
            if ($x===1 && $y===0) {
                fixtureTrigger($db,'country_stop','UPDATE','world_node','country test failure',
                    "NEW.code='south' AND OLD.parent_id<>NEW.parent_id");
                $failed = false;
                try { $transfer->run($preview['preview']); }
                catch (yii\db\Exception $e) { $failed = str_contains($e->getMessage(),'country test failure'); }
                dropFixtureTrigger($db,'country_stop','world_node');
                economyCheck($failed && $before()===$old && $transfer->run()===$preview && $wallet()===$balance,
                    'failure at the second region rolls back the entire country and allows retry');
                fixtureTrigger($db,'capital_stop','INSERT','economy_transfer','issue test failure',"NEW.kind='country_issue'");
                $failed = false;
                try { $transfer->run($preview['preview']); }
                catch (yii\db\Exception $e) { $failed = str_contains($e->getMessage(),'issue test failure'); }
                dropFixtureTrigger($db,'capital_stop','economy_transfer');
                economyCheck($failed && $before()===$old && $transfer->run()===$preview && $wallet()===$balance,
                    'failure at the issue rolls back the bot debit, ledger and geography');
            }
            $done = $transfer->run($preview['preview']);
            foreach ($balance as $idx=>$person) if ((int)$person['user_id']===$bot) $balance[$idx]['credit']=$left;
            $after = $before();
            economyCheck($done['issued_cr']===$issue && $done['credited_cr']==='100000.0000' && $wallet()===$balance
                && $done['debited_cr']===Money::parse($cash)
                    ->subtract(Money::parse($left))->decimal(),
                "fund one country with exact issue $issue and bot remainder $left");
            $cards = new WorldQuery($db,new WorldAccessPolicy(35001));
            $budget = new EconomyHierarchy($db);
            foreach ($regions as $region) {
                $id = (int)$region['id'];
                $country = $after[$after[$id]['parent_id']];
                $parent = (int)$country['id'];
                $path = $cards->snapshot($id,true);
                economyCheck($country['node_type']==='COUNTRY' && $country['owner_user_id']==$bot
                    && !$cards->node($parent)['permissions']['manage'] && $path['children'][0]['id']===$parent
                    && $path['children'][0]['children'][0]['id']===$id && count($after)===count($old)+1
                    && WorldLayout::contains($country,(int)$after[$id]['position_x'],(int)$after[$id]['position_y'])
                    && $budget->recordedRule($id)['parent_node_id']===$world && $budget->accounts($parent)['budget']['amount']==='100000.0000'
                    && (int)$after[$id]['position_x']===(int)$old[$id]['position_x']
                    && (int)$after[$id]['position_y']===(int)$old[$id]['position_y'],
                    'the original link opens through a public bot country and the recorded regional payee stays unchanged');
            }
            $new = array_map(fn($n)=>$walk->anchor((int)$n['id']),$old);
            $pairs = 0;
            foreach ($positions as $a=>$from) foreach ($positions as $b=>$to) if ($a<$b) {
                if (WorldWalk::route($from,$to,$b,false)!==WorldWalk::route($new[$a],$new[$b],$b,false))
                    throw new RuntimeException('Route distance or duration changed.');
                ++$pairs;
            }
            $again = $transfer->run($preview['preview']);
            economyCheck($done['changed'] && $done['verified'] && !$again['changed'] && $again['verified']
                && $done['pairs']===$pairs && $done['paid']>0 && $wallet()===$balance && $inventory()===$items && $before()===$after,
                "country transfer ($x,$y) preserves $pairs distances, times, land, private access, inventory and wallets on retry");
        } finally { $tx->rollBack(); }
    }
})($db);
