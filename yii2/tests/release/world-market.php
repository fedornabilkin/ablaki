<?php
require_once __DIR__ . '/fixtures/database.php';
/** All setup is confined to the disposable release fixture. */
if (($argv[1] ?? '') === 'market-worker') {
    $dsn = getenv('ABL_TEST_DSN');
    if ($dsn !== FIXTURE_POSTGRES) throw new RuntimeException('Isolated market database required.');
    define('YII_ENABLE_ERROR_HANDLER', false); $root = dirname(__DIR__, 2);
    require $root . '/vendor/autoload.php'; require $root . '/vendor/yiisoft/yii2/Yii.php'; require __DIR__ . '/worker-barrier.php';
    Yii::setAlias('@common', $root . '/common');
    $app = new yii\console\Application(['id' => 'market-race', 'basePath' => $root,
        'modules' => ['world' => ['class' => common\modules\world\Module::class, 'flags' => ['world_read' => true, 'world_write' => true, 'storage_v2' => true]]],
        'components' => ['db' => ['class' => yii\db\Connection::class, 'dsn' => $dsn, 'username' => 'ablakin_ci', 'password' => 'ci-only-password', 'charset' => 'utf8'], 'authManager' => ['class' => yii\rbac\DbManager::class]]]);
    $app->params['remote_db'] = $app->db; $app->setModule('user', ['class' => dektrium\user\Module::class]);
    $app->db->open(); workerReady(); $input = json_decode(base64_decode($argv[4], true), true, 32, JSON_THROW_ON_ERROR);
    try {
        common\modules\world\models\Command::run((int)$argv[2], $argv[3], 'world.market.trade', $input,
            static fn($op) => (new common\modules\world\models\domain\NpcMarket($app->db))->trade((int)$argv[2], $input, $op));
        echo 'ok';
    } catch (common\modules\world\support\GameError | yii\web\ConflictHttpException $error) { echo 'unavailable'; }
    exit;
}
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
$apiConfig = require dirname(__DIR__, 2) . '/api/config/main.php';
require __DIR__ . '/world-balance.php';
set_exception_handler(static function (Throwable $error): void { fwrite(STDERR, (string)$error . PHP_EOL); exit(1); });

use common\modules\world\models\Command;
use common\modules\world\models\domain\{EconomyRuntime, GardenHarvest, MarketPricing, MarketRestocking, NpcInfrastructure, NpcMaintenance, NpcMarket, WorldAccessPolicy, WorldActivity, WorldPresence, WorldQuery};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage, StorageAccessPolicy};
use common\modules\world\modules\economy\value\Money;
use yii\db\Query;

require_once $yiiRoot . '/console/world-migrations/m261106_190000_world_npc_market.php';
ob_start(); try { $migration = new m261106_190000_world_npc_market(['db' => $db]); $migration->up(); $migration->up(); } finally { ob_end_clean(); }
$db->schema->refresh();
$npc = new NpcInfrastructure($db); $policy = $npc->policy(); $city = (int)$policy['city_node_id'];
$service = new NpcMarket($db); $prices = MarketPricing::unit('4.0000', $candidate['market']);
economyCheck($prices['buy_cr'] === '5.0000' && $prices['sell_cr'] === '1.8000' && $prices['sell_burn_cr'] === '0.2000', 'exact spread includes city, owner, delivery and buyback burn');
$stone = (new Query())->from('craft_item')->where(['code' => 'classic-stone'])->one($db);
$warehouse = (new Query())->select('s.*')->from(['s' => 'craft_storage'])->innerJoin(['n' => 'world_node'], 'n.id=s.node_id')->where(['n.code' => 'npc-bot-warehouse', 's.kind' => 'stockpile'])->one($db);
$db->createCommand()->update('persone', ['credit' => '5000.0000'], ['user_id' => $npcUser])->execute();
$fixture = static function (callable $handler) use ($npcUser): array { return Command::run($npcUser, bin2hex(random_bytes(16)), 'fixture.market', [], $handler, true); };
$tx = $db->beginTransaction();
try {
    $openedAt = time();
    $fixture(static function ($op) use ($npc, $policy) {
        return $npc->ensureMarket($policy, $op);
    });
    $new = NpcMarket::at($city, true)->one($db);
    economyCheck($new && (int)$new['node_id'] !== $city && (int)$new['last_restock_at'] >= $openedAt, 'a new market starts the first delivery interval when its building opens');
} finally { $tx->rollBack(); }
// Start with an established city counter containing a real stack and an unexpired delivery timer.
$db->createCommand()->insert('craft_storage', ['identity_key' => 'npc-market:city:' . $city, 'node_id' => $city,
    'kind' => 'stockpile', 'owner_user_id' => $npcUser, 'capacity' => $candidate['market']['capacity']])->execute();
