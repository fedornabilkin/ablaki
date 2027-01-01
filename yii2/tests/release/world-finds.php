<?php
/** The two real database lanes provide published stock, NPCs and command/worker locks. */
require __DIR__ . '/world-character-automation.php';
require __DIR__.'/yard-walk-cases.php';
require __DIR__.'/walk-passage-cases.php';
require __DIR__.'/free-yard-cases.php';
require __DIR__ . '/work-care-cases.php';
require __DIR__ . '/tool-service-cases.php';
require __DIR__ . '/object-care-cases.php';

use common\modules\world\models\{Build, Command, Node};
use common\modules\world\models\domain\{WorldFinds, WorldGround, WorldPresence, WorldWalk};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage};
use common\modules\world\support\JobQueue;
use yii\db\Query;

$tx = $db->beginTransaction();
try {
    $q = static fn($table) => (new Query())->from($table);
    $node = static fn($code) => (int)Node::requireOne(['code' => $code])->id;
    $dump = $node('npc-public-dump');
    $city = $node('north-city');
    $camp = $node('npc-bot-north-site');
    $forest = $node('npc-bot-forest');
    $other = 9205;
    $db->createCommand()->insert('user', ['id' => $other, 'username' => 'SecondTraveler'])->execute();
    $db->createCommand()->insert('persone', ['id' => $other, 'user_id' => $other, 'credit' => '0.0000', 'balance' => '0.0000'])->execute();
    $app->authManager->assign($app->authManager->getPermission('world-closed-test'), $other);
    $finds = new WorldFinds($db);
    $presence = new WorldPresence($db);
    $store = new CraftStorage($db);
    $inventory = new CanonicalInventory($store);
    $ground = new WorldGround($db);
    $jobs = $q('game_job')->where(['type' => WorldFinds::JOB]);
    $db->createCommand()->delete('game_job', ['type' => WorldFinds::JOB])->execute();
    $rules = $q('world_find_policy')->one($db);
    economyCheck((int)$rules['find_percent'] === 5 && (int)$rules['loss_percent'] === 1 && (int)$rules['long_walk_seconds'] === 1800, 'default discovery and loss policy');
    $editor = new \common\modules\world\models\admin\WorldEmergencyEdit($db);
    $valid = $editor->prepare(9001, 'world_find_policy', ['id' => 1], ['find_percent' => 7], 'Проверка настройки');
    economyCheck((int)$valid['changes']['find_percent'] === 7, 'admin can preview a new find probability');
    economyReject(static fn() => $editor->prepare(9001, 'world_find_policy', ['id' => 1], ['find_percent' => 101], 'Проверка настройки'), 'INVALID_FIND_RULE');
    $policy = static fn($find, $loss) => $db->createCommand()->update('world_find_policy',
        ['find_percent' => $find, 'loss_percent' => $loss, 'long_walk_seconds' => 1], ['id' => 1])->execute();
    $arrive = static function ($user, $id) use ($db) {
        $at = (new WorldWalk($db))->anchor($id);
        $values = ['node_id' => $id, 'seen_at' => time(), 'revision' => 100, 'walk_world_id' => $at['world_id'],
            'walk_from_x_mm' => $at['x_mm'], 'walk_from_y_mm' => $at['y_mm'], 'walk_to_x_mm' => $at['x_mm'], 'walk_to_y_mm' => $at['y_mm'],
            'walk_started_at' => time()-2, 'walk_arrives_at' => time()-1, 'walk_speed_mm_s' => 1400];
        $db->createCommand()->upsert('world_presence', ['user_id' => $user] + $values, $values)->execute();
    };
    $policy(100, 0);
    $arrive($freshUser, $camp);
    $op = bin2hex(random_bytes(16));
    $walk = static fn() => Command::run($freshUser, $op, 'world.presence.visit', ['node_id' => $forest],
        static fn() => $presence->visit($freshUser, $forest, 100, false));
    $ticket = $walk();
    economyCheck($ticket === $walk(), 'duplicate travel command reuses the same journey');
    $lookup = static fn($rev) => (clone $jobs)->andWhere(['business_key' => 'walk:' . $freshUser . ':' . $rev])->one($db);
    $job = $lookup(101);
    $fact = json_decode($job['payload_json'], true);
    economyCheck(in_array($fact['code'], ['classic-water','classic-herb','classic-log'], true) && (int)$job['available_at'] === $ticket['current']['journey']['arrives_at'], 'camp roll waits for arrival and uses only camp resources');
    $presence->visit($freshUser, $forest, 101, true);
    economyCheck($lookup(101) === $job, 'heartbeat never rerolls the result');
    $queue = new JobQueue($db);
    $db->createCommand()->update('game_job', ['available_at' => time()-1], ['id' => $job['id']])->execute();
    $cancelledClaim = $queue->claim([WorldFinds::JOB]);
    $presence->visit($freshUser, $dump, 101, false);
    economyCheck(!$queue->perform($cancelledClaim, [$finds, 'perform']), 'a cancelled destination cannot be delivered by an earlier worker');
    economyCheck($lookup(101)['status'] === 'done' && !$lookup(102), 'changing destination in transit cancels the undelivered find');
    $arrive($freshUser, $city);
    $db->createCommand()->update('world_presence', ['revision' => 200], ['user_id' => $freshUser])->execute();
    $presence->visit($freshUser, $dump, 200, false);
    $job = $lookup(201);
    economyCheck(in_array(json_decode($job['payload_json'], true)['code'], ['classic-plank','classic-rope','classic-bottle'], true), 'city trip uses the crafting pool');
    $db->createCommand()->update('game_job', ['available_at' => time()-1], ['id' => $job['id']])->execute();
    $expired = $queue->claim([WorldFinds::JOB]);
    $db->createCommand()->update('game_job', ['lease_until' => time()-1], ['id' => $expired['id']])->execute();
    $claim = (new JobQueue($db))->claim([WorldFinds::JOB]);
    economyCheck($claim['id'] === $expired['id'] && !$queue->perform($expired, [$finds, 'perform']), 'restart fences the old worker');
    checkFindDelivery($db, $claim, $dump, (new WorldWalk($db))->anchor($dump), 'world.item.found');
    $arrive($freshUser, $city);
    $db->createCommand()->update('world_presence', ['revision' => 210], ['user_id' => $freshUser])->execute();
    $presence->visit($freshUser, $node('south-city'), 210, false);
    economyCheck(!$lookup(211), 'even 100% chance produces no new items between cities');
    $policy(0, 0);
    $arrive($freshUser, $dump);
    $db->createCommand()->update('world_presence', ['revision' => 300], ['user_id' => $freshUser])->execute();
    $presence->visit($freshUser, $city, 300, false);
    economyCheck(!$lookup(301), 'zero chance creates no new reward');

    $arrive($freshUser, $dump);
    $arrive($other, $city);
    $axe = $q('craft_item')->where(['code' => 'classic-pickaxe'])->one($db);
    $inventory->change($freshUser, $axe, 1);
    $pack = $ground->pack($freshUser);
    $tool = $q('craft_inventory')->where(['item_id' => $axe['id'], 'storage_id' => $pack['id']])->andWhere(['>', 'item_quantity', 0])->one($db);
    $unit = $q('craft_equipment_instance')->where(['inventory_id' => $tool['id'], 'status' => 'active'])->orderBy('id')->one($db);
    $db->createCommand()->update('craft_equipment_instance', ['durability' => 37], ['id' => $unit['id']])->execute();
    $act = static fn($user, $key, $id, $rev, $drop, $node) => Command::run($user, $key, $drop ? 'world.ground.drop' : 'world.ground.pick',
        ['node_id' => $node, 'inventory_id' => $id, 'revision' => $rev, 'quantity' => 1],
        static fn($op) => (new WorldGround($db, $op))->interact($user, $node, $id, $rev, 1, $drop));
    $trial = $db->beginTransaction();
    try {
        $arrive($freshUser, $camp);
        $current = $ground->here($freshUser);
        $place = array_intersect_key($current, array_flip(['position','presence_revision']));
        $leave = static fn() => $ground->interact($freshUser,$camp,$tool['id'],$tool['revision'],1,true,$place);
        $db->createCommand()->update('world_presence', ['revision'=>101], ['user_id'=>$freshUser])->execute();
        economyReject($leave, 'GROUND_MOVED');
        $arrive($freshUser,$camp);
        $watch = static fn() => $ground->watch($freshUser, $camp, 0);
        $empty = $watch();
        economyCheck(array_keys($empty) === ['version','marker'], 'ground bridge reads only an internal revision and scoped digest');
        $leave();
        $visible = $watch();
        economyCheck($visible['version'] > $empty['version'] && $visible['marker'] !== $empty['marker'],
            'discard invalidates the authorized page');
        $dropped = $q('world_ground_item')->where(['node_id'=>$camp,'voluntary'=>1])->one($db);
        economyCheck($dropped && (int)$dropped['x_mm'] === $place['position']['x_mm'], 'only explicit confirmed discard has intent at actual position');
        $arrive($other, $camp);
        $pile = $ground->state($other, $camp)['items'][0];
        economyCheck($visible === $ground->watch($other, $camp, 0), 'co-located players see the same marker regardless of backpack');
        $db->createCommand()->update('world_presence',['walk_to_x_mm'=>$place['position']['x_mm']+10000],['user_id'=>$other])->execute();
        economyReject(static fn() => $ground->interact($other,$camp,$pile['id'],$pile['revision'],1,false), 'GROUND_CHANGED');
        $arrive($other,$camp);
        $ground->interact($other,$camp,$pile['id'],$pile['revision'],1,false);
        economyCheck($watch()['version'] > $visible['version'] && $watch()['marker'] === $empty['marker'],
            'last pickup changes the revision even when the page is empty again');
        $wear = $q('craft_equipment_instance')->where(['id'=>$unit['id']])->one($db);
        economyCheck($wear['durability'] == 37 && $wear['inventory_id'] != $tool['id'], 'discard and pickup preserve the exact worn instance');
    } finally { $trial->rollBack(); }
    $cityTrial = $db->beginTransaction();
    $trialGround = new WorldGround($db);
    try {
        $arrive($freshUser, $camp);
        $arrive($other, $city);
        $wood = $q('craft_item')->where(['code'=>'classic-log'])->one($db);
        $inventory->change($freshUser,$wood,6);
        $source = $q('craft_inventory')->where(['storage_id'=>$pack['id'],'item_id'=>$wood['id']])->orderBy(['item_quantity'=>SORT_DESC])->one($db);
        $context = $trialGround->here($freshUser);
        $location = array_intersect_key($context, array_flip(['position','presence_revision']));
        $trialGround->interact($freshUser,$camp,$source['id'],$source['revision'],3,true,$location);
        $old = $q('craft_inventory')->where(['id'=>$source['id']])->one($db);
        economyCheck($old['item_quantity'] === $source['item_quantity']-3, 'partial discard removes exactly the chosen quantity');
        $beforeLoss = $watch();
        $trialGround->drop($freshUser,$camp,$location['position'],$old,$wood,1);
        $afterLoss = $watch();
        $trialGround->leaveFind($freshUser,$camp,$location['position'],$wood);
        $afterFind = $watch();
        economyCheck($beforeLoss['version'] < $afterLoss['version'] && $afterLoss['version'] < $afterFind['version']
            && count(array_unique(array_column([$beforeLoss,$afterLoss,$afterFind], 'marker'))) === 3,
            'random loss and find independently invalidate the ground without changing their intent');
        $onGround = static fn($where) => $q('world_ground_item')->where($where)->orderBy('inventory_id')->all($db);
        $untouched = $onGround(['node_id'=>$camp,'voluntary'=>null]);
        $next = static function (bool $priority=true) use ($db,$other,$camp) {
            $op = \common\modules\world\models\domain\CharacterAutomation::operation($db,$other);
            return (new \common\modules\world\models\domain\GroundCleanup($db))->step($other,$camp,$op,$priority,0);
        };
        $finish = static function ($id) use ($db,$presence,$other) {
            economyCheck($presence->current($other)['journey']['target_node_id'] === $id
                && !(new Query())->from('world_presence')->select('seen_at')->where(['user_id'=>$other])->scalar($db),
                'actual offline walk targets the expected node without faking a player visit');
            $db->createCommand()->update('world_presence',['walk_arrives_at'=>time()],['user_id'=>$other])->execute();
        };
        economyCheck(!$next(false) && $next()[0] === 'travel', 'bot gets first refusal, other cleaners defer');
        $finish($camp);
        $lostRace = $db->beginTransaction();
        try {
            $lot = $trialGround->state($freshUser,$camp)['items'][0];
            $trialGround->interact($freshUser,$camp,$lot['id'],$lot['revision'],1,false);
            economyCheck($watch()['version'] > $afterFind['version'] && $watch()['marker'] !== $afterFind['marker'],
                'partial pickup advances the revision and changes the visible count');
            $lot = $trialGround->state($freshUser,$camp)['items'][0];
            $trialGround->interact($freshUser,$camp,$lot['id'],$lot['revision'],2,false);
            economyCheck(!$next() && !$q('world_cleanup')->where(['user_id'=>$other])->exists($db),
                'a human beats the cleaner to the claim without any second pickup');
        } finally { $lostRace->rollBack(); }
        economyCheck($watch() === $afterFind, 'rollback restores storage and the exact visible page');
        economyCheck($next()[0] === 'cleanup_collected' && $next()[0] === 'travel', 'fresh worker instances resume carrying the same three units');
        economyCheck($watch()['version'] > $afterFind['version'], 'autonomous pickup advances the same ground revision');
        $finish($dump);
        economyCheck($next()[0] === 'cleanup_delivered' && !$next(), 'delivery is complete and cannot feed back into cleanup');
        $delivered = $trialGround->state($other,$dump)['items'];
        economyCheck(count($delivered) === 1 && $delivered[0]['quantity'] === 3 && count($untouched) === 2
            && $untouched === $onGround(['node_id'=>$camp]), 'only deliberate discard reached the dump, loss and find unchanged');
    } finally { $cityTrial->rollBack(); }
    $drop = bin2hex(random_bytes(16));
    economyCheck($act($freshUser,$drop,$tool['id'],$tool['revision'],true,$dump) === $act($freshUser,$drop,$tool['id'],$tool['revision'],true,$dump), 'discard is an idempotent transfer');
    $pile = $ground->state($freshUser, $dump)['items'][0];
    $anchor = (new WorldWalk($db))->anchor($dump);
    economyCheck((int)$pile['x_mm'] === $anchor['x_mm'] && (int)$pile['y_mm'] === $anchor['y_mm'], 'ground item stores world coordinates');
    economyReject(static fn() => $act($other,bin2hex(random_bytes(16)),$pile['id'],$pile['revision'],false,$dump), 'TRAVEL_REQUIRED');
    economyReject(static fn() => $act($other,bin2hex(random_bytes(16)),$pile['id'],$pile['revision'],true,$city), 'DUMP_REQUIRED');
    $arrive($other, $dump);
    $pick = bin2hex(random_bytes(16));
    economyCheck($act($other,$pick,$pile['id'],$pile['revision'],false,$dump) === $act($other,$pick,$pile['id'],$pile['revision'],false,$dump), 'another player can pick once');
    $moved = $q('craft_equipment_instance')->where(['id' => $unit['id']])->one($db);
    economyCheck((int)$moved['durability'] === 37 && (int)$q('craft_inventory')->where(['id' => $moved['inventory_id']])->select('user_id')->scalar($db) === $other, 'tool keeps its identity and wear across owners');
    economyCheck(!$ground->state($other,$dump)['items'] && (int)$q('game_outbox')->where(['event_type' => 'world.dump.scavenged'])->count('*',$db) === 1, 'successful scavenging produces one local chronicle fact');
    economyReject(static fn() => $act($freshUser,bin2hex(random_bytes(16)),$pile['id'],$pile['revision'],false,$dump), 'GROUND_CHANGED');

    $chestTest = $db->beginTransaction();
    try {
        $chest = $q('craft_item')->where(['code' => 'classic-chest'])->one($db);
        $inventory->change($freshUser, $chest, 1);
        $slot = $q('craft_inventory')->where(['storage_id' => $pack['id'], 'item_id' => $chest['id']])->andWhere(['>', 'item_quantity', 0])->orderBy(['id' => SORT_DESC])->one($db);
        $inside = $inventory->innerChest($freshUser, (int)$slot['id']);
        $log = $q('craft_item')->where(['code' => 'classic-log'])->one($db);
        $inventory->change($freshUser, $log, 1);
        $logs = $q('craft_inventory')->where(['storage_id' => $pack['id'], 'item_id' => $log['id']])->andWhere(['>', 'item_quantity', 0])->one($db);
        $put = $inventory->transfer($freshUser, (int)$logs['id'], (int)$inside['id'], 1, 1);
        economyCheck(!in_array((int)$slot['id'], array_column($ground->state($freshUser, $dump)['backpack'], 'id'), true), 'a chest containing goods cannot be discarded');
        $inventory->transfer($freshUser, $put['inventory_id'], (int)$pack['id'], (int)$logs['slot'], 1);
        $available = array_column($ground->state($freshUser, $dump)['backpack'], null, 'id');
        $act($freshUser,bin2hex(random_bytes(16)),$slot['id'],$available[$slot['id']]['revision'],true,$dump);
        $emptyChest = $ground->state($other,$dump)['items'][0];
        $act($other,bin2hex(random_bytes(16)),$emptyChest['id'],$emptyChest['revision'],false,$dump);
        economyCheck((int)$inventory->innerChest($other, (int)$slot['id'])['id'] === (int)$inside['id'], 'an empty chest transfers its original internal storage');
    } finally { $chestTest->rollBack(); }
    $policy(0, 100);
    $log = $q('craft_item')->where(['code'=>'classic-log'])->one($db);
    $pack = $ground->pack($other);
    $taken = array_column($inventory->rows((int)$pack['id']), null, 'slot');
    for ($slot=1; $slot <= $pack['capacity']; $slot++) if (!isset($taken[$slot])) {
        $db->createCommand()->insert('craft_inventory', ['user_id'=>$other, 'storage_id'=>$pack['id'], 'slot'=>$slot, 'item_id'=>$log['id'], 'item_quantity'=>1])->execute();
    }
    $fullBag = $db->beginTransaction();
    try {
        $db->createCommand()->update('craft_inventory', ['item_quantity' => $log['stack_size']], ['storage_id' => $pack['id'], 'item_id' => $log['id']])->execute();
        $position = (new WorldWalk($db))->anchor($camp);
        $queue->enqueue(WorldFinds::JOB, 'fixture:full', ['node_id' => $camp, 'position' => $position,
            'occurred_at' => time(), 'code' => 'classic-log', 'loss' => null], $other);
        checkFindDelivery($db, $queue->claim([WorldFinds::JOB]), $camp, $position, 'world.item.left');
    } finally { $fullBag->rollBack(); }
    $presence->visit($other, $node('south-city'),100,false);
    $job = (clone $jobs)->andWhere(['owner_user_id'=>$other, 'status'=>'pending'])->one($db);
    $data = json_decode($job['payload_json'],true);
    economyCheck($data['loss'] && !$data['code'], 'long trip with a full backpack selects a real stack for loss');
    $lost = $q('world_activity')->where(['user_id' => $other, 'event_type' => 'world.item.lost', 'scope' => 'personal']);
    $lastLoss = (int)$lost->count('*', $db);
    $destination = $q('world_ground_item')->where(['node_id' => $data['node_id'], 'voluntary' => null] + $data['position']);
    $source = $q('craft_inventory')->where($data['loss'])->one($db);
    $selected = $q('craft_item')->where(['id' => $source['item_id']])->one($db);
    $contents = static fn() => $q('craft_inventory')->where(['storage_id' => $pack['id']])->orderBy('id')->all($db);
    $db->createCommand()->update('game_job', ['available_at' => time()-1], ['id' => $job['id']])->execute();
    $spent = $db->beginTransaction();
    try {
        $inventory->change($other, $selected, -1, (int)$source['id']);
        $inventory->change($other, $selected, 1);
        $replacement = $contents();
        economyCheck(!$q('craft_inventory')->where($data['loss'])->exists($db)
            && $queue->perform($queue->claim([WorldFinds::JOB]), [$finds, 'perform'])
            && $contents() === $replacement && !$destination->exists($db) && (int)$lost->count('*', $db) === $lastLoss,
            'spent stack cannot take a replacement item or generate a false loss');
    } finally { $spent->rollBack(); }
    $quantity = static fn() => (int)$q('craft_inventory')->where(['storage_id' => $pack['id'],
        'item_id' => $selected['id']])->sum('item_quantity', $db);
    $beforeLoss = $quantity();
    $claim = $queue->claim([WorldFinds::JOB]);
    economyCheck($queue->perform($claim, [$finds, 'perform']) && !$queue->perform($claim, [$finds, 'perform']),
        'loss job settles once');
    $dropped = $q('craft_inventory')->where(['id' => (clone $destination)->select('inventory_id')])->all($db);
    $event = json_decode((clone $lost)->orderBy(['id' => SORT_DESC])->select('payload_json')->scalar($db), true);
    economyCheck($quantity() === $beforeLoss - 1 && count($dropped) === 1 && (int)$dropped[0]['item_quantity'] === 1
        && $dropped[0]['item_id'] === $source['item_id'] && (int)$lost->count('*', $db) === $lastLoss + 1
        && $event['node_id'] === $data['node_id'] && $event['items'][0]['code'] === $selected['code']
        && $event['items'][0]['quantity'] === 1, 'one loss at the destination with exact item and private event');
    $arrive($freshUser,$data['node_id']);
    $pile = $ground->state($freshUser,$data['node_id'])['items'][0];
    $act($freshUser,bin2hex(random_bytes(16)),$pile['id'],$pile['revision'],false,$data['node_id']);
    economyCheck(!$ground->state($freshUser,$data['node_id'])['items'], 'a different traveler recovers the lost item');

    $policy(100, 0);
    $build = Build::find()->where(['id' => $q('world_build_work')->select('build_id')->where(['>', 'seconds', 0])])->one();
    $finds->construction($build);
    economyCheck((int)(clone $jobs)->andWhere(['like','business_key','build:' . $build->id . ':%',false])->count('*',$db) ===
        (int)$build->getWork()->andWhere(['>', 'seconds',0])->select('user_id')->distinct()->count('*',$db), 'each credited builder gets one construction roll');
} finally { $tx->rollBack(); }
echo "World ground and discovery checks passed.\n";
