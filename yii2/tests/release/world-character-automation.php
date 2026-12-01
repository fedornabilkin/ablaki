<?php
/** Disposable-world integration including the production catalog publisher and world clock. */
require __DIR__.'/world-balance.php';

use common\modules\world\models\{Command,Node};
use common\modules\world\models\domain\{AutomationElixir,CharacterAutomation,EconomyRuntime,NpcCanteen,WorldFood};
use common\modules\world\models\domain\{SupplyGrant,WorldFlags};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory,CraftStorage,CraftWorkspace};
use common\services\user\UserActivity;
use WorldInteractionFixture\Clock;
use yii\db\Query;

if (!UserActivity::available($db)) {
    // The small user fixture omits the legacy login/backfill columns.
    $db->createCommand()->addColumn('user','latest_activity',$db->getSchema()->createColumnSchemaBuilder('datetime'))->execute();
}
$db->schema->refresh();
$tx = $db->beginTransaction();
try {
    $world = EconomyRuntime::world($db);
    $rules = EconomyRuntime::current($db)['profile']['automation'];
    $fastClock = \common\modules\world\models\WorldTime::runtimeProfile($db,['automation'=>$rules,'actions'=>['test'=>['work_seconds'=>60]]],['world_time_rate'=>10]);
    economyCheck($fastClock['automation']===$rules && $fastClock['actions']['test']['work_seconds']===6,'accelerated game hours preserve real absence and dose duration');
    $start = (new DateTimeImmutable('@'.time()))->setTimezone(new DateTimeZone('Europe/Moscow'))->modify('+1 day')->setTime(8,0)->getTimestamp();
    Clock::$at = $start;
    $db->createCommand()->update('world_node',['settings_json'=>'{}'],['id'=>$world])->execute();
    $db->createCommand()->update('world_night_policy',['activated_at'=>$start+86400],['world_id'=>$world])->execute();
    $db->createCommand()->update('world_membership',['joined_at'=>$start-3600],['world_id'=>$world,'user_id'=>$freshUser])->execute();
    $db->createCommand()->update('user',['latest_activity'=>UserActivity::date($start-600)],['id'=>$freshUser])->execute();
    $key = ['user_id'=>$freshUser,'world_id'=>$world];
    $engine = new CharacterAutomation($db);
    $tick = static function () use ($engine,$world,$freshUser) {
        $engine->perform(['world'=>$world,'user'=>$freshUser],['owner_user_id'=>$freshUser]);
        return $engine->view($freshUser);
    };
    $op = CharacterAutomation::operation($db,$freshUser);
    $initial = AutomationElixir::count($db,$freshUser);
    if ($initial) AutomationElixir::move($db,$freshUser,-$initial,$op);
    $store = new CraftStorage($db); $store->operationId = $op;
    $inventory = new CanonicalInventory($store);
    $backpack = $inventory->backpack($freshUser);
    $supplies = new SupplyGrant($db);
    $plan = $supplies->plan($freshUser,'gather');
    $daily = array_column($plan['items'],null,'code');
    economyCheck($daily[AutomationElixir::CODE]['quantity']===1,'daily supplies include exactly one dose');
    $testGrant=$db->beginTransaction();
    try {
        $supplies->grant($store,$freshUser,'gather',$plan);
        economyCheck(AutomationElixir::count($db,$freshUser)===1,'collecting the daily supply places the dose in the backpack');
        economyReject(static fn()=>$supplies->grant($store,$freshUser,'gather'),'SUPPLIES_ALREADY_CLAIMED');
    } finally { $testGrant->rollBack(); }
    $testCraft=$db->beginTransaction();
    try {
        foreach (['classic-bottle'=>1,'world-magic-herb'=>2,'classic-water'=>1] as $code=>$quantity)
            $inventory->change($freshUser,(new Query())->from('craft_item')->where(['code'=>$code])->one($db),$quantity);
        $recipe=(new Query())->select('id')->from('craft_recipe')->where(['code'=>AutomationElixir::CODE,'active'=>1])->scalar($db);
        $payload=['node_id'=>(int)$siteId,'recipe_id'=>(int)$recipe,'quantity'=>1,'source_storage_ids'=>[(int)$backpack['id']],
            'output_storage_id'=>(int)$backpack['id'],'equipment_instance_ids'=>[],'use_object_budget'=>false];
        $workspace=new CraftWorkspace($db,new WorldFlags($db,Yii::$app->getModule('world')));
        $quote=$workspace->preview($freshUser,$payload);
        $workspace->craft($freshUser,bin2hex(random_bytes(16)),$payload,$quote['quote_id'],(array)$quote['expected_revisions']);
        economyCheck(AutomationElixir::count($db,$freshUser)===1,'crafting the published recipe gives one dose');
    } finally { $testCraft->rollBack(); }
    $node = (int)NpcCanteen::place($db)['id'];
    $offer = AutomationElixir::offer($db,$node);
    economyCheck($offer && $offer['unit_price']==='12.0000' && $rules['dose_seconds']===14400,'bot sells four-hour doses at the published price');
    $db->createCommand()->update('persone',['credit'=>'36.0000'],['user_id'=>$freshUser])->execute();
    $request = bin2hex(random_bytes(16));
    $buy = static fn()=>Command::run($freshUser,$request,'world.automation.purchase',['node_id'=>$node,'unit_price'=>$offer['unit_price']],
        static fn($op)=>AutomationElixir::buy($db,$freshUser,$node,$offer['unit_price'],$op));
    economyCheck($buy()===$buy() && AutomationElixir::count($db,$freshUser)===1 &&
        (float)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db)===24.0,'shop replay grants one dose and charges exactly once');
    economyReject(static fn()=>AutomationElixir::buy($db,$freshUser,$node,'1.0000',$op),'ELIXIR_OFFER_CHANGED');
    AutomationElixir::move($db,$freshUser,1,$op);
    $db->createCommand()->update('world_player_health',['hp'=>100],$key)->execute();
    // Two actual nodes in the same instruction tree, both in need of repair.
    $db->createCommand()->update('world_node',['condition'=>1],['id'=>[$siteId,$forestId]])->execute();
    $engine->discover();
    economyCheck((new Query())->from('game_job')->where(['type'=>CharacterAutomation::JOB,'owner_user_id'=>$freshUser])->exists($db),'worker discovers an offline player carrying a dose');
    $manualWalk = $db->beginTransaction();
    try {
        $presence = new \common\modules\world\models\domain\WorldPresence($db);
        $city = (int)Node::requireOne(['code'=>'south-city'])->id;
        $walk = $presence->visit($freshUser,$city,$presence->current($freshUser)['revision'],false)['current'];
        $walking = $tick();
        economyCheck($walk['journey'] && $walking['phase']==='travel' && $walking['doses']===2 &&
            $presence->current($freshUser)['journey']===$walk['journey'], 'going offline continues the manual route without consuming an elixir or selecting another job');
    } finally { $manualWalk->rollBack(); }
    $testBed = $db->beginTransaction();
    try {
        $shelter = \common\modules\world\models\NodeFactory::create(\common\modules\world\models\NodeTemplate::requireOne(['code'=>'starter-shelter']),
            Node::requireOne($siteId),$freshUser,'Automation shelter','automation-bed-test',null,'constructing');
        $db->createCommand()->update('world_node',['status'=>'active','operational_status'=>'active','condition'=>1],['id'=>$shelter->id])->execute();
        $shelter->refresh();
        $storage = (new \common\modules\world\models\domain\PlacementProvisioner($db))->interior($shelter);
        $bedItem=(new Query())->from('craft_item')->where(['code'=>'classic-bed'])->one($db);
        $db->createCommand()->insert('craft_inventory',['user_id'=>$freshUser,'item_id'=>$bedItem['id'],'item_quantity'=>1,'storage_id'=>$storage,'slot'=>1,'revision'=>1])->execute();
        $inventoryId=(int)$db->getLastInsertID();
        require_once $yiiRoot.'/console/world-migrations/m261201_120000_character_automation.php';
        $migration = new m261201_120000_character_automation(['db'=>$db]);
        $migration->safeUp(); $migration->safeUp();
        $equipment = (new Query())->from('craft_equipment_instance')->where(['inventory_id'=>$inventoryId,'status'=>'active']);
        economyCheck((int)$equipment->count('*',$db)===1,'migrating an old bed twice creates exactly one physical unit');
        $bedBefore = $equipment->one($db);
        $profile = EconomyRuntime::current($db)['raw_profile'];
        $profile['automation']['absence_seconds']++;
        $publisher = new \common\modules\world\models\domain\EconomyProfilePublisher($db);
        $published = $publisher->publish($profile,$publisher->preview($profile)['digest'],9001,'Automated profile upgrade fixture');
        economyCheck($published['changed'] && $equipment->one($db) === $bedBefore, 'publishing a changed profile preserves an existing physical bed');
        $db->createCommand()->update('craft_equipment_instance',['durability'=>0],['inventory_id'=>$inventoryId])->execute();
        foreach (['classic-plank'=>3,'classic-rope'=>1,'classic-fibre'=>2] as $code=>$quantity)
            $inventory->change($freshUser,(new Query())->from('craft_item')->where(['code'=>$code])->one($db),$quantity);
        $departure=$tick();
        economyCheck($departure['phase']==='travel' && (int)$equipment->one($db)['durability']===0,'offline travel starts before a distant bed can be repaired');
        $travel = new \common\modules\world\models\domain\WorldPresence($db);
        Clock::$at = $travel->current($freshUser)['journey']['arrives_at'];
        $decision=$tick();
        economyCheck($decision['phase']==='furnishing' && (int)$equipment->one($db)['durability']>0,'repairs a broken bed before its damaged shelter and campsite');
    } finally { $testBed->rollBack(); Clock::$at=$start; }
    $travel = new \common\modules\world\models\domain\WorldPresence($db);
    $departure = $tick();
    economyCheck($departure['phase']==='travel' && $departure['doses']===1,'first dose covers the trip to a validated job');
    Clock::$at = $travel->current($freshUser)['journey']['arrives_at'];
    $first = $tick();
    economyCheck($first['phase']==='repair' && $first['doses']===1 && $first['until_at']===$start+14400,'first useful instruction activates exactly one dose');
    $chosen = (new Query())->select('target_id')->from('world_automation')->where($key)->scalar($db);
    economyCheck((int)$chosen===$forestId,'a damaged child is repaired before its parent campsite');
    economyCheck($first===$tick(),'replaying the same tick changes neither stock nor diary');
    Clock::$at += 30; $tick();
    economyCheck((int)(new Query())->select('worked_seconds')->from('world_build')->where(['active_node_id'=>$forestId])->scalar($db)===10,'thirty real seconds earn ten seconds of construction');
    $db->createCommand()->update('world_player_health',['hp'=>35],$key)->execute();
    Clock::$at += 30;
    $need=$tick();
    economyCheck(in_array($need['phase'],['waiting_food','eating'],true),'personal nutrition preempts an active repair');
    Clock::$at = $start+14400;
    $renewed=$tick();
    economyCheck($renewed['doses']===0 && $renewed['until_at']===$start+28800 && in_array($renewed['phase'],['eating','lunch','waiting_food'],true),'next dose starts at expiry during lunch without performing work');
    Clock::$at = $start+28800;
    $empty=$tick();
    economyCheck($empty['phase']==='no_elixir' && $empty['until_at']===0,'last dose ends automation and selects lodging');
    AutomationElixir::move($db,$freshUser,1,$op);
    Clock::$at += 30; UserActivity::touch($db,$freshUser,Clock::$at);
    $manual=$tick();
    economyCheck($manual['phase']==='manual' && $manual['doses']===1,'activity in any session prevents automated spending and work');
    Clock::$at = $start + 86400;
    $db->createCommand()->update('world_night_policy',['activated_at'=>Clock::$at+86400],['world_id'=>$world])->execute();
    $db->createCommand()->update('world_player_health',['hp'=>100],$key)->execute();
    $water=Node::requireOne(['code'=>'npc-bot-water']);
    $work=\common\modules\world\models\domain\WorldSources::start((int)$water->id,$freshUser,$op,'gather-water',null,null,true);
    $departure=$tick();
    economyCheck($departure['phase']==='travel','accepted employment in another city requires travel');
    Clock::$at = $travel->current($freshUser)['journey']['arrives_at'];
    $resumed=$tick();
    economyCheck($resumed['phase']==='source' && $resumed['job_node']===(int)$water->id,'accepted hired extraction resumes ahead of another vacancy ('.$resumed['phase'].', job '.($resumed['job_node'] ?? 0).')');
    economyCheck(\common\modules\world\models\domain\AutomationWork::freePlaces($water,9010)===$rules['source_places']-1,'accepted batch and retained job occupy exactly one place');
    $balance=static fn()=>(string)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db);
    $prior=\common\modules\world\modules\economy\value\Money::parse($balance());
    $terms=json_decode($work['definition_json'],true);
    $duration=max(1,(int)$terms['work_seconds']);
    for ($n=0; $n<=intdiv($duration,10); $n++) {
        Clock::$at+=30; $tick();
        if ((new Query())->from('world_source_work')->where(['id'=>$work['id'],'status'=>'completed'])->exists($db)) break;
    }
    $expected=$prior->add(\common\modules\world\modules\economy\value\Money::parse($terms['employment']['reward_cr']));
    economyCheck($expected->compare(\common\modules\world\modules\economy\value\Money::parse($balance()))===0,'offline source completion credits precisely the accepted wage');
    $completed = array_values(array_filter($engine->view($freshUser)['diary'],static fn($entry)=>$entry['kind']==='source_completed'));
    economyCheck($completed && $completed[0]['facts']['earned_cr']===$terms['employment']['reward_cr']
        && $completed[0]['facts']['items']===$terms['output'],'the private diary records the actual output and exact wage');
    $hire=(new Query())->select('hire_id')->from('world_automation')->where($key)->scalar($db);
    economyCheck($hire && $engine->view($freshUser)['job_node']===(int)$water->id,'employment survives completion of its batch');
    $other=9010;
    $db->createCommand()->insert('world_automation',['world_id'=>$world,'user_id'=>$other,'job_node'=>$water->id,'action_code'=>'gather-water',
        'hire_id'=>CharacterAutomation::log($db,$world,$other,'hired',(int)$water->id)])->execute();
    \common\modules\world\models\domain\AutomationWork::trim($water,1);
    economyCheck($engine->view($other)['job_node']===null && $engine->view($freshUser)['job_node']===(int)$water->id,'reducing capacity dismisses the latest arrival first');
    economyCheck(!array_filter(CharacterAutomation::EVENT_RULES) && count(CharacterAutomation::EVENT_RULES)===5,'reserved event types have no active instruction');
} finally { Clock::$at=null; $tx->rollBack(); }
echo "Character automation checks passed.\n";