$oldStorage = (int)$db->getLastInsertID();
$lastDelivery = time();
$db->createCommand()->insert('world_npc_market', ['city_id' => $city, 'storage_id' => $oldStorage, 'bot_user_id' => $npcUser,
    'owner_user_id' => $npcUser, 'last_restock_at' => $lastDelivery])->execute();
$oldMarket = (int)$db->getLastInsertID();
$fixture(static function ($op) use ($db, $npcUser, $oldStorage, $stone) {
    $store = new CraftStorage($db); $store->operationId = $op; $inventory = new CanonicalInventory($store);
    $target = (new StorageAccessPolicy($db))->storage($npcUser, $oldStorage, true);
    $inventory->applyCraft($npcUser, $inventory->planCraft([], $target, [], [], $stone, 1), $target, [], $stone, 'fixture');
    return [];
});
$stockRows = (new Query())->from('craft_inventory')->where(['storage_id' => $oldStorage]);
$oldStock = $stockRows->all($db);
$npc->install(9001);
$npc->install(9001);
$placed = NpcMarket::at($city)->one($db);
$building = (int)$placed['node_id'];
economyCheck($building !== $city && (int)$placed['storage_id'] === $oldStorage && (int)$placed['id'] === $oldMarket
    && (int)$placed['last_restock_at'] === $lastDelivery && $oldStock === $stockRows->all($db), 'install relocates the existing stockpile without replacing the market, timer or stack');
$events = static fn(string $type) => (new Query())->from('game_outbox')->where(['event_type' => $type]);
economyCheck((int)$events('world.market.opened')->count('*', $db) === 1, 'repeated installation announces the market once');
$goodsBeforeDelivery = (int)(new Query())->from('craft_inventory')->where(['item_id' => $stone['id']])->sum('item_quantity', $db);
$stock = static fn($storage) => (int)(new Query())->from('craft_inventory')->where(['storage_id' => $storage, 'item_id' => $stone['id']])->sum('item_quantity', $db);
$mini = (int)$waterStorage['node_id'];
$miniSettings = json_decode((new Query())->select('settings_json')->from('world_node')->where(['id' => $mini])->scalar($db), true);
$originalSettings = $miniSettings;
unset($miniSettings['npc_role'], $miniSettings['allow_sales']);
$db->createCommand()->update('world_node', ['settings_json' => json_encode($miniSettings)], ['id' => $mini])->execute();
$beforeMarket = $stock($oldStorage);
$seedStone = static function (array $drops) use ($fixture, $db, $npcUser, $stone) {
    return $fixture(static function ($op) use ($db, $npcUser, $stone, $drops) {
        $store = new CraftStorage($db); $store->operationId = $op;
        $inventory = new CanonicalInventory($store);
        foreach ($drops as $storageId => $quantity) {
            $target = (new StorageAccessPolicy($db))->storage($npcUser, $storageId, true);
            $plan = $inventory->planCraft([], $target, [], [], $stone, $quantity);
            $inventory->applyCraft($npcUser, $plan, $target, [], $stone, 'fixture');
        }
        return [];
    });
};
$seedStone([$waterStorage['id'] => 2, $warehouse['id'] => 20]);
$shop = new GardenHarvest($db, $flags);
$shopState = $shop->state($freshUser, $mini);
$localStone = array_values(array_filter($shopState['items'], static fn($r) => $r['name'] === $stone['name']))[0];
$marketStone = array_values(array_filter($service->listing($city, $freshUser)['buy']['items'], static fn($r) => $r['item_id'] === (int)$stone['id']))[0];
// Use the stocked market fixture for both public route aliases and the local offer.
try {
    require __DIR__ . '/world-api-application.php';
    require_once __DIR__ . '/world-read-api-cases.php';
    $byCity = worldRead("markets/$city", 'fresh-member');
    $byNode = worldRead("markets/{$byCity->market->node_id}", 'fresh-member');
    $local = worldRead("nodes/$mini/harvest", 'fresh-member');
    $offer = array_column($byNode->buy->items, null, 'inventory_id')[$marketStone['inventory_id']];
    $lot = array_column($local->items, null, 'inventory_id')[$localStone['inventory_id']];
    economyCheck($byCity->buy->items == $byNode->buy->items && $byCity->market->city_id === $city
        && $offer->item_code === 'classic-stone' && $lot->item_code === $offer->item_code
        && $offer->name === $lot->name && $offer->icon === $lot->icon && $lot->price === $localStone['price']
        && $offer->prices->buy_cr === $marketStone['prices']['buy_cr'] && $local->destinations === [],
        'city and market links agree and the visitor sees the local offer without private destinations');
} finally {
    Yii::$app = $app;
}
economyCheck($shopState['npc_supply'] && $shopState['allow_sales'] && Money::parse($localStone['price'])->compare(Money::parse($marketStone['prices']['buy_cr'])) < 0,
    'an untagged bot mini-store offers a new stack immediately at the cheaper local price');
