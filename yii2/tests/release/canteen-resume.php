<?php
use common\modules\world\models\domain\NpcInfrastructure;
use common\modules\world\modules\economy\models\domain\{BudgetSpending,EconomyHierarchy};
use WorldInteractionFixture\Clock;
use yii\db\Query;

// Hungry workers use their first crop themselves. This path does not use
// CanteenSupply's delivery route, nor may it create a sale or a new starter lot.
(static function () use ($db,$bot,$bag,$store,$step,$presence,$start,$world,$lots,$menu,$policy,$roots) {
    $trial=$db->beginTransaction();
    $now=Clock::$at;
    try {
        $garden=(int)(new Query())->select('id')->from('world_node')->where(['code'=>'npc-bot-garden'])->scalar($db);
        $camp=(int)$policy['site_node_id'];
        $fire=(int)(new Query())->select('id')->from('world_node')->where(['code'=>'npc-bot-cookfire'])->scalar($db);
        $account=(int)(new EconomyHierarchy($db))->accounts($garden)['budget']['id'];
        $free=static fn()=>(new BudgetSpending($db))->available($account)->decimal();
        $db->createCommand()->update('economy_account',['amount'=>new \yii\db\Expression('reserved+2')],['id'=>$account])->execute();
        $seed=(new Query())->from('craft_item')->where(['code'=>'world-carrot-seed'])->one($db);
        $seeds=static fn()=>(int)(new Query())->from('craft_inventory')->where(['storage_id'=>$bag['id'],'item_id'=>$seed['id']])->sum('item_quantity',$db);
        $db->createCommand()->update('persone',['credit'=>'0.0000'],['user_id'=>$bot])->execute();
        $db->createCommand()->upsert('world_player_health',['world_id'=>$world,'user_id'=>$bot,'hp'=>50,'revision'=>1],['hp'=>50])->execute();
        $db->createCommand()->update('world_night_policy',['activated_at'=>$start+86400],['world_id'=>$world])->execute();
        economyCheck($seeds()===3 && !$roots(),'founding garden has its original three seeds');
        $store->move($bot,$seed,-2);
        $empty=$db->beginTransaction();
        try {
            $store->move($bot,$seed,-1);
            (new NpcInfrastructure($db))->addCampFacilities($policy,$store->operationId);
            economyCheck(!$roots() && !$seeds(),'maintenance cannot replace the original seed grant');
            $action=$step();
            for ($i=0;$action==='supply_travel' && $i<5;$i++) {
                Clock::$at=$presence->current($bot)['journey']['arrives_at']+31;
                $action=$step();
            }
            economyCheck($action==='gather' && $roots()===1 && !$seeds() && $free()==='2.0000' && !$menu()['offer'],
                'only a first quota root can restart the empty garden: '.$action);
            $store->move($bot,(new Query())->from('craft_item')->where(['code'=>'world-carrot'])->one($db),-1);
            Clock::$at+=31;
            economyCheck($step()==='waiting_food' && !$seeds() && !$roots() && $free()==='2.0000' && !$menu()['offer'],
                'after the single claim no seed or root means no sowing, no replacement starter grant and no charge');
        } finally { Clock::$at=$now; $empty->rollBack(); }
        // The last meal was cooked at the fire. A repeat limit and low health
        // must not strand a funded operator there, nor allow a third meal.
        $return=$db->beginTransaction();
        try {
            $db->createCommand()->update('world_player_health',['hp'=>15],['world_id'=>$world,'user_id'=>$bot])->execute();
            $profile=\common\modules\world\models\domain\EconomyRuntime::current($db);
            $carrotMeal='world-cooked-carrot';
            $meal=static fn()=>array_column(\common\modules\world\models\domain\WorldFood::state($db,$bot)['foods'],null,'code')[$carrotMeal];
            for ($i=0,$limit=$meal()['repeat_remaining'];$i<$limit;$i++) {
                $db->createCommand()->insert('world_health_event',['world_id'=>$world,'user_id'=>$bot,
                    'operation_id'=>\common\modules\world\models\domain\CharacterAutomation::operation($db,$bot),
                    'hp_before'=>7,'hp_after'=>15,'kind'=>'food:'.$carrotMeal,'profile_id'=>$profile['id'],
                    'created_at'=>$start-600+$i])->execute();
            }
            $position=['node_id'=>$fire,'seen_at'=>$start-600,'revision'=>5,'walk_world_id'=>null,'walk_arrives_at'=>null];
            $db->createCommand()->upsert('world_presence',['user_id'=>$bot]+$position,$position)->execute();
            $unfunded=$db->beginTransaction();
            try {
                $db->createCommand()->update('economy_account',['amount'=>new \yii\db\Expression('reserved+1.7837')],['id'=>$account])->execute();
                economyCheck(!$meal()['repeat_remaining'] && $step()==='waiting_food' && $seeds()===1
                    && !$presence->current($bot)['journey'],'no unfunded planting trip during the meal limit');
            } finally { $unfunded->rollBack(); }
            $route=[];
            for ($i=0;$i<10;$i++) {
                $action=$step();
                $travel=$presence->current($bot)['journey'];
                if ($travel) {
                    economyCheck($seeds()===1 && $travel['arrives_at']>Clock::$at,'seed remains in the bag until the worker arrives');
                    $route[]=$travel['target_node_id'];
                }
                if ($action==='sow') break;
                Clock::$at=($travel['arrives_at']??Clock::$at)+31;
            }
            economyCheck($action==='sow' && !$seeds() && !$meal()['repeat_remaining']
                && array_slice($route,0,2)===[$camp,$garden] && $free()==='2.0000',
                'low health and meal cooldown allow a funded return from fire via camp and garden: '.$action);
        } finally { Clock::$at=$now; $return->rollBack(); }
        $phases=[]; $legs=[]; $from=null;
        for ($i=0;$i<30;$i++) {
            $phase=$step();
            $phases[]=$phase;
            $here=$presence->current($bot);
            $trip=$here['journey'];
            if ($trip && $from) {
                economyCheck($trip['arrives_at']>Clock::$at,'food leg takes real travel time');
                $legs[]=$trip['target_node_id'];
            }
            $cycle=(new Query())->from('world_crop_cycle')->where(['owner_user_id'=>$bot,'closed_at'=>null])->one($db);
            Clock::$at=($trip['arrives_at'] ?? Clock::$at)+31;
            if ($cycle && $phase==='water') Clock::$at=max(Clock::$at,min((int)$cycle['ready_at'],(int)($cycle['water_due_at']??PHP_INT_MAX)));
            if ($phase==='fetch_harvest' && !$from) {
                $from=$here['node_id'];
                $closed=$db->beginTransaction();
                try {
                    $db->createCommand()->update('world_node',['condition'=>0],['id'=>$fire])->execute();
                    $step();
                    economyCheck($presence->current($bot)['node_id']===$from && $roots()===2,
                        'inactive fire cannot trigger a detour or consume ingredients');
                } finally { $closed->rollBack(); }
            }
            if ($phase==='sow' && in_array('eating',$phases,true)) break;
        }
        economyCheck($from && array_slice($legs,0,6)===[$garden,$camp,$fire,$camp,$garden,$from],
            'hungry worker walks through the camp to cook and back to the same lot');
        $counts=array_count_values($phases);
        economyCheck(($counts['sow']??0)===2 && ($counts['water']??0)===2 && ($counts['harvest']??0)===1 &&
            ($counts['cook']??0)===1 && ($counts['eating']??0)===1 && ($counts['make_seeds']??0)===1 && $cycle &&
            $seeds()===1 && !$roots() && $free()==='0.0000' && !$lots->exists($db) &&
            (float)(new Query())->select('credit')->from('persone')->where(['user_id'=>$bot])->scalar($db)===0.0,
            'one seed, no personal money, two funded Cr: eat once and replant without creating a sale');
    } finally { Clock::$at=$now; $trial->rollBack(); $db->schema->refresh(); }
})();
