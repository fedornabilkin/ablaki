<?php
use common\modules\world\models\domain\{NpcInfrastructure,TestWorldGeography,WorldAccessPolicy,WorldGeography,WorldQuery,WorldWalk,WorldMapGeometry};
use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use common\modules\world\modules\economy\value\Money;
use yii\db\Query;

(static function ($db) {
    $policy = (new NpcInfrastructure($db))->policy();
    $world = (int)$policy['world_id']; $bot = (int)$policy['bot_user_id'];
    $geography = new TestWorldGeography($db);
    $query = fn($table)=>(new Query())->from($table);
    $wallet = fn()=>Money::parse((string)$query('persone')->select('credit')->where(['user_id'=>$bot])->scalar($db));
    $budget = new EconomyHierarchy($db);
    foreach (['0','10000'] as $balance) {
        $tx = $db->beginTransaction();
        try {
            $db->createCommand()->update('persone',['credit'=>$balance],['user_id'=>$bot])->execute();
            $tiles = fn()=>$query('world_map_cell')->select(['id','price','operation_id','state'])->orderBy('id')->indexBy('id')->all($db);
            $before = $tiles();
            $money = $wallet();
            $result = $geography->run();
            $target = Money::parse((string)$policy['target_budget_cr']);
            $debit = $balance === '0' ? Money::parse('0') : $target->multiply(2);
            economyCheck($result['changed'] && $result['countries']===2 && $result['overflow']===0
                && $money->subtract($wallet())->compare($debit)===0 && $result['debited_cr']===$debit->decimal(),
                'country budgets are equal, affordable and covered by the NPC wallet only');
            $after = $tiles();
            economyCheck(array_intersect_key($after,$before)===$before,'map receipts and ownership states were retained');
            $rows = $query('world_node')->where(['root_id'=>$world])->andWhere(['<>','status','archived'])->indexBy('id')->all($db);
            $taken = [];
            foreach ($rows as $node) {
                if ((int)$node['map_width']!==5 || (int)$node['map_height']!==5 || (int)$node['map_origin_x']!==-2 || (int)$node['map_origin_y']!==-2)
                    throw new RuntimeException('Legacy map not converted.');
                if (!$node['parent_id']) continue;
                foreach (WorldMapGeometry::cells($node['footprint_json'],(int)$node['position_x'],(int)$node['position_y']) as $cell) {
                    $key=$node['parent_id'].':'.$cell['x'].':'.$cell['y'];
                    if (isset($taken[$key]) || abs($cell['x'])>2 || abs($cell['y'])>2) throw new RuntimeException('Overlapping objects after conversion.');
                    $taken[$key]=true;
                }
            }
            $player = new WorldAccessPolicy(35001);
            $camps = WorldGeography::camps($db,$player,$world);
            economyCheck(count($camps)>0 && count($camps)<=2 && in_array((int)$policy['site_node_id'],array_column($camps,'id'),true),
                'atlas returns real visible camps including the public NPC site');
            $cards = new WorldQuery($db,$player);
            $countries = array_filter($rows,fn($n)=>$n['node_type']==='COUNTRY');
            $walk = new WorldWalk($db);
            foreach ($countries as $country) {
                $id=(int)$country['id'];
                $region = $query('world_node')->where(['node_type'=>'REGION','parent_id'=>$id])->one($db);
                $regionId = (int)$region['id'];
                $path = $cards->snapshot($regionId,true);
                economyCheck((int)$country['parent_id']===$world && (int)$country['owner_user_id']===$bot
                    && !$player->owns($country) && (new WorldAccessPolicy($bot))->owns($country)
                    && !$cards->node($id)['permissions']['manage'] && $path['children'][0]['type']==='COUNTRY'
                    && $path['children'][0]['children'][0]['id']===$regionId && count($path['children'])===1,
                    'a country is a real bot-owned parent, with a filtered path and read-only public access');
                economyCheck($budget->recordedRule($regionId)['parent_node_id']===$id && $budget->recordedRule($id)['parent_node_id']===$world
                    && Money::parse((string)$budget->accounts($id)['budget']['amount'])->multiply(2)->compare($debit)===0,'budget parents and account balance match the map');
                $point=$walk->anchor($regionId);
                foreach (['x','y'] as $axis) {
                    $expected = $country['position_'.$axis]*50000000 + $region['position_'.$axis]*10000000;
                    if ($point[$axis.'_mm']!==$expected) throw new RuntimeException('Incorrect geographic scale.');
                }
            }
            economyCheck(!$geography->run()['changed'] && $money->subtract($wallet())->compare($debit)===0 && $tiles()===$after,
                'repeated conversion never charges or places objects twice');
        } finally { $tx->rollBack(); }
    }
})($db);
require __DIR__.'/world-country-capital.php';
require __DIR__.'/world-country-transfer.php';