$buy = ['inventory_id' => $localStone['inventory_id'], 'quantity' => 1];
$quote = $shop->preview($freshUser, $mini, 'buy', $buy);
$shop->execute($freshUser, $mini, 'buy', $buy, bin2hex(random_bytes(16)), $quote['quote_id'], (array)$quote['expected_revisions']);
$db->createCommand()->update('world_npc_policy', ['last_refill_at' => 0], ['id' => $policy['id']])->execute();
$fixture(static function () use ($db, $policy, $npcUser) {
    (new NpcMaintenance($db))->perform(['world_id' => $policy['world_id']], ['owner_user_id' => $npcUser]);
    return [];
});
$guest = new \common\modules\world\models\domain\PublicAtlas($db);
$publicMap = $guest->page($building);
economyCheck(end($publicMap['path'])['map_kind'] === 'market', 'guest atlas recognises the public market even without a template');
$display = $guest->page($building, true);
$shown = array_column($display['items'], null, 'item_code')['classic-stone'];
economyCheck($shown['category'] === 'classic-stone' && $shown['quantity'] === $stock($oldStorage)
    && array_keys($shown) === ['category','item_code','name','quantity'] && array_keys($display) === ['items','categories'],
    'two stalls share actual stock without private IDs, purse, prices or backpack');
$mainStock = $stock($warehouse['id']);
economyCheck($stock($waterStorage['id']) === 1 && $mainStock >= 20 && $stock($oldStorage) === $beforeMarket,
    'a maintenance tick before departure keeps the unsold singleton on its mini-store shelf');
$db->createCommand()->update('world_npc_market', ['last_restock_at' => time() - $candidate['market']['refill_seconds']], ['id' => $oldMarket])->execute();
$restock = static fn() => $fixture(static function ($op) use ($db, $policy) {
    (new MarketRestocking($db))->replenish($policy, $op);
    return [];
});
$restock();
economyCheck($stock($waterStorage['id']) === 0 && $stock($warehouse['id']) === 0 && $stock($oldStorage) === $beforeMarket + $mainStock + 1,
    'the due trip takes only unsold stone from both the warehouse and the mini-store, including the last unit');
economyReject(static fn() => $shop->preview($freshUser, $mini, 'buy', $buy), 'HARVEST_UNAVAILABLE');
$restock();
economyCheck((int)$events('world.market.restocked')->count('*', $db) === 1, 'replaying the delivery in the same interval publishes a single shipment');
$db->createCommand()->update('world_node', ['settings_json' => json_encode($originalSettings)], ['id' => $mini])->execute();
economyCheck((int)(new Query())->from('craft_inventory')->where(['item_id' => $stone['id']])->sum('item_quantity', $db) === $goodsBeforeDelivery + 22,
    'buying locally and shipping the unsold stock conserves all fixture units');
