<?php
use WorldInteractionFixture\Clock;
use yii\db\Query;

require_once $yiiRoot.'/console/world-migrations/m270101_170000_canteen_trip.php';
(new m270101_170000_canteen_trip(['db'=>$db]))->up();
$db->schema->refresh();

$order=(new Query())->from('world_canteen_freight')->one($db);
economyCheck($order && $order['state']==='open','real sales hold for delivery');
for ($i=0;$i<12;$i++) {
    Clock::$at=($presence->current($bot)['journey']['arrives_at'] ?? Clock::$at)+31;
    $phase=$step();
    $cycle=(new Query())->from('world_crop_cycle')->where(['owner_user_id'=>$bot,'closed_at'=>null])->one($db);
    if($cycle && $phase==='water') Clock::$at=max(Clock::$at,min((int)$cycle['ready_at'],(int)($cycle['water_due_at']??PHP_INT_MAX))-31);
    if ($phase==='harvest') break;
}
economyCheck($phase==='harvest' && $tally()===3,'second harvest ready');
$target=(new Query())->from('craft_storage')->where(['node_id'=>(new Query())->select('id')->from('world_node')->where(['code'=>'npc-bot-warehouse']),'kind'=>'stockpile'])->one($db);
$reserve=new \common\modules\world\modules\craft\models\domain\CanonicalInventory($store);
$plan=$reserve->planCraft([], $target, [], [], $carrot,12);
$reserve->applyCraft($bot,$plan,$target,[],$carrot,'fixture');

$market=(new Query())->from('world_npc_market')->where(['bot_user_id'=>$bot])->one($db);
if ($market) {
    $counter=(new Query())->from('craft_storage')->where(['id'=>$market['storage_id']])->one($db);
    $profile=\common\modules\world\models\domain\EconomyRuntime::current($db);
    $plan=$reserve->planCraft([], $counter, [], [], $carrot, $profile['raw_profile']['market']['stock_per_item']);
    $reserve->applyCraft($bot,$plan,$counter,[],$carrot,'fixture');
}
$baseline=$tally();
$service = new \common\modules\world\models\domain\CanteenTransport($db);
$site=(int)(new Query())->select('starter_site_id')->from('world_membership')->where(['user_id'=>$freshUser])->scalar($db);

$engine = new \common\modules\world\models\domain\CharacterAutomation($db);
$db->createCommand()->update('user',['latest_activity'=>\common\services\user\UserActivity::date($start-1000)],['id'=>$freshUser])->execute();
$db->createCommand()->insert('world_automation',['world_id'=>$world,'user_id'=>$freshUser,'until_at'=>$start+14400,'tick_at'=>Clock::$at-60])->execute();
$job=static function () use ($engine,$freshUser,$world) {
    $engine->perform(['world'=>$world,'user'=>$freshUser],['owner_user_id'=>$freshUser]);
    return [$engine->view($freshUser)['phase']];
};
$cash=$wallet();
$active = static fn()=>(new Query())->from('world_canteen_trip')->where(['active_worker'=>$freshUser])->one($db);
$checked=false;
$visits=[];
for ($i=0;$i<18;$i++) {
    $leg=$job();
    $cur=$presence->current($freshUser);
    if ($cur['journey']) $visits[]=$cur['journey']['target_node_id'];
    if (!$leg || $leg[0]==='deliver_crop') break;
    if (($trip=$active()) && !$checked) {
        $checked=true;
        $carrier = static fn($seen) => $service->step($freshUser,$site,['world_id'=>$world],$seen,
            \common\modules\world\models\domain\CharacterAutomation::operation($db,$freshUser),$start+14400);
        $locks = new \common\modules\world\modules\craft\models\domain\ProductionReservations($db);
        economyCheck($carrier($start-600)[0]==='travel' && $locks->quantity($trip['inventory_id'])===2 && $wallet()===$cash,
            'two roots committed for the recorded route, no wage in transit');
        economyReject(static fn()=>$locks->assertWrite($trip['inventory_id'],['item_quantity'=>1]),'INVENTORY_RESERVED');
        $saved=Clock::$at;
        foreach (['manual','expired','depot_full','reroute','blocked'] as $failure) {
            $cancel=$db->beginTransaction();
            try {
                Clock::$at=$cur['journey']['arrives_at']+31;
                if ($failure==='depot_full') $db->createCommand()->update('craft_storage',['capacity'=>0],['id'=>$trip['depot_id']])->execute();
                if ($failure==='reroute') $db->createCommand()->update('world_presence',['revision'=>$trip['walk_revision']+1],['user_id'=>$freshUser])->execute();
                if ($failure==='blocked') $db->createCommand()->update('world_node',['condition'=>0],['id'=>$trip['source_id']])->execute();
                if ($failure==='expired') Clock::$at=$trip['deadline'];
                $out=$carrier($failure==='manual'?$trip['opened_at']:$start-600);
                economyCheck(!$out && !$active() && $wallet()===$cash && $tally()===$baseline && $locks->quantity($trip['inventory_id'])===0,
                    $failure.' releases only the lot, no lost cargo or pay');
            } finally { Clock::$at=$saved; $cancel->rollBack(); }
        }
    }
    Clock::$at=($cur['journey']['arrives_at']??Clock::$at)+31;
}
$result=(new Query())->from('world_canteen_trip')->where(['worker_id'=>$freshUser])->one($db);
economyCheck($checked && $result && !$active() && count($visits)>=3 && $leg[0]==='deliver_crop' && $wallet()===$cash+1.5 && $tally()===$baseline,
    'worker visits mini-store and returns with two real roots to the main warehouse');
$job();
economyCheck($wallet()===$cash+1.5 && !$carrier($start-600) && (new Query())->from('economy_transfer')->where([
    'id'=>$result['receipt_id'],'operation_id'=>$result['paid_op'],'kind'=>'resource_wage','amount'=>'1.5000'])->exists($db),
    'a retry leaves one wage from the original commitment');
