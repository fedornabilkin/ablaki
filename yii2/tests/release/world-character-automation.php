<?php
/** Disposable-world integration including the production catalog publisher and world clock. */
require_once dirname(__DIR__, 2)."/vendor/autoload.php";
$apiConfig = require dirname(__DIR__, 2)."/api/config/main.php";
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
if (!$db->getTableSchema('user')->getColumn('blocked_at')) {
    $db->createCommand()->addColumn('user','blocked_at',$db->getSchema()->createColumnSchemaBuilder('integer'))->execute();
    $db->schema->refresh();
}
if (!$db->getTableSchema('user')->getColumn('auth_key')) {
    $db->createCommand()->addColumn('user','auth_key',$db->getSchema()->createColumnSchemaBuilder('string',64))->execute();
    $db->schema->refresh();
}
require_once $yiiRoot . '/console/world-migrations/m261201_210000_world_absence.php';
(new m261201_210000_world_absence(['db'=>$db]))->up();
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
    $eligibility = $db->beginTransaction();
    try {
        $owner = ['type'=>CharacterAutomation::JOB, 'owner_user_id'=>$freshUser];
        $jobs = (new Query())->from('game_job')->where($owner);
        $db->createCommand()->delete('world_automation', $key)->execute();
        $db->createCommand()->delete('game_job', $owner)->execute();
        $db->createCommand()->update('user', ['blocked_at'=>$start], ['id'=>$freshUser])->execute();
        $engine->discover();
        economyCheck(!$jobs->exists($db), 'discovery skips a blocked player');
        foreach ([null, 0] as $unblocked) {
            $db->createCommand()->update('user', ['blocked_at'=>$unblocked], ['id'=>$freshUser])->execute();
            $engine->discover();
            $engine->discover();
            economyCheck((int)$jobs->count('*', $db) === 1, 'discovery queues one job for either unblocked marker');
            $db->createCommand()->delete('game_job', $owner)->execute();
        }
        $engine->discover();
        $job = $jobs->one($db);
        $db->createCommand()->update('user', ['blocked_at'=>$start], ['id'=>$freshUser])->execute();
        $engine->perform(['world'=>$world, 'user'=>$freshUser], $job);
        economyCheck(!(new Query())->from('world_automation')->where($key)->exists($db), 'blocking after discovery prevents the queued tick');
    } finally { $eligibility->rollBack(); }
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
    $manualPickup = static function () use ($db,$siteId,$freshUser,$store) {
        $op = CharacterAutomation::operation($db,$freshUser,$siteId);
        $kit = \common\modules\world\models\Supplies::gather($siteId,$freshUser,$op);
        foreach ($kit['gathered_items'] as $entry) {
            $item = (new Query())->from('craft_item')->where(['id'=>$entry['item_id']])->one($db);
            $store->move($freshUser,$item,-$entry['quantity']);
        }
    };
    require __DIR__.'/territory-worker.php';
    $pickup = $db->beginTransaction();
    try {
        $travel = new \common\modules\world\models\domain\WorldPresence($db);
        $away = $travel->visit($freshUser,$forestId,$travel->current($freshUser)['revision'],false)['current'];
        Clock::$at = $away['journey']['arrives_at'];
        $firstPickup = $tick();
        $return = $travel->withNames($freshUser,$travel->current($freshUser))['journey'];
        economyCheck($firstPickup['phase']==='supply_travel' && $firstPickup['doses']===0 && $return['target_node_id']===$siteId
            && $return['target_node_name']===Node::requireOne($siteId)->name,'walking to the named campsite for unclaimed supplies needs no elixir');
        Clock::$at = $return['arrives_at'];
        $firstPickup = $tick();
        economyCheck($firstPickup['phase']==='gather' && $firstPickup['doses']===1,'offline pickup uses the daily kit and preserves its dose');
        economyReject($manualPickup,'SUPPLIES_ALREADY_CLAIMED');
        economyCheck($tick()===$firstPickup,'retrying the same pickup does not issue another kit');
    } finally { $pickup->rollBack(); Clock::$at=$start; }
    $mulchSetting = getenv('WORLD_GARDEN_MULCH_FIBRE');
    $survival = $db->beginTransaction();
    $previousIdentity = $app->user->identity;
    try {
        $site = Node::requireOne($siteId);
        $manualPickup();
        $create = static function (string $code, Node $parent, ?array $at=null) use ($db,$freshUser) {
            $node = \common\modules\world\models\NodeFactory::create(\common\modules\world\models\NodeTemplate::requireOne(['code'=>$code]),
                $parent,$freshUser,$code,'offline-test-'.$code,$at,'constructing');
            $db->createCommand()->update('world_node',['status'=>'active','condition'=>$node->max_condition,'unlocked'=>1],['id'=>$node->id])->execute();
            $node->refresh();
            return $node;
        };
        // This fixture bypasses building completion. Place three adjacent yards on the
        // unused north edge and give them real walkable interiors, not a diagonal jump.
        $shelter = $create('starter-shelter',$site,['x'=>-1,'y'=>-2]);
        $actor = (int)(new Query())->select('id')->from('game_actor')->where(['user_id'=>$freshUser])->scalar($db);
        $db->createCommand()->insert('world_housing_place',['room_id'=>$shelter->id,'plot_id'=>$siteId,'operation_id'=>$op,'created_at'=>$start])->execute();
        $place = (int)$db->getLastInsertID();
        $db->createCommand()->update('world_housing_interval',['active_actor_id'=>null,'active_place_id'=>null,'ended_at'=>$start],['active_actor_id'=>$actor])->execute();
        $db->createCommand()->insert('world_housing_interval',['place_id'=>$place,'actor_id'=>$actor,'active_place_id'=>$place,'active_actor_id'=>$actor,'started_at'=>$start,'operation_id'=>$op])->execute();
        $db->createCommand()->update('user',['auth_key'=>'before-logout','latest_activity'=>UserActivity::date($start)],['id'=>$freshUser])->execute();
        $app->user->setIdentity(\common\models\user\User::findOne($freshUser));
        economyCheck(Yii::createObject(\api\models\LoginForm::class)->logout() && $app->user->isGuest, 'production logout ends the player session');
        $db->createCommand()->update('world_player_health',['hp'=>35],$key)->execute();
        $db->createCommand()->update('persone',['credit'=>'0.0000'],['user_id'=>$freshUser])->execute();
        $foods = array_column(WorldFood::state($db,$freshUser)['foods'],'code');
        $foodIds = (new Query())->select('id')->from('craft_item')->where(['code'=>$foods]);
        $db->createCommand()->update('craft_inventory',['item_quantity'=>0,'item_id'=>null,'slot'=>null],['storage_id'=>$backpack['id'],'item_id'=>$foodIds])->execute();
        Clock::$at += $rules['absence_seconds'] + 1;
        $engine->discover();
        $queue = new \common\modules\world\support\JobQueue($db);
        do {
            $job = $queue->claim([CharacterAutomation::JOB]);
            economyCheck($job && $queue->perform($job,[$engine,'perform']), 'a background worker advances the unattended world');
        } while ((int)$job['owner_user_id'] !== $freshUser);
        $presence = new \common\modules\world\models\domain\WorldPresence($db);
        $journey = $presence->current($freshUser)['journey'];
        $offlinePhase = $engine->view($freshUser)['phase'];
        economyCheck($offlinePhase==='waiting_food' && $journey && $journey['target_node_id']===(int)$shelter->id,
            'a hungry offline player without food, money or elixirs seeks their assigned shelter: '.$offlinePhase);
        Clock::$at = $journey['arrives_at']+31;
        $tick();
        $alerts = (new Query())->from('game_outbox')->where(['user_id'=>$freshUser,'event_type'=>'world.automation.stuck']);
        economyCheck($presence->current($freshUser)['node_id']===(int)$shelter->id && (int)$alerts->count('*',$db)===1,
            'arrival requires no browser heartbeat and a persistent shortage sends one alert');
        $visit = $db->beginTransaction();
        $beforeVisit = Clock::$at;
        try {
            $returned = ++Clock::$at;
            UserActivity::touch($db, $freshUser, $returned);
            UserActivity::touch($db, $freshUser, $returned);
            $tick();
            economyCheck((int)$alerts->count('*',$db)===1, 'returning in two tabs does not send another help request');
            Clock::$at += max(300, $rules['absence_seconds']) + 31;
            $tick();
            Clock::$at += 301;
            $tick();
            $scopes = array_map(static fn($json)=>json_decode($json,true)['absent_since'], (clone $alerts)->select('payload_json')->column($db));
            sort($scopes);
            economyCheck($scopes === [$start, $returned], 'the same unresolved shortage is requested once again after the next departure');
        } finally { $visit->rollBack(); Clock::$at = $beforeVisit; }

        $garden = $create('garden',$site,['x'=>0,'y'=>-2]);
        // This fixture completes construction by hand. Materialise the same entry as a completed garden.
        \common\modules\world\models\domain\CampSurvey::forNode($db,$garden->getAttributes())->provision();
        $bed = $create('garden-bed',$garden);
        $fire = $create('cookfire',$site,['x'=>1,'y'=>-2]);
        $mini = $create('mini-storage-level-'.((int)$garden->hierarchy_level+1),$garden);
        $maps = new \common\modules\world\models\domain\PlacementProvisioner($db);
        foreach ([$shelter,$garden,$fire] as $yard) $maps->openInteriorMap($yard);
        $pathToBed = $presence->state($freshUser,(int)$bed->id)['destination'];
        economyCheck(empty($pathToBed['blocked']) && $pathToBed['duration_seconds']>0,'a surveyed passage links the shelter to the crop');
        $db->createCommand()->insert('craft_storage',['identity_key'=>'stockpile:offline-garden','kind'=>'stockpile','node_id'=>$mini->id,
            'owner_user_id'=>$freshUser,'capacity'=>5])->execute();
        $db->createCommand()->insert('world_build',['node_id'=>$bed->id,'parent_id'=>$garden->id,'owner_user_id'=>$freshUser,'status'=>'completed',
            'required_seconds'=>30,'worked_seconds'=>30,'labor_budget'=>'0.0000','materials_json'=>'{}','revision'=>1,'created_at'=>$start,'finished_at'=>$start])->execute();
        $edibles = array_column(WorldFood::state($db,$freshUser)['foods'],'code');
        $items = (new Query())->select('id')->from('craft_item')->where(['code'=>array_merge($edibles,['world-carrot'])]);
        $db->createCommand()->update('craft_inventory',['item_quantity'=>0,'item_id'=>null,'slot'=>null],['storage_id'=>$backpack['id'],'item_id'=>$items])->execute();
        foreach (['world-shovel'=>1,'world-carrot-seed'=>2,'classic-water'=>4] as $code=>$quantity)
            $store->move($freshUser,(new Query())->from('craft_item')->where(['code'=>$code])->one($db),$quantity);
        $db->createCommand()->update('world_crop_revision',['grow_seconds'=>600,'water_window_seconds'=>180,'water_interval_seconds'=>300,'config_json'=>'{}'],
            ['status'=>'published'])->execute();
        $db->createCommand()->update('world_player_health',['hp'=>35],$key)->execute();
        $noKitchen = $db->beginTransaction();
        $beforeTest = Clock::$at;
        try {
            $db->createCommand()->update('world_node',['condition'=>0],['template_id'=>$fire->template_id])->execute();
            $db->createCommand()->update('persone',['credit'=>'0.0000'],['user_id'=>$freshUser])->execute();
            Clock::$at += 30;
            $blocked = $tick();
            Clock::$at += 30;
            $tick();
            economyCheck($blocked['phase']==='waiting_food' && (int)$alerts->count('*',$db)===1,
                'a missing cookfire and empty wallet report the food deadlock once');
            $db->createCommand()->update('persone',['credit'=>'20.0000'],['user_id'=>$freshUser])->execute();
            $canteen = (int)NpcCanteen::place($db)['id'];
            (require __DIR__."/fixtures/prepared-serving.php")($db);
            $walk = $presence->visit($freshUser,$canteen,$presence->current($freshUser)['revision'],false,true)['current'];
            Clock::$at = max(Clock::$at+30,($walk['journey']['arrives_at'] ?? 0)+1);
            $bought = $tick();
            economyCheck($bought['phase']==='buy_meal' && (float)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db)===12.0
                && WorldFood::state($db,$freshUser)['hp']>35, 'the hungry character buys and eats one canteen serving when cooking is unavailable');
        } finally { $noKitchen->rollBack(); Clock::$at=$beforeTest; }
        require __DIR__.'/automation-seed-stock.php';
        putenv('WORLD_GARDEN_MULCH_FIBRE=2');
        $actions = [];
        for ($i=0;$i<55;$i++) {
            Clock::$at += 30;
            $phase = $tick()['phase'];
            $actions[] = $phase;
            if ($phase==='sow') {
                Clock::$at++;
                $engine->discover();
                do {
                    $job = $queue->claim([CharacterAutomation::JOB]);
                    if (!$job || !$queue->perform($job,[$engine,'perform'])) throw new RuntimeException('Immediate watering job failed.');
                } while ((int)$job['owner_user_id'] !== $freshUser);
                $actions[] = $engine->view($freshUser)['phase'];
                economyCheck(end($actions)==='water','first watering runs as soon as it is due');
                require __DIR__.'/garden-mulch.php';
            }
            if ($phase==='harvest') require __DIR__.'/harvest-order.php';
            if ($phase==='eating') break;
            $travel = $presence->current($freshUser)['journey'] ?? null;
            if ($travel) Clock::$at = max(Clock::$at,$travel['arrives_at']-30);
        }
        economyCheck(count(array_keys($actions,'mulch')) === 1 && count(array_keys($actions,'water')) === 1,
            'the unattended grower replaces only the second watering with fibre');
        $steps = array_values(array_unique(array_intersect($actions,['dig','sow','water','harvest','fetch_harvest','cook','eating'])));
        economyCheck($steps===['dig','sow','water','harvest','fetch_harvest','cook','eating'] && $engine->view($freshUser)['until_at']===0,
            'unattended food chain without a dose: '.implode(', ',array_unique($actions)));
        economyCheck(WorldFood::state($db,$freshUser)['hp']>35 && UserActivity::timestamp((new Query())->select('latest_activity')->from('user')->where(['id'=>$freshUser])->scalar($db))===$start,
            'a real portion restores health without refreshing the logged-out player session');
    } finally {
        putenv($mulchSetting === false ? 'WORLD_GARDEN_MULCH_FIBRE' : 'WORLD_GARDEN_MULCH_FIBRE='.$mulchSetting);
        $app->user->setIdentity($previousIdentity); $survival->rollBack(); Clock::$at=$start;
    }
    $publicFacilities = $db->beginTransaction();
    try {
        $inn = new \common\modules\world\models\domain\PublicInn($db);
        $bed = Node::requireOne(['code'=>'npc-bot-garden-bed']);
        $innNode = (int)Node::requireOne(['code'=>'npc-bot-inn'])->id;
        $db->createCommand()->insert('world_night_policy',['world_id'=>$world,'version'=>1,'activated_at'=>$start-86410,
            'day_seconds'=>86400,'night_seconds'=>21600,'night_offset'=>0,'max_severity'=>3,'recovery_nights'=>2,
            'mild_efficiency_bps'=>8000,'severe_efficiency_bps'=>5000,'operation_id'=>$op])->execute();
        $db->createCommand()->update('persone',['credit'=>'20.0000'],['user_id'=>$freshUser])->execute();
        $actor = (int)(new Query())->select('id')->from('game_actor')->where(['user_id'=>$freshUser])->scalar($db);
        $db->createCommand()->update('world_housing_interval',['active_actor_id'=>null,'active_place_id'=>null,'ended_at'=>$start],['active_actor_id'=>$actor])->execute();
        $db->createCommand()->update('world_lodging_interval',['active_actor_id'=>null,'active_deployment_id'=>null,'ended_at'=>$start],['active_actor_id'=>$actor])->execute();
        $offer = $inn->offer($freshUser,$world);
        economyCheck($offer && $offer['free'] === 50 && $offer['available'],'public lodging offers 50 paid places');
        $sameNight = ['inn_id'=>$innNode,'policy_id'=>$offer['policy_id'],'sequence'=>$offer['sequence']];
        for ($i=1;$i<50;$i++) $db->createCommand()->insert('world_inn_stay',$sameNight+['bed'=>$i,'actor_id'=>10000+$i,'operation_id'=>$op,'price_cr'=>'1.0000','checked_in_at'=>$start])->execute();
        $presence = new \common\modules\world\models\domain\WorldPresence($db);
        $walk = $presence->visit($freshUser,$innNode,$presence->current($freshUser)['revision'],false,true)['current'];
        if (!empty($walk['journey'])) Clock::$at = $walk['journey']['arrives_at'];
        $inn->checkIn($freshUser,$innNode);
        $inn->checkIn($freshUser,$innNode);
        $after = $inn->offer($freshUser,$world);
        economyCheck($after['booked'] && $after['free']===0 && (float)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db)===19.0
            && $inn->coverage($actor,$offer['policy_id'],$offer['sequence'])['bed']===50,'the last bed protects the night and is charged exactly once');
        $outsider = $inn->offer((int)$bed->owner_user_id,$world);
        economyCheck(!$outsider['available'] && !$outsider['booked'],'the 51st guest cannot take an occupied bed');

        $checkInTime = Clock::$at;
        // A guest can afford the next bed, but not a meal. Hunger is not a daytime booking.
        $morning = $db->beginTransaction();
        try {
            $night = \common\modules\world\models\domain\NightCalendar::currentOrNext(
                (new \common\modules\world\models\domain\WorldNights($db,new WorldFlags($db,$app->getModule('world'))))->policy($world),Clock::$at);
            $sleep = $tick();
            economyCheck($sleep['phase']==='rest' && $presence->current($freshUser)['node_id']===$innNode
                && (float)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db)===19.0,
                'the worker respects a booked night and never repeats its payment');
            Clock::$at = $night['ended_at'] + 1;
            $manualPickup();
            $db->createCommand()->update('world_player_health',['hp'=>35],$key)->execute();
            $db->createCommand()->update('persone',['credit'=>'1.0000'],['user_id'=>$freshUser])->execute();
            $foodItems = (new Query())->select('id')->from('craft_item')->where(['code'=>array_column(WorldFood::state($db,$freshUser)['foods'],'code')]);
            $db->createCommand()->update('craft_inventory',['item_quantity'=>0,'item_id'=>null,'slot'=>null],['storage_id'=>$backpack['id'],'item_id'=>$foodItems])->execute();
            $manual = $db->beginTransaction();
            try {
                $db->createCommand()->update('user',['latest_activity'=>UserActivity::date(Clock::$at)],['id'=>$freshUser])->execute();
                economyCheck($tick()['phase']==='manual' && $presence->current($freshUser)['node_id']===$innNode,
                    'opening the game keeps the player in control at dawn');
            } finally { $manual->rollBack(); }

            $unavailable = $db->beginTransaction();
            try {
                $db->createCommand()->update('world_node',['condition'=>0],['id'=>$siteId])->execute();
                $tick();
                economyCheck($presence->current($freshUser)['node_id']===$innNode,
                    'an unavailable campsite is not a fallback destination');
            } finally { $unavailable->rollBack(); }

            $queue = new \common\modules\world\support\JobQueue($db);
            $pending = (new Query())->from('game_job')->where($owner);
            $engine->discover();
            $engine->discover();
            $pending->andWhere(['status'=>'pending']);
            economyCheck((int)$pending->count('*',$db)===1,'discovery after sleep queues a single decision');
            $due = (int)(clone $pending)->select('id')->scalar($db);
            $db->createCommand()->update('game_job',['available_at'=>1],['id'=>$due])->execute();
            $attempt = $queue->claim([CharacterAutomation::JOB]);
            $attempted = false;
            $failed = $queue->perform($attempt,static function ($payload,$job) use ($engine,$presence,$freshUser,&$attempted) {
                $engine->perform($payload,$job);
                $attempted = !empty($presence->current($freshUser)['journey']);
                throw new RuntimeException('Interrupted before commit');
            });
            $engine->discover();
            economyCheck(!$failed && $attempted && $presence->current($freshUser)['node_id']===$innNode
                && (int)$pending->count('*',$db)===1 && (int)$pending->select('available_at')->scalar($db)>time(),
                'a failed departure rolls back the walk and respects the retry delay');
            $db->createCommand()->update('game_job',['available_at'=>1],['id'=>$due])->execute();
            $retry = $queue->claim([CharacterAutomation::JOB]);
            $worker = new CharacterAutomation($db);
            economyCheck((int)$retry['id']===$due && !$queue->perform($attempt,[$worker,'perform']) && $queue->perform($retry,[$worker,'perform']),
                'the restarted worker commits one departure and rejects the expired lease');
            $afterSleep = $worker->view($freshUser);
            $exit = $presence->current($freshUser)['journey'];
            economyCheck($afterSleep['phase']==='waiting_food' && ($exit['target_node_id'] ?? null)===$siteId,
                'the next daytime tick leaves the inn for the owned campsite despite waiting for food: '.$afterSleep['phase']);
            Clock::$at = $exit['arrives_at'] + 31;
            $tick();
            $arrived = $presence->current($freshUser);
            Clock::$at += 31;
            $tick();
            economyCheck($arrived['node_id']===$siteId && $presence->current($freshUser)['revision']===$arrived['revision']
                && (float)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db)===1.0,
                'waiting in daylight does not restart a walk or pay for another bed');
        } finally { $morning->rollBack(); Clock::$at=$checkInTime; }

        $recovery = $db->beginTransaction();
        try {
            $nights = new \common\modules\world\models\domain\WorldNights($db, new WorldFlags($db, $app->getModule('world')));
            $night = \common\modules\world\models\domain\NightCalendar::bounds($nights->policy($world), $offer['sequence']);
            $membership = (int)(new Query())->select('id')->from('world_membership')->where($key)->scalar($db);
            $health = ['policy_id'=>$offer['policy_id'], 'membership_id'=>$membership, 'eligible_from'=>$night['started_at'],
                'grace_until'=>$night['started_at'], 'next_sequence'=>$offer['sequence'], 'severity'=>1, 'recovery_progress'=>1];
            $db->createCommand()->delete('actor_night_health', ['actor_id'=>$actor])->execute();
            $db->createCommand()->insert('actor_night_health', ['actor_id'=>$actor] + $health)->execute();
            Clock::$at = $night['ended_at'] + 10;
            $payload = ['policy_id'=>$offer['policy_id'], 'membership_id'=>$membership, 'cursor'=>$offer['sequence']];
            $nights->resolve($payload, ['owner_user_id'=>$freshUser]);
            $nights->resolve($payload, ['owner_user_id'=>$freshUser]);
            $journal = new \common\modules\world\models\domain\WorldActivity($db);
            $events = (new Query())->from('game_outbox')->where(['user_id'=>$freshUser, 'event_type'=>'world.character.activity',
                'created_at'=>$night['ended_at']])->all($db);
            foreach ($events as $event) $journal->consume(json_decode($event['payload_json'],true,512,JSON_THROW_ON_ERROR), $event);
            $news = array_values(array_filter($journal->history(0,'chronicle',null)['items'], static fn($e)=>($e['action'] ?? '')==='recovered'));
            economyCheck(count($news)===1 && $news[0]['actor']['id']===$freshUser && $news[0]['node_id']===$innNode
                && $news[0]['server_time']===$night['ended_at'], 'a protected night reports recovery once at the inn and at the actual end of the night');
        } finally { $recovery->rollBack(); Clock::$at = $checkInTime; }

        $garden = new \common\modules\world\models\domain\WorldCultivation($db,new WorldFlags($db,$app->getModule('world')),new \common\modules\world\models\domain\WorldAccessPolicy($freshUser));
        $db->createCommand()->update('world_bed',['dug_at'=>$start],['node_id'=>$bed->id])->execute();
        $crop = (int)(new Query())->select('id')->from('world_crop_revision')->where(['status'=>'published'])->max('id',$db);
        $store->move($freshUser,(new Query())->from('craft_item')->where(['code'=>'world-carrot-seed'])->one($db),2);
        $gardenBudget = (new \common\modules\world\modules\economy\models\domain\EconomyHierarchy($db))->accounts((int)$bed->parent_id)['budget'];
        $db->createCommand()->update('economy_account', ['amount'=>'100.0000','reserved'=>'0.0000'], ['id'=>$gardenBudget['id']])->execute();
        $offerCase = $db->beginTransaction();
        try {
            $employer = (int)$bed->owner_user_id;
            $gardenId = (int)$bed->parent_id;
            $db->createCommand()->update('world_node',['settings_json'=>'{}'],['id'=>[$gardenId,$bed->id]])->execute();
            $args = ['bed_id'=>(int)$bed->id,'crop_revision_id'=>$crop,'top_up'=>true];
            economyReject(fn()=>$garden->preview($freshUser,'sow',$args),'HIRED_WORK_CLOSED');
            $setOffer = static fn($enabled) => \common\modules\world\models\domain\HiredExtraction::configure(Node::requireOne($gardenId),$employer,$enabled,'0.8500');
            $setOffer(true);
            $garden->tend($freshUser,'sow',$args,CharacterAutomation::operation($db,$freshUser));
            $reserved = static fn() => (float)(new Query())->select('reserved')->from('economy_account')->where(['id'=>$gardenBudget['id']])->scalar($db);
            economyCheck($reserved()===0.85,'garden reserves only the offered harvest wage at sowing');
            $setOffer(false);
            $cropState = $garden->inspect($freshUser,(int)$bed->id);
            Clock::$at = $cropState['cycle']['ready_at'];
            $args = ['bed_id'=>(int)$bed->id];
            $quote = $garden->preview($freshUser,'harvest',$args);
            $keyOffer = bin2hex(random_bytes(16));
            $db->createCommand()->upsert('world_presence',['user_id'=>$freshUser,'node_id'=>$args['bed_id'],'seen_at'=>time(),'revision'=>1],['node_id'=>$args['bed_id']])->execute();
            $collect = static fn()=>$garden->execute($freshUser,'harvest',$args,$keyOffer,$quote['quote_id'],(array)$quote['expected_revisions']);
            $before = (float)(new Query())->from('persone')->where(['user_id'=>$freshUser])->select('credit')->scalar($db);
            $firstReceipt = $collect();
            $delta = (float)(new Query())->from('persone')->where(['user_id'=>$freshUser])->select('credit')->scalar($db) - $before;
            economyCheck($reserved()===0.0 && round($delta,4)===0.85 && $firstReceipt===$collect(),'accepted harvest settles once after closing hiring');
        } finally { $offerCase->rollBack(); Clock::$at = $checkInTime; }
        $garden->tend($freshUser,'sow',['bed_id'=>(int)$bed->id,'crop_revision_id'=>$crop,'top_up'=>true],CharacterAutomation::operation($db,$freshUser));
        $guest = $garden->inspect($freshUser,(int)$bed->id);
        economyCheck($guest['shared'] && !$guest['owner'] && $guest['cycle'] && $guest['writable'],'a visitor can tend a crop on the bot garden');
        $actorBot = (int)$bed->owner_user_id;
        if (!(new Query())->from('world_membership')->where(['user_id'=>$actorBot,'world_id'=>$world])->exists($db))
            $db->createCommand()->insert('world_membership',['user_id'=>$actorBot,'world_id'=>$world,'starter_site_id'=>Node::requireOne(['code'=>'npc-bot-north-site'])->id,'joined_at'=>$start,'grace_until'=>$start])->execute();
        economyCheck($garden->inspect($actorBot,(int)$bed->id)['occupied_by_other'],'the bot respects the visiting gardener’s crop');
        economyReject(fn()=>$garden->tend($actorBot,'cancel',['bed_id'=>(int)$bed->id],$op),'BED_OCCUPIED');
        $harvestCase = $db->beginTransaction();
        try {
            Clock::$at = $guest['cycle']['ready_at'];
            $mini = Node::requireOne(['code'=>'npc-bot-mini-'.$bed->parent_id]);
            $db->createCommand()->update('world_node', ['condition'=>0], ['id'=>$mini->id])->execute();
            $args = ['bed_id'=>(int)$bed->id];
            economyReject(fn()=>$garden->preview($freshUser,'harvest',$args), 'EMPLOYER_STORAGE_REQUIRED');
            $db->createCommand()->update('world_node', ['condition'=>$mini->max_condition], ['id'=>$mini->id])->execute();
            $quote = $garden->preview($freshUser,'harvest',$args);
            $terms = $quote['terms'];
            $storeId = (int)$terms['output']['storage_id'];
            $qty = (int)$terms['output']['quantity'];
            $itemId = (int)$terms['output']['item_id'];
            $amount = static fn($storage) => (int)(new Query())->from('craft_inventory')->where(['storage_id'=>$storage,'item_id'=>$itemId])->sum('item_quantity',$db);
            $pack = (new CanonicalInventory(new CraftStorage($db)))->backpack($freshUser);
            $beforeBag = $amount($pack['id']); $beforeStore = $amount($storeId);
            $wallet = static fn() => \common\modules\world\modules\economy\value\Money::parse((string)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db));
            $beforeWallet = $wallet();
            $harvestKey = bin2hex(random_bytes(16));
            $db->createCommand()->upsert('world_presence',['user_id'=>$freshUser,'node_id'=>$args['bed_id'],'seen_at'=>time(),'revision'=>1],['node_id'=>$args['bed_id']])->execute();
            $collect = static fn() => $garden->execute($freshUser,'harvest',$args,$harvestKey,$quote['quote_id'],(array)$quote['expected_revisions']);
            $receipt = $collect();
            economyCheck($receipt === $collect() && $amount($pack['id']) === $beforeBag && $amount($storeId) === $beforeStore + $qty
                && $wallet()->subtract($beforeWallet)->decimal() === $terms['harvest_reward_cr'], 'retry of hired harvest delivers once to employer storage and pays once');
            $lot = (new Query())->select(['i.id','i.user_id','l.price'])->from(['i'=>'craft_inventory'])->innerJoin(['l'=>'world_harvest_lot'],'l.inventory_id=i.id')
                ->where(['i.storage_id'=>$storeId,'l.operation_id'=>$receipt['operation_id']])->one($db);
            $retail = \common\modules\world\modules\economy\value\Money::parse((string)$lot['price'])->multiply($qty);
            economyCheck((int)$lot['user_id'] === $actorBot && $retail->ratioFloor(1,2)->decimal() === $terms['harvest_reward_cr'] && $terms['sale_node_id'] === (int)$mini->id,
                'the garden owns the immediately priced lot and two equal harvest wages buy the batch');
            $shop = new \common\modules\world\models\domain\GardenHarvest($db,$flags);
            $settings = json_decode($mini->settings_json,true);
            $db->createCommand()->update('world_node',['settings_json'=>json_encode(array_replace($settings,['allow_sales'=>false]))],['id'=>$mini->id])->execute();
            economyReject(fn()=>$shop->buy($freshUser,(int)$mini->id,(int)$lot['id'],1,CharacterAutomation::operation($db,$freshUser)), 'SALES_DISABLED');
            $db->createCommand()->update('world_node',['settings_json'=>$mini->settings_json],['id'=>$mini->id])->execute();
            $purchase=CharacterAutomation::operation($db,$freshUser);
            $shop->buy($freshUser,(int)$mini->id,(int)$lot['id'],1,$purchase);
            $read=static fn($who,$op)=>\common\modules\world\models\domain\HarvestPurchase::read($db,(int)$mini->root_id,$who,$op);
            $proof=$read($freshUser,$purchase);
            economyCheck($proof && $proof['roots']===1 && $proof['fresh'] && $proof['source_inventory']===(int)$lot['id']
                && $proof['source_node']===(int)$mini->id && $proof['destination']===(int)$pack['id']
                && $proof['paid_cr']===\common\modules\world\modules\economy\value\Money::parse((string)$lot['price'])->decimal()
                && $proof===$read($freshUser,$purchase),'paid root is backed by one sale, source harvest and buyer movement');
            economyCheck(!$read($actorBot,$purchase) && !$read($freshUser,$receipt['operation_id']),
                'seller and wage receipt cannot claim a purchase');
            economyCheck($amount($pack['id']) === $beforeBag + 1 && $amount($storeId) === $beforeStore + $qty - 1
                && $beforeWallet->add(\common\modules\world\modules\economy\value\Money::parse($terms['harvest_reward_cr']))->subtract($wallet())->decimal() === \common\modules\world\modules\economy\value\Money::parse((string)$lot['price'])->decimal(),
                'buying from the mini-store moves and charges the selected quantity');
        } finally { $harvestCase->rollBack(); }
        Clock::$at = $guest['cycle']['expires_at']+1;
        $farmOp = static fn()=>CharacterAutomation::operation($db,$actorBot,(int)$bed->id);
        $tend = static fn($action,$input=[])=>$garden->tend($actorBot,$action,['bed_id'=>(int)$bed->id,'top_up'=>true]+$input,$farmOp());
        $tend('cancel');
        economyCheck((float)(new Query())->select('reserved')->from('economy_account')->where(['id'=>$gardenBudget['id']])->scalar($db) === 0.0, 'clearing expired guest crops releases the harvest wage');
        $tend('dig');
        $tend('sow',['crop_revision_id'=>$crop]);
        $tend('water');
        $cycle = $garden->inspect($actorBot,(int)$bed->id)['cycle'];
        Clock::$at = $cycle['ready_at'];
        $tend('harvest');
        $storeNode = (int)Node::requireOne(['code'=>'npc-bot-mini-'.$bed->parent_id])->id;
        $market = new \common\modules\world\models\domain\GardenHarvest($db,new WorldFlags($db,$app->getModule('world')));
        $lot = (new Query())->select(['l.inventory_id','l.price','quantity'=>'i.item_quantity'])->from(['l'=>'world_harvest_lot'])
            ->innerJoin(['i'=>'craft_inventory'],'i.id=l.inventory_id')->innerJoin(['s'=>'craft_storage'],'s.id=i.storage_id')
            ->where(['s.node_id'=>$storeNode])->one($db);
        $market->buy($freshUser,$storeNode,$lot['inventory_id'],1,CharacterAutomation::operation($db,$freshUser,$storeNode));
        economyCheck((float)$lot['price']>0 && $lot['quantity']>0, 'a guest can buy actual produce from the bot harvest');
    } finally { $publicFacilities->rollBack(); Clock::$at=$start; }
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
    $manualPickup();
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
    require __DIR__.'/automation-vacancy-cases.php';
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
        \common\modules\world\models\domain\FurnishingPlacement::synchronize($db,[(int)$shelter->id],$op);
        $housing = new \common\modules\world\models\domain\WorldHousing($db,new WorldFlags($db,$app->getModule('world')));
        $input = ['node_id'=>(int)$shelter->id,'replace_current'=>true];
        $quote = $housing->preview($freshUser,$input,'lodge');
        $housing->execute($freshUser,bin2hex(random_bytes(16)),$input,$quote['quote_id'],(array)$quote['expected_revisions'],'lodge');
        economyCheck($housing->state($freshUser,(int)$shelter->id)['lodging']['protects_now'], 'the current owner can select an installed bed without a historical build receipt');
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
    $nutritionPhases = ['buy_meal','waiting_food','eating','food_travel','dig','sow','water','harvest','cook','make_seeds','fetch_harvest','crop_growing','food_recovery'];
    economyCheck(in_array($need['phase'],$nutritionPhases,true),'personal nutrition preempts an active repair: '.$need['phase']);
    Clock::$at = $start+14400;
    $renewed=$tick();
    economyCheck($renewed['doses']===0 && $renewed['until_at']===$start+28800 && in_array($renewed['phase'],array_merge($nutritionPhases,['lunch']),true),'next dose starts at expiry during lunch: '.$renewed['phase']);
    Clock::$at = $start+28800;
    $empty=$tick();
    economyCheck($empty['phase']!=='no_elixir' && $empty['until_at']===0 && !$empty['doses'],'normal activity continues after the last dose expires');
    AutomationElixir::move($db,$freshUser,1,$op);
    Clock::$at += 30; UserActivity::touch($db,$freshUser,Clock::$at);
    $manual=$tick();
    economyCheck($manual['phase']==='manual' && $manual['doses']===1,'activity in any session prevents automated spending and work');
    Clock::$at = $start + 86400;
    $manualPickup();
    AutomationElixir::move($db,$freshUser,-1,$op);
    $db->createCommand()->update('world_night_policy',['activated_at'=>Clock::$at+86400],['world_id'=>$world])->execute();
    $db->createCommand()->update('world_player_health',['hp'=>100],$key)->execute();
    $water=Node::requireOne(['code'=>'npc-bot-water']);
    $work=\common\modules\world\models\domain\WorldSources::start((int)$water->id,$freshUser,$op,'gather-water',null,null,true);
    $departure=$tick();
    economyCheck($departure['phase']==='travel','accepted employment in another city requires travel');
    Clock::$at = $travel->current($freshUser)['journey']['arrives_at'];
    $resumed=$tick();
    if ($resumed['phase']==='travel') {
        $last = $travel->current($freshUser)['journey'];
        economyCheck($last['target_node_id']===(int)$water->id && $last['arrives_at']>Clock::$at
            && $last['from']===(new \common\modules\world\models\domain\WorldWalk($db))->anchor((int)$water->parent_id),
            'disconnected canteen and water meet at the common campsite before resuming employment');
        Clock::$at = $last['arrives_at'];
        $resumed=$tick();
    }
    economyCheck(!$resumed['until_at'] && !$resumed['doses'], 'unboosted character starts extracting on arrival');
    economyCheck($resumed['phase']==='source' && $resumed['job_node']===(int)$water->id,'accepted hired extraction resumes ahead of another vacancy ('.$resumed['phase'].', job '.($resumed['job_node'] ?? 0).')');
    economyCheck(\common\modules\world\models\domain\AutomationWork::freePlaces($water,9010)===$rules['source_places']-1,'accepted batch and retained job occupy exactly one place');
    $balance=static fn()=>(string)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db);
    $prior=\common\modules\world\modules\economy\value\Money::parse($balance());
    $terms=json_decode($work['definition_json'],true);
    $duration=max(1,(int)$terms['work_seconds']);
    $stories = (new Query())->from('game_outbox')->where(['event_type'=>'world.character.activity','user_id'=>$freshUser]);
    $story = (clone $stories)->orderBy(['created_at'=>SORT_DESC])->one($db);
    $payload = json_decode($story['payload_json'],true,512,JSON_THROW_ON_ERROR);
    economyCheck($payload['action']==='source' && $payload['activity']['node_id']===(int)$water->id,'starting real work records its location in the outbox');
    $journal = new \common\modules\world\models\domain\WorldActivity($db);
    $journal->consume($payload,$story);
    $journal->consume($payload,$story);
    $public = $journal->history(0,'chronicle',null,null)['items'];
    $published = array_values(array_filter($public,static fn($entry)=>$entry['id']===$story['id'].':object'));
    economyCheck(count($published)===1 && $published[0]['actor']['id']===$freshUser && $published[0]['action']==='source',
        'guests see one named work start even if delivery is retried');
    $storyCount = (int)$stories->count('*',$db);
    $tick();
    economyCheck((int)$stories->count('*',$db)===$storyCount,'repeating the worker tick creates no additional story');
    $startOfWork = Clock::$at;
    $target = \common\modules\world\models\domain\HiredExtraction::target($water, $freshUser, $terms);
    $stock = static fn($code) => (int)(new Query())->from(['i'=>'craft_inventory'])
        ->innerJoin(['c'=>'craft_item'], 'c.id=i.item_id')->where(['i.storage_id'=>$target['id'], 'c.code'=>$code])
        ->sum('i.item_quantity', $db);
    $previousStock = array_map($stock, array_keys($terms['output']));
    $progress = static fn()=>(int)(new Query())->select('worked_seconds')->from('world_source_work')->where(['id'=>$work['id']])->scalar($db);
    foreach ([0 => 5, 12 => 7, 120 => 10] as $doseLeft => $expectedSeconds) {
        $trial = $db->beginTransaction();
        try {
            $db->createCommand()->update('world_automation',['until_at'=>$doseLeft ? $startOfWork + $doseLeft : 0],$key)->execute();
            $priorSeconds = $progress();
            Clock::$at = $startOfWork + 30;
            $tick(); $tick();
            economyCheck($progress() - $priorSeconds === $expectedSeconds, "same 30 seconds of extraction credit exactly $expectedSeconds seconds with $doseLeft seconds of elixir left");
        } finally { $trial->rollBack(); Clock::$at = $startOfWork; }
    }
    $recovered = false;
    for ($n=0; $n<=intdiv($duration,5)+1; $n++) {
        Clock::$at += 30;
        if ($duration - $progress() <= 5 && !$recovered) {
            // A worker disappears after claiming the tick that should deliver the batch.
            $queue = new \common\modules\world\support\JobQueue($db);
            $jobId = $queue->enqueue(CharacterAutomation::JOB, 'last-paid-tick', ['world'=>$world, 'user'=>$freshUser], $freshUser, 1);
            $lost = $queue->claim([CharacterAutomation::JOB]);
            economyCheck((int)$lost['id'] === $jobId, 'the old worker claims the last paid tick');
            $db->createCommand()->update('game_job', ['lease_until'=>1], ['id'=>$jobId])->execute();
            $queue = new \common\modules\world\support\JobQueue($db);
            $replacement = $queue->claim([CharacterAutomation::JOB]);
            economyCheck((int)$replacement['id'] === $jobId && !$queue->perform($lost, [$engine,'perform'])
                && $queue->perform($replacement, [$engine,'perform']) && !$queue->perform($replacement, [$engine,'perform']),
                'only the replacement worker can finish the expired paid job');
            $recovered = true;
        } else $tick();
        if ((new Query())->from('world_source_work')->where(['id'=>$work['id'],'status'=>'completed'])->exists($db)) break;
    }
    economyCheck($recovered, 'the lease recovery scenario ran on a real source batch');
    $automatic = (new Query())->from('world_source_work')->where(['id'=>$work['id']])->one($db);
    economyCheck(!empty(json_decode($automatic['definition_json'],true)['automatic_progress'])
        && !(new \common\services\referral\Invitations($db))->actions($freshUser)
            ->andWhere(['id'=>$automatic['operation_id']])->exists($db),
        'automatic extraction after worker recovery is not a manual referral action');
    $expected=$prior->add(\common\modules\world\modules\economy\value\Money::parse($terms['employment']['reward_cr']));
    economyCheck($expected->compare(\common\modules\world\modules\economy\value\Money::parse($balance()))===0,'offline source completion credits precisely the accepted wage');
    $completed = array_values(array_filter($engine->view($freshUser)['diary'],static fn($entry)=>$entry['kind']==='source_completed'));
    economyCheck($completed && $completed[0]['facts']['earned_cr']===$terms['employment']['reward_cr']
        && $completed[0]['facts']['items']===$terms['output'],'the private diary records the actual output and exact wage');
    $hire=(new Query())->select('hire_id')->from('world_automation')->where($key)->scalar($db);
    economyCheck($hire && $engine->view($freshUser)['job_node']===(int)$water->id,'employment survives completion of its batch');
    // Compare the actual offline completion with both independent records of the return.
    $tick();
    economyCheck((new Query())->from('world_player_day')->where($key + ['kind'=>'automatic', 'action'=>'source'])->exists($db)
        && !(new Query())->from('world_player_day')->where($key + ['kind'=>['visit','manual']])->exists($db),
        'the offline worker produces an automation signal without returning the player');
    $return = $db->beginTransaction();
    try {
        $periods = new \common\modules\world\models\domain\AbsencePeriods($db);
        $periods->returned($freshUser, $startOfWork - 301, Clock::$at);
        $report = new \common\modules\world\models\domain\AbsenceSummary($db);
        $page = $report->page($freshUser);
        $jobs = array_values(array_filter($page['items'], static fn($r) => $r['kind'] === 'source_completed'));
        economyCheck(count($jobs) === 1 && $jobs[0]['node_id'] === (int)$water->id
            && $jobs[0]['earned_cr'] === $terms['employment']['reward_cr']
            && $expected->decimal() === \common\modules\world\modules\economy\value\Money::parse($balance())->decimal(),
            'return after an offline job shows one settled wage, including a repeated tick');
        $delivered = array_column($jobs[0]['items'], 'quantity', 'code');
        foreach (array_keys($terms['output']) as $index=>$code) {
            economyCheck($delivered[$code] === $terms['output'][$code] && $stock($code) - $previousStock[$index] === $delivered[$code],
                "return report matches the employer storage increase for $code");
        }
        economyCheck($page['items'] === $report->page($freshUser, $page['period']['id'])['items'],
            'reopening the absence report reproduces the same delivery');
    } finally { $return->rollBack(); }
    require __DIR__.'/shift-cases.php';
    $other=9010;
    $db->createCommand()->insert('world_automation',['world_id'=>$world,'user_id'=>$other,'job_node'=>$water->id,'action_code'=>'gather-water',
        'hire_id'=>CharacterAutomation::log($db,$world,$other,'hired',(int)$water->id)])->execute();
    \common\modules\world\models\domain\AutomationWork::trim($water,1);
    economyCheck($engine->view($other)['job_node']===null && $engine->view($freshUser)['job_node']===(int)$water->id,'reducing capacity dismisses the latest arrival first');
    economyCheck(!array_filter(CharacterAutomation::EVENT_RULES) && count(CharacterAutomation::EVENT_RULES)===5,'reserved event types have no active instruction');
} finally { Clock::$at=null; $tx->rollBack(); }
echo "Character automation checks passed.\n";