$tx = $db->beginTransaction();
try {
    $maximum = $candidate['market']['stock_per_item'];
    $seedStone([$oldStorage => $maximum - $stock($oldStorage) - 1, $waterStorage['id'] => 3, $warehouse['id'] => 2]);
    $db->createCommand()->update('world_npc_market', ['last_restock_at' => 0], ['id' => $oldMarket])->execute();
    $restock();
    economyCheck($stock($oldStorage) === $maximum && $stock($waterStorage['id']) + $stock($warehouse['id']) === 4,
        'a nearly stocked market accepts one unit across both sources and leaves the other four on sale locally');
    $db->createCommand()->update('world_npc_market', ['last_restock_at' => 0], ['id' => $oldMarket])->execute();
    $restock();
    economyCheck((int)$events('world.market.restocked')->count('*', $db) === 2, 'a due trip with a fully stocked market creates no empty shipment event');
} finally { $tx->rollBack(); }
$newBuyer = static function (int $id) use ($db, $app, $testRole): void {
    $db->createCommand()->insert('user', ['id' => $id, 'username' => 'Market' . $id])->execute();
    $db->createCommand()->insert('persone', ['id' => $id, 'user_id' => $id, 'credit' => '250.0000', 'balance' => '0.0000'])->execute();
    $app->authManager->assign($testRole, $id);
    $db->transaction(static function () use ($db, $id) { (new CanonicalInventory(new CraftStorage($db)))->initialize($id); });
};
$newBuyer(35001); $newBuyer(35002);
require_once $yiiRoot . '/console/world-migrations/m261031_120000_world_presence.php';
require_once $yiiRoot . '/console/world-migrations/m261201_150000_world_travel.php';
(new m261031_120000_world_presence(['db' => $db]))->up();
(new m261201_150000_world_travel(['db' => $db]))->up();
$view = new WorldQuery($db, new WorldAccessPolicy(35001));
require_once __DIR__ . '/fixtures/world-tree.php';
require __DIR__ . '/navigation-batch.php';
$onMap = FixtureNavigationVisitor::rows($view->snapshot($city));
economyCheck(in_array($building, $onMap[$city]->childIds, true) && in_array('market', $onMap[$building]->extensions, true)
    && !in_array('market', $view->node($city)['extensions'], true), 'the market is a public child of the city with its own trade panel');
