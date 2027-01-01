<?php
require __DIR__.'/world-bot-automation.php';

use common\modules\world\models\Node;
use common\modules\world\models\domain\{AutomationFood, AutomationWork, CharacterAutomation, EconomyRuntime, ExtractionStorage, NpcElixirSupply, NpcInfrastructure, NpcProductionStock, WorldFood, WorldPresence, WorldSources};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage, ProductionReservations};
use WorldInteractionFixture\Clock;
use yii\db\Query;

require_once $yiiRoot.'/console/world-migrations/m261106_190000_world_npc_market.php';
(new m261106_190000_world_npc_market(['db'=>$db]))->up();
$db->schema->refresh();
$tx = $db->beginTransaction();
try {
    Clock::$at = $start;
    $op = CharacterAutomation::operation($db,$bot);
    (new NpcElixirSupply($db))->enroll($policy,$start-600);
    $market = (new NpcInfrastructure($db))->ensureMarket($policy,$op);
    $counter = (new Query())->from('craft_storage')->where(['id'=>$market['storage_id']])->one($db);
    $water = Node::requireOne(['code'=>'npc-bot-water']);
    $bed = Node::requireOne(['code'=>'npc-bot-garden-bed']);
    $garden = (int)$bed->parent_id;
    $accounts = new \common\modules\world\modules\economy\models\domain\EconomyHierarchy($db);
    foreach ([(int)$water->id, $garden] as $node) {
        $budget = $accounts->accounts($node)['budget'];
        $db->createCommand()->update('economy_account',['amount'=>'100.0000'],['id'=>$budget['id']])->execute();
    }
    $waterStore = ExtractionStorage::local($water)[0];
    $gardenStore = ExtractionStorage::local(Node::requireOne($garden))[0];
    $warehouse = (new Query())->from('craft_storage')->where(['node_id'=>Node::requireOne(['code'=>'npc-bot-warehouse'])->id,'kind'=>'stockpile'])->one($db);
    $store = new CraftStorage($db);
    $store->operationId = $op;
    $inventory = new CanonicalInventory($store);
    $deposit = static function (array $storage,string $code,int $qty) use ($db,$bot,$inventory): int {
        $item = (new Query())->from('craft_item')->where(['code'=>$code])->one($db);
        $plan = $inventory->planCraft([], $storage, [], [], $item, $qty);
        economyCheck($plan['output_fits'], "fixture fits $qty $code");
        $inventory->applyCraft($bot,$plan,$storage,[],$item,'fixture');
        return (int)(new Query())->select('id')->from('craft_inventory')->where(['storage_id'=>$storage['id'],
            'slot'=>$plan['grant'][0]['position']])->scalar($db);
    };
    require __DIR__."/canteen-lots.php";
    $forecast = static fn()=>new NpcProductionStock($db,$policy);
    $waterTarget = static fn()=>$forecast()->target((int)$water->id,['classic-water'=>4]);
    $carrotTarget = static fn()=>$forecast()->target($garden,['world-carrot'=>6],true,true);
    $local = NpcInfrastructure::saleStorages()->select('s.id')->andWhere(['p.world_id'=>$world])->column($db);
    $itemIds = (new Query())->select('id')->from('craft_item')->where(['code'=>['classic-water','world-carrot']]);
    $db->createCommand()->update('craft_inventory',['item_quantity'=>0,'item_id'=>null,'slot'=>null],
        ['storage_id'=>array_merge($local,[$counter['id']]),'item_id'=>$itemIds])->execute();
    $marketTarget = EconomyRuntime::current($db)['raw_profile']['market']['stock_per_item'];
    $saleLot = $deposit($counter,'classic-water',$marketTarget);
    $deposit($counter,'world-carrot',$marketTarget);
    $deposit($warehouse,'classic-water',8);
    $miniLot = $deposit($waterStore,'classic-water',4);
    economyCheck($waterTarget()===(int)$waterStore['id'], 'local deficit selects the actual water mini-store');
    require __DIR__."/entry-work.php";
    $hired = WorldSources::start((int)$water->id,$freshUser,$op,'gather-water',null,null,true);
    economyCheck($waterTarget()===null, '8 in warehouse + 4 in mini-store + 4 incoming cover the local water reserve');
    $reservation = $db->beginTransaction();
    try {
        $db->createCommand()->insert('production_order', ['owner_user_id'=>$bot,
            'actor_id'=>(new Query())->select('id')->from('game_actor')->where(['user_id'=>$bot])->scalar($db),
            'node_id'=>$water->id,'recipe_id'=>(new Query())->from('craft_recipe')->min('id',$db),
            'output_storage_id'=>$waterStore['id'],'operation_id'=>$op,'quantity'=>1,'status'=>'working',
            'recipe_snapshot_json'=>'{}','terms_json'=>'{}','started_at'=>$start,'finish_at'=>$start+120])->execute();
        $order = (int)$db->getLastInsertID();
        $holds = new ProductionReservations($db);
        $holds->reserve(['id'=>$order,'owner_user_id'=>$bot], [$miniLot=>2], [], $op);
        economyCheck($waterTarget()===(int)$waterStore['id'], 'reserved units are unavailable for the local reserve');
        $holds->release($order);
        economyCheck($waterTarget()===null, 'releasing a reservation restores stock without moving items');
    } finally { $reservation->rollBack(); }
    economyCheck($forecast()->target((int)$water->id,['classic-water'=>4,'classic-coal'=>2])===null,
        'a mixed batch does not accumulate a surplus of one output while another is missing');
    $db->createCommand()->update('craft_inventory',['item_quantity'=>$marketTarget-4],['id'=>$saleLot])->execute();
    economyCheck($waterTarget()===(int)$waterStore['id'], 'a purchase at the market reopens production');
    $work = new AutomationWork($db);
    $state = ['world_id'=>$world,'job_node'=>(int)$water->id,'job_build'=>null,'action_code'=>'gather-water'];
    $own = $work->choose($bot,(int)$policy['site_node_id'],$state,$op,$forecast());
    $accepted = (new Query())->from('world_source_work')->where(['user_id'=>$bot,'node_id'=>$water->id])->one($db);
    economyCheck($own[0]==='source' && $accepted && (int)$accepted['target_storage_id']===(int)$waterStore['id']
        && $waterTarget()===null, 'autonomous production pins its destination and accounts for its promised output');
    $again = $work->choose($bot,(int)$policy['site_node_id'],$state,$op,$forecast());
    economyCheck($again===$own && $again[2]===(int)$accepted['id'], 'the stock cap preserves the accepted batch on retry');
    $external = $work->choose($freshUser,$siteId,$state,$op);
    economyCheck($external[2]===(int)$hired['id'], 'the player keeps the accepted paid order at the bot source');

    $carrotLot = $deposit($warehouse,'world-carrot',12);
    $harvestLots = (new \common\modules\world\models\domain\GardenHarvest($db,
        new \common\modules\world\models\domain\WorldFlags($db,\Yii::$app->getModule('world'))))->supplyLots($bot,['world-carrot'],false);
    economyCheck($forecast()->surplus('world-carrot',$harvestLots,1)===[],
        'a full market counter is not kitchen surplus above the twelve local roots');
    $travel = new WorldPresence($db);
    $approach = $travel->step($bot,(int)$bed->id,$travel->current($bot));
    Clock::$at = $approach['journey']['arrives_at'] ?? Clock::$at;
    $trip = $travel->visit($bot,(int)$bed->id,$travel->current($bot)['revision'],false,true)['current'];
    Clock::$at = $trip['journey']['arrives_at'] ?? Clock::$at;
    $foodTask = static fn()=>(new AutomationFood($db,$bot,CharacterAutomation::operation($db,$bot),$forecast()))
        ->plan((int)$policy['site_node_id'],WorldFood::state($db,$bot),false,true);
    economyCheck($carrotTarget()===null && $foodTask()===null, 'a stocked garden does not dig, buy seeds or sow');
    $workerPhase = static function () use ($db,$bot,$world,$start,$engine) {
        $trial = $db->beginTransaction();
        try {
            $db->createCommand()->update('world_node',['settings_json'=>'{}'],['id'=>$world])->execute();
            $db->createCommand()->update('world_night_policy',['activated_at'=>$start+86400],['world_id'=>$world])->execute();
            $db->createCommand()->update('user',['latest_activity'=>\common\services\user\UserActivity::date($start-1000)],['id'=>$bot])->execute();
            $engine->perform(['world'=>$world,'user'=>$bot],['owner_user_id'=>$bot]);
            return $engine->view($bot)['phase'];
        } finally { $trial->rollBack(); }
    };
    economyCheck($workerPhase()!=='dig', 'the ordinary worker skips a fully supplied garden on arrival');
    $db->createCommand()->update('craft_inventory',['item_quantity'=>6],['id'=>$carrotLot])->execute();
    economyCheck($workerPhase()==='dig', 'the same worker chooses gardening after stock drops');
    economyCheck($foodTask()[0]==='dig' && $foodTask()[0]==='sow', 'after consumption the bot prepares and plants its bed');
    $cycle = (new Query())->from('world_crop_cycle')->where(['bed_id'=>$bed->id,'closed_at'=>null])->one($db);
    $yield = (int)(new Query())->select('yield_quantity')->from('world_crop_revision')->where(['id'=>$cycle['crop_revision_id']])->scalar($db);
    $db->createCommand()->update('craft_inventory',['item_quantity'=>12-$yield],['id'=>$carrotLot])->execute();
    economyCheck($carrotTarget()===null, 'the standing crop counts toward stock before harvest');
    economyCheck($foodTask()[0]==='water', 'a covered target does not interrupt tending the planted crop');

    $slots = $db->beginTransaction();
    try {
        $db->createCommand()->update('craft_inventory',['item_quantity'=>1],['id'=>$carrotLot])->execute();
        $db->createCommand()->update('craft_storage',['capacity'=>2],['id'=>$gardenStore['id']])->execute();
        economyCheck($carrotTarget()===null, 'the incoming harvest takes its own lot and the last slot stays free');
        $db->createCommand()->update('craft_storage',['capacity'=>3],['id'=>$gardenStore['id']])->execute();
        economyCheck($carrotTarget()===(int)$gardenStore['id'], 'two separate harvest lots fit when a third slot is free');
    } finally { $slots->rollBack(); }
    Clock::$at = (int)$cycle['ready_at'];
    economyCheck($foodTask()[0]==='harvest' && (new Query())->from('world_harvest_result')->where(['cycle_id'=>$cycle['id']])->exists($db),
        'even at the stock target the bot finishes its existing crop and delivers the harvest');
    echo "NPC production stock checks passed.\n";
} finally { Clock::$at = null; $tx->rollBack(); }

require __DIR__.'/achievement-cases.php';