$marketSnapshot = static function (int $address) use ($service, $db): array {
    $before = time();
    $state = $service->listing($address, 35001);
    $after = time();
    $serverTime = $state['sell']['limits']['server_time'];
    economyCheck($before <= $serverTime && $serverTime <= $after, 'market quota reports the time of this read');
    $ends = array_map(static fn($now) => \common\modules\world\models\WorldTime::dayWindow($db, $now)['end'], [$before, $after]);
    economyCheck(in_array($state['buy']['limits']['resets_at'], $ends, true)
        && in_array($state['sell']['limits']['restores_at'], $ends, true), 'market limits use the current game day');
    unset($state['sell']['limits']['server_time'], $state['sell']['limits']['restores_at'], $state['buy']['limits']['resets_at']);
    return $state;
};
$state = $marketSnapshot($city);
economyCheck($marketSnapshot($building) === $state, 'both market addresses show the same stock from a distance');
$offer = array_values(array_filter($state['buy']['items'], static fn($r) => $r['item_id'] === (int)$stone['id']))[0];
economyCheck($offer['quantity'] >= 10, 'periodic delivery moves warehouse goods to real market slots');
$beforeStock = (int)(new Query())->from('craft_inventory')->where(['item_id' => $stone['id']])->sum('item_quantity', $db);
$market = (new Query())->from('world_npc_market')->where(['city_id' => $city])->one($db);
$snapshot = (new Query())->from('craft_inventory')->orderBy('id')->all($db); $beforeFunds = $npcTotal();
$service->listing($city, 35001);
$fixture(static function ($op) use ($db, $policy) { (new MarketRestocking($db))->replenish($policy, $op); return []; });
economyCheck($snapshot === (new Query())->from('craft_inventory')->orderBy('id')->all($db) && $beforeFunds === $npcTotal(), 'reads and repeated delivery in the same interval do not mint goods or money');
$input = ['city_id' => $city, 'direction' => 'buy', 'quantity' => 1, 'inventory_id' => $offer['inventory_id'], 'profile_version' => $state['market']['profile_version'], 'unit_price_cr' => $offer['prices']['buy_cr']];
$trade = static function (int $user, array $input, ?string $key = null) use ($service): array { return Command::run($user, $key ?? bin2hex(random_bytes(16)), 'world.market.trade', $input, static fn($op) => $service->trade($user, $input, $op)); };
$presence = new WorldPresence($db);
$nodeInput = array_replace($input, ['city_id' => $building]);
economyReject(static fn() => $trade(35001, $input), 'MARKET_VISIT_REQUIRED', ['node_id' => $building]);
foreach ([35001, 35002] as $buyer) {
    Command::run($buyer, bin2hex(random_bytes(16)), 'world.presence.visit', ['node_id' => $building],
        static fn($op) => $presence->visit($buyer, $building, 0, false, operation: $op));
    economyReject(static fn() => $trade($buyer, $nodeInput), 'MARKET_VISIT_REQUIRED');
    $db->createCommand()->update('world_presence', ['walk_arrives_at' => time()], ['user_id' => $buyer])->execute();
}
$input = $nodeInput;
$key = bin2hex(random_bytes(16)); $result = $trade(35001, $input, $key);
economyCheck($trade(35001, $input, $key) === $result, 'identical retry returns the same receipt');
economyCheck(Money::parse($beforeFunds)->subtract(Money::parse($npcTotal()))->decimal() === $offer['prices']['delivery_cr'], 'purchase burns delivery exactly once; goods, owner and city receipts conserve the rest');
economyCheck((int)(new Query())->from('craft_inventory')->where(['item_id' => $stone['id']])->sum('item_quantity', $db) === $beforeStock, 'purchase conserves physical inventory');
$state = $service->listing($city, 35001); $sell = $state['sell']['items'][0];
$sellInput = array_replace($input, ['direction' => 'sell', 'inventory_id' => $sell['inventory_id'], 'unit_price_cr' => $sell['prices']['sell_cr']]);
$beforeFunds = $npcTotal(); $result = $trade(35001, $sellInput);
economyCheck(Money::parse($beforeFunds)->subtract(Money::parse($npcTotal()))->decimal() === $sell['prices']['sell_burn_cr'], 'buyback burns only the disclosed fee, funded by the bot');
(static function ($db, $city, $building) {
    $lights = new \common\modules\world\models\domain\MapAttention($db);
    $sold = static fn($user, $now) => in_array('sold',
        array_column($lights->read($city, $user, $now), 'own', 'id')[$building] ?? [], true);
    $now = time();
    economyCheck($sold(35001, $now) && !$sold(35002, $now) && !$sold(35001, $now + 86401),
        'only the seller has a current market signal, which expires after a day');
    $tx = $db->beginTransaction();
    try {
        $db->createCommand()->update('world_node', ['visibility'=>'private'], ['id'=>$building])->execute();
        economyCheck(!$sold(35001, $now), 'a sale cannot reveal a hidden counter');
    } finally { $tx->rollBack(); }
})($db, $city, $building);
require_once $yiiRoot . '/console/world-migrations/m261130_120000_world_activity.php';
(new m261130_120000_world_activity(['db' => $db]))->up();
$journal = new WorldActivity($db);
foreach (['world.market.opened', 'world.market.restocked', 'world.market.bought', 'world.market.sold'] as $type) {
    $facts = $events($type)->all($db);
    $data = json_decode($facts[0]['payload_json'], true, 512, JSON_THROW_ON_ERROR);
    economyCheck(count($facts) === 1 && $data['activity']['node_id'] === $building && ($type === 'world.market.opened' || $data['items'][0]['quantity'] > 0),
        'only committed market operations create a fact at the building: ' . $type);
    $db->transaction(static fn() => $journal->consume($data, $facts[0]));
}
$history = $journal->history(35001, 'object', $building)['items'];
$types = array_column($history, null, 'type');
economyCheck(count($types) === 4 && $types['world.market.bought']['actor']['id'] === 35001
    && $types['world.market.sold']['items'][0]['code'] === $stone['code'], 'market history returns typed public facts with the actor and goods');
$cityHistory = array_column($journal->history(35001, 'object', $city)['items'], 'type');
economyCheck(in_array('world.market.restocked', $cityHistory, true) && !in_array('world.market.bought', $cityHistory, true),
    'the city lists supply opportunities while individual trades stay in the market feed');

$tx = $db->beginTransaction();
try {
    $full = new CraftStorage($db); $full->move(35002, $stone, 20 * (int)$stone['stack_size']);
    $before = $npcTotal(); economyReject(static fn() => $trade(35002, $input), 'MARKET_STORAGE_FULL');
    economyCheck($before === $npcTotal(), 'full backpack causes no payment or stock loss');
} finally { $tx->rollBack(); }
economyReject(static fn() => $trade(35002, array_replace($input, ['unit_price_cr' => '0.0000'])), 'MARKET_PRICE_CHANGED');
$tx = $db->beginTransaction();
try {
    $db->createCommand()->update('persone', ['credit' => '0.0000'], ['user_id' => 35002])->execute();
    $stockBefore = (new Query())->from('craft_inventory')->orderBy('id')->all($db); $moneyBefore = $npcTotal(); $failed = false;
    try { $trade(35002, $input); } catch (Throwable $error) { $failed = true; }
    economyCheck($failed && $stockBefore === (new Query())->from('craft_inventory')->orderBy('id')->all($db) && $moneyBefore === $npcTotal(), 'insufficient buyer funds roll back transferred inventory and every ledger line');
} finally { $tx->rollBack(); }

$tx = $db->beginTransaction();
try {
    $db->createCommand()->update('persone', ['credit' => $candidate['market']['bot_reserve_cr']], ['user_id' => $npcUser])->execute();
    $trade(35001, $input); $sell = ['inventory_id' => (int)(new Query())->select('id')->from('craft_inventory')->where(['user_id' => 35001, 'item_id' => $stone['id']])->andWhere(['>', 'item_quantity', 0])->scalar($db)];
    $db->createCommand()->update('persone', ['credit' => $candidate['market']['bot_reserve_cr']], ['user_id' => $npcUser])->execute();
    economyReject(static fn() => $trade(35001, array_replace($sellInput, ['inventory_id' => $sell['inventory_id']])), 'MARKET_FUNDS_LOW');
} finally { $tx->rollBack(); }
if ($db->driverName !== 'sqlite') {
    $db->createCommand()->update('craft_inventory', ['item_quantity' => 1], ['id' => $offer['inventory_id']])->execute();
    $before = $npcTotal(); $receipts = (int)(new Query())->from('world_market_trade')->count('*', $db); $children = [];
    foreach ([35001, 35002] as $user) {
        $command = [PHP_BINARY]; if (php_ini_loaded_file()) $command = array_merge($command, ['-c', php_ini_loaded_file()]);
        $command = array_merge($command, [__FILE__, 'market-worker', (string)$user, bin2hex(random_bytes(16)), base64_encode(json_encode($input, JSON_THROW_ON_ERROR))]);
        $pipes = []; $process = proc_open(implode(' ', array_map('escapeshellarg', $command)), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) throw new RuntimeException('Cannot start market worker'); $children[] = [$process, $pipes];
    }
    releaseWorkers($children); $results = [];
    foreach ($children as [$process, $pipes]) {
        $out = trim(stream_get_contents($pipes[1])); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0) throw new RuntimeException($out . $err); $results[] = $out;
    }
    economyCheck(count(array_filter($results, static fn($r) => $r === 'ok')) === 1 && (int)(new Query())->from('world_market_trade')->count('*', $db) === $receipts + 1, 'two simultaneous buyers: only one gets the last item and one receipt');
    economyCheck(Money::parse($before)->subtract(Money::parse($npcTotal()))->decimal() === $offer['prices']['delivery_cr'], 'race loser pays nothing; one delivery fee is burned');
}

$newBuyer(35003);
$beforeFunds = $npcTotal();
$depot = (int)$warehouse['node_id'];
$seedStone([$warehouse['id']=>2]);
$direct = $service->listing($depot, 35003);
$lot = array_column($direct['buy']['items'], null, 'item_code')['classic-stone'];
economyCheck($direct['market']['direct'] && in_array('depot_trade', $view->node($depot)['extensions'])
    && $lot['prices']['delivery_cr'] === '0.0000'
    && Money::parse($lot['prices']['buy_cr'])->add(Money::parse($offer['prices']['delivery_cr']))->decimal() === $offer['prices']['buy_cr']
    && $lot['prices']['sell_cr'] === $offer['prices']['sell_cr']
    && Money::parse($lot['prices']['buy_cr'])->compare(Money::parse($lot['prices']['sell_cr'])) > 0,
    'direct warehouse removes delivery only, no round-trip profit');
$order = array_replace($input, ['city_id'=>$depot, 'inventory_id'=>$lot['inventory_id'], 'stock_revision'=>$lot['revision'],
    'item_id'=>$lot['item_id'], 'unit_price_cr'=>$lot['prices']['buy_cr']]);
economyReject(static fn() => $trade(35003, $order), 'MARKET_VISIT_REQUIRED');
Command::run(35003, bin2hex(random_bytes(16)), 'world.presence.visit', ['node_id'=>$depot],
    static fn($op) => $presence->visit(35003, $depot, 0, false, operation: $op));
$db->createCommand()->update('world_presence', ['walk_arrives_at'=>time()], ['user_id'=>35003])->execute();
economyReject(static fn() => $trade(35003, array_replace($order, ['unit_price_cr'=>$offer['prices']['buy_cr']])), 'MARKET_PRICE_CHANGED');
$key = bin2hex(random_bytes(16));
$receipt = $trade(35003, $order, $key);
economyCheck($receipt === $trade(35003, $order, $key) && $stock($warehouse['id']) === 1 && $npcTotal() === $beforeFunds, 'direct pickup debits once with no delivery burn');
economyReject(static fn() => $trade(35003, $order), 'MARKET_STOCK_CHANGED');
$sell = array_column($service->listing($depot,35003)['sell']['items'],null,'item_code')['classic-stone'];
$trade(35003, array_replace($order, ['direction'=>'sell','inventory_id'=>$sell['inventory_id'], 'stock_revision'=>$sell['revision'],'unit_price_cr'=>$sell['prices']['sell_cr']]));
economyCheck($stock($warehouse['id']) === 2, 'buyback goes into the real warehouse');
$tx = $db->beginTransaction();
$db->createCommand()->update('world_node', ['settings_json'=>'{"allow_sales":false}'], ['id'=>$depot])->execute();
economyCheck(NpcMarket::depot($db,$depot) === null, 'disabled local sales revoke the deal');
$tx->rollBack();

// The automatic packet is a priced harvest lot, not a new raw material or a buyback offer.
$seed = (new Query())->from('craft_item')->where(['code'=>'world-carrot-seed'])->one($db);
$fixture(static function ($op) use ($db, $npcUser, $warehouse, $seed) {
    $store = new CraftStorage($db); $store->operationId = $op;
    $inventory = new CanonicalInventory($store);
    $target = (new StorageAccessPolicy($db))->storage($npcUser, (int)$warehouse['id'], true);
    $plan = $inventory->planCraft([], $target, [], [], $seed, 1);
    $inventory->applyCraft($npcUser, $plan, $target, [], $seed, 'fixture');
    return [];
});
$packets = static fn(int $node, string $side = 'buy') => array_values(array_filter(
    $service->listing($node, 35003)[$side]['items'], static fn($row) => $row['item_code'] === 'world-carrot-seed'));
economyCheck(!$packets($depot), 'an unpriced seed is not a posted packet');
$fixture(static function ($op) use ($db, $depot) {
    (new NpcMaintenance($db))->priceStorage($depot, $op);
    return [];
});
$posted = $packets($depot);
economyCheck(count($posted) === 1 && $posted[0]['quantity'] === 1 && !$packets($city)
    && $posted[0]['prices']['delivery_cr'] === '0.0000', 'one real seed packet at the depot only');
$packet = $posted[0];
$purchase = array_replace($order, ['inventory_id'=>$packet['inventory_id'], 'stock_revision'=>$packet['revision'],
    'item_id'=>$packet['item_id'], 'unit_price_cr'=>$packet['prices']['buy_cr']]);
$key = bin2hex(random_bytes(16));
$receipt = $trade(35003, $purchase, $key);
economyCheck($receipt === $trade(35003, $purchase, $key) && !$packets($depot) && !$packets($depot, 'sell'),
    'the depot settles one packet once and never buys back the purchased seed');
economyReject(static fn() => $trade(35003, $purchase), 'MARKET_STOCK_CHANGED');

echo "NPC market checks passed.\n";
