<?php
namespace common\modules\world\models\domain {
    function time() { return \EconomyRaceClock::$at ?? \time(); }
}
namespace {
use common\modules\world\models\Command;
use common\modules\world\models\domain\EconomyQuota;
use common\modules\world\models\domain\WorldFood;
use yii\db\Query;
use common\modules\world\models\domain\{GardenHarvest, WorldFlags};
use common\modules\world\modules\craft\models\domain\{CraftStorage, CanonicalInventory, StorageAccessPolicy};
use common\modules\world\modules\economy\value\Money;

require_once __DIR__ . '/fixtures/database.php';
final class EconomyRaceClock { public static $at; }
// Strictly disposable loopback databases; worker mode never installs or resets schema.
$raceDsn = getenv('ABL_TEST_DSN');
if ($raceDsn !== FIXTURE_POSTGRES) {
    throw new RuntimeException('Economy races require the dedicated loopback ablakin_ci database.');
}
if (($argv[1] ?? '') === 'economy-worker') {
    define('YII_ENABLE_ERROR_HANDLER', false);
    $root = dirname(__DIR__, 2);
    require $root . '/vendor/autoload.php'; require $root . '/vendor/yiisoft/yii2/Yii.php';
    require __DIR__ . '/worker-barrier.php';
    Yii::setAlias('@common', $root . '/common');
    error_reporting(E_ALL & ~E_DEPRECATED);
    $app = new yii\console\Application(['id' => 'economy-race-worker', 'basePath' => $root,
        'modules' => ['world' => ['class' => common\modules\world\Module::class, 'flags' => ['world_read' => true, 'world_write' => true, 'storage_v2' => true]]],
        'components' => ['db' => ['class' => yii\db\Connection::class, 'dsn' => $raceDsn, 'username' => 'ablakin_ci', 'password' => 'ci-only-password', 'charset' => 'utf8'],
            'authManager' => ['class' => yii\rbac\DbManager::class]]]);
    $app->db->open();
    $app->params['remote_db'] = $app->db;
    $app->setModule('user', ['class' => dektrium\user\Module::class]);
    $action = $argv[2]; $key = $argv[3]; $payload = json_decode(base64_decode($argv[4]), true, 32, JSON_THROW_ON_ERROR);
    if (isset($payload['clock'])) EconomyRaceClock::$at = $payload['clock'];
    workerReady();
    $started = microtime(true);
    try {
        $user = (int)($payload['user_id'] ?? 9004);
        if ($action === 'harvest-buy') {
            $shop = new GardenHarvest($app->db, new WorldFlags($app->db, $app->getModule('world')));
            $result = $shop->execute($user, $payload['node_id'], 'buy', $payload['input'], $key, $payload['quote_id'], $payload['expected_revisions']);
        } elseif ($action === 'slots') $result = (new common\modules\world\models\domain\EconomyStorage($app->db, new common\modules\world\models\domain\WorldFlags($app->db, $app->getModule('world'))))->execute($user, $payload['storage_id'], $payload['code'], $key, $payload['quote_id'], $payload['expected_revisions']);
        elseif ($action === 'budget-grant') {
            $flags = new common\modules\world\models\domain\WorldFlags($app->db, $app->getModule('world'));
            $grants = new common\modules\world\modules\economy\models\domain\BudgetGrants($app->db, $flags);
            $result = $grants->execute($user, $key, $payload['input'], $payload['quote_id'] ?? null, $payload['expected_revisions'] ?? []);
        } elseif ($action === 'budget-collect') {
            $flags = new common\modules\world\models\domain\WorldFlags($app->db, $app->getModule('world'));
            $collection = new common\modules\world\modules\economy\models\domain\BudgetCollection($app->db, $flags);
            $result = $collection->execute($user, $key, $payload['input'], $payload['quote_id'], $payload['expected_revisions']);
        } else $result = common\modules\world\models\Command::run($user, $key, 'fixture.race.' . $action, $payload, function ($op) use ($app, $action, $payload, $user) {
            if ($action === 'paid-start') return common\modules\world\models\Mining::start($payload['mining_node_id'], $user, $op, 'mine-stone');
            if ($action === 'paid-delivery') return common\modules\world\models\Mining::heartbeat($payload['mining_node_id'], $user, $op);
            if ($action === 'starter-reserve') return (new common\modules\world\models\domain\StarterReserve($app->db))->configure($user, $payload['node_id'], $payload['payout_cr'], $payload['add_amount_cr'], $op, true);
            if ($action === 'construction') return ['build' => common\modules\world\models\Build::begin($user, $payload['input'], $op)->toArray()];
            if ($action === 'build-finish') return common\modules\world\models\BuildWork::heartbeat(common\modules\world\models\Build::requireOne($payload['build_id']), $user, $op, $user === ($payload['stop_user'] ?? 0));
            if ($action === 'supplies') return common\modules\world\models\Supplies::gather($payload['node_id'], 9004, $op);
            if ($action === 'kitchen') return common\modules\world\models\domain\WorldFood::consume($app->db, 9004, 'world-cooked-carrot', common\modules\world\models\domain\WorldFood::state($app->db, 9004)['revision'], $op, $payload['node_id']);
            if ($action === 'food') return common\modules\world\models\domain\WorldFood::consume($app->db, 9004, 'world-cooked-carrot', $payload['health_revision'], $op);
            if ($action === 'goal') return (new common\modules\world\models\domain\WorldGoals($app->db))->claim(9004, 'day-1', $op);
            common\modules\world\models\domain\EconomyQuota::consume($app->db, 9004, 'crafting_hourly', 1, $op);
            return ['accepted' => true];
        });
        echo json_encode(['status' => 'ok', 'operation_id' => $result['operation_id'], 'build_status' => $result['build']['status'] ?? null, 'duration_ms' => (int)round((microtime(true) - $started) * 1000)], JSON_THROW_ON_ERROR);
    } catch (common\modules\world\support\GameError $error) {
        echo json_encode(['status' => 'rejected', 'reason' => $error->reason, 'duration_ms' => (int)round((microtime(true) - $started) * 1000)], JSON_THROW_ON_ERROR);
    }
    exit;
}
require __DIR__ . '/world-economy-runtime.php';
function economyRace(string $action, bool $same, array $payload = [], array $orders = []): array {
    $children = []; $shared = bin2hex(random_bytes(16));
    try {
        for ($index = 0; $index < (count($orders) ?: 6); $index++) {
            $input = $orders[$index] ?? $payload;
            if (isset($payload['user_ids'])) { $input['user_id'] = $payload['user_ids'][$index % count($payload['user_ids'])]; unset($input['user_ids']); }
            $command = [PHP_BINARY]; if (php_ini_loaded_file()) { $command[] = '-c'; $command[] = php_ini_loaded_file(); }
            $command = array_merge($command, [__FILE__, 'economy-worker', $action, $input['key'] ?? ($same ? $shared : bin2hex(random_bytes(16))), base64_encode(json_encode($action === 'kitchen' ? array_merge($input, ['node_id' => $payload['node_ids'][$index % count($payload['node_ids'])]]) : $input))]);
            $pipes = []; $process = proc_open(implode(' ', array_map('escapeshellarg', $command)), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
            if (!is_resource($process)) throw new RuntimeException('Could not start economy worker.');
            $children[] = [$process, $pipes];
        }
        releaseWorkers($children); $results = [];
        foreach ($children as list($process, $pipes)) {
            $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
            if (proc_close($process) !== 0) throw new RuntimeException('Economy worker failed: ' . $err . $out);
            $results[] = json_decode($out, true, 32, JSON_THROW_ON_ERROR);
        }
        $durations = array_column($results, 'duration_ms'); sort($durations, SORT_NUMERIC);
        echo 'RACE ' . json_encode(['action' => $action, 'same_key' => $same, 'concurrency' => count($results), 'p95_ms' => $durations[(int)ceil(count($durations) * .95) - 1]], JSON_THROW_ON_ERROR) . PHP_EOL;
        return $results;
    } catch (Throwable $error) {
        foreach ($children as list($process, $pipes)) if (is_resource($process)) { proc_terminate($process); foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe); proc_close($process); }
        throw $error;
    }
}
$where = ['user_id' => $freshUser, 'kind' => 'crafting_hourly'];
$newSupply = static function (string $suffix) use ($db): string {
    $row = (new Query())->from('craft_item')->where(['code' => 'classic-log'])->one($db); unset($row['id']);
    $row['code'] = 'fixture-race-supply-' . $suffix; $row['name'] = 'Race supply ' . $suffix; $row['label'] = $row['name']; $row['gather_quantity'] = 1;
    $db->createCommand()->insert('craft_item', $row)->execute(); return $row['code'];
};
$supplyCode = $newSupply('fresh');
$supplyRace = economyRace('supplies', false, ['node_id' => $siteId]);
economyCheck(count(array_filter($supplyRace, static function ($row) { return $row['status'] === 'ok'; })) === 1
    && (int)(new Query())->from('world_supply_claim')->where(['user_id' => $freshUser, 'item_code' => $supplyCode])->count('*', $db) === 1,
    'six competing daily gathers consume one allowance and credit one resource receipt');
$replayCode = $newSupply('replay');
$supplyReplay = economyRace('supplies', true, ['node_id' => $siteId]);
economyCheck(count(array_unique(array_column($supplyReplay, 'operation_id'))) === 1
    && (int)(new Query())->from('world_supply_claim')->where(['user_id' => $freshUser, 'item_code' => $replayCode])->count('*', $db) === 1,
    'six simultaneous supply retries replay one committed grant without refilling the preceding resource');
$db->createCommand()->delete('world_economy_usage', $where)->execute();
Command::run($freshUser, bin2hex(random_bytes(16)), 'fixture.quota-prime', [], function ($op) use ($db, $freshUser) { EconomyQuota::consume($db, $freshUser, 'crafting_hourly', 29, $op); return []; });
$beforeOperations = (int)(new Query())->from('game_operation')->count('*', $db);
$results = economyRace('quota', false);
economyCheck(count(array_filter($results, static function ($r) { return $r['status'] === 'ok'; })) === 1 && EconomyQuota::state($db, $freshUser, 'crafting_hourly')['remaining'] === 0, 'six competing commands consume only the final quota unit');
economyCheck((int)(new Query())->from('game_operation')->count('*', $db) === $beforeOperations + 1, 'rejected parallel commands leave no orphan operations');
$db->createCommand()->delete('world_economy_usage', $where)->execute();
$results = economyRace('quota', true);
economyCheck(count(array_unique(array_column($results, 'operation_id'))) === 1 && EconomyQuota::state($db, $freshUser, 'crafting_hourly')['remaining'] === 29, 'six simultaneous retries replay one committed operation');

$health = WorldFood::state($db, $freshUser); $revision = $health['revision'] + 1;
$db->createCommand()->update('world_player_health', ['hp' => 70, 'revision' => $revision], ['user_id' => $freshUser])->execute();
$raceFood = (new Query())->from('craft_item')->where(['code' => 'world-cooked-carrot'])->one($db);
$db->transaction(function () use ($freshStock, $freshUser, $raceFood) { $freshStock->move($freshUser, $raceFood, 2); });
$foodBefore = $freshStock->quantities($freshUser)[$raceFood['id']];
$results = economyRace('food', false, ['health_revision' => $revision]);
economyCheck(count(array_filter($results, static function ($r) { return $r['status'] === 'ok'; })) === 1
    && WorldFood::state($db, $freshUser)['hp'] === 74 && $freshStock->quantities($freshUser)[$raceFood['id']] === $foodBefore - 1, 'parallel food requests consume one item and retain the expected health revision');

// Shared meal windows serialize across different kitchens, even with a fresh health revision.
$kitchenIds = [];
$db->transaction(static function () use ($db, $freshUser, $siteId, &$kitchenIds) {
foreach ([1, 2] as $number) {
    $kitchen = common\modules\world\models\NodeFactory::create(common\modules\world\models\NodeTemplate::requireOne(['code' => 'field-kitchen']), common\modules\world\models\Node::requireOne($siteId), $freshUser, 'Meal race kitchen', 'race-kitchen-' . $number, null, 'constructing');
    $db->createCommand()->update('world_node', ['status' => 'active', 'condition' => $kitchen->max_condition], ['id' => $kitchen->id])->execute(); $kitchenIds[] = (int)$kitchen->id;
}
});
$db->transaction(static function () use ($freshStock, $freshUser, $raceFood) { $freshStock->move($freshUser, $raceFood, 4); });
$mealAt = (new DateTimeImmutable('tomorrow 06:00:00', new DateTimeZone('Europe/Moscow')))->getTimestamp();
$beforeFood = $freshStock->quantities($freshUser)[$raceFood['id']];
$results = economyRace('kitchen', false, ['node_ids' => $kitchenIds, 'clock' => $mealAt]);
economyCheck(count(array_filter($results, static function ($r) { return $r['status'] === 'ok'; })) === 1 && $freshStock->quantities($freshUser)[$raceFood['id']] === $beforeFood - 1,
    'six fresh-revision requests across two kitchens share one breakfast and consume one portion');
$beforeFood = $freshStock->quantities($freshUser)[$raceFood['id']];
$results = economyRace('kitchen', true, ['node_ids' => [$kitchenIds[0]], 'clock' => $mealAt + 6 * 3600]);
economyCheck(count(array_unique(array_column($results, 'operation_id'))) === 1 && $freshStock->quantities($freshUser)[$raceFood['id']] === $beforeFood - 1,
    'six simultaneous meal retries return one result and consume one lunch');

$db->createCommand()->delete('world_goal_claim', ['user_id' => $freshUser, 'goal_code' => 'day-1'])->execute();
Command::run($freshUser, bin2hex(random_bytes(16)), 'fixture.race-goal-fund', [], function ($op) use ($goals, $city, $db, $freshUser) {
    (new common\modules\world\modules\economy\models\domain\BudgetFunding($db))->contribute($freshUser, $city, common\modules\world\modules\economy\value\Money::parse('50.0000'), 'Finite concurrency fixture funding', $op);
    return $goals->fund($city, 'day-1', 1, 9001, $op);
});
$results = economyRace('goal', false);
economyCheck(count(array_filter($results, static function ($r) { return $r['status'] === 'ok'; })) === 1
    && (int)(new Query())->from('world_goal_claim')->where(['user_id' => $freshUser, 'goal_code' => 'day-1'])->count('*', $db) === 1, 'concurrent goal claims pay one funded reward');

$db->createCommand()->delete('world_economy_usage', $where)->execute();
$beforeOperations = (int)(new Query())->from('game_operation')->count('*', $db); $failedKey = bin2hex(random_bytes(16));
try {
    Command::run($freshUser, $failedKey, 'fixture.failure-after-quota', [], function ($op) use ($db, $freshUser) {
        EconomyQuota::consume($db, $freshUser, 'crafting_hourly', 1, $op); throw new RuntimeException('Injected write failure');
    });
    throw new LogicException('Injected failure did not run.');
} catch (RuntimeException $error) { if ($error->getMessage() !== 'Injected write failure') throw $error; }
economyCheck(EconomyQuota::state($db, $freshUser, 'crafting_hourly')['remaining'] === 30
    && (int)(new Query())->from('game_operation')->count('*', $db) === $beforeOperations
    && !(new Query())->from('game_command')->where(['user_id' => $freshUser, 'request_key' => $failedKey])->exists($db), 'failure after quota write rolls back quota, operation and idempotency record');

// Two workers compete for one reserved wage, then six deliveries compete for that batch.
$db->transaction(static function () use ($db, $city, $freshUser, &$paidMine, &$paidStock) {
    foreach ([9020, 9021] as $id) {
        $db->createCommand()->insert('user', ['id' => $id, 'username' => 'PaidRace' . $id])->execute();
        $db->createCommand()->insert('persone', ['id' => $id, 'user_id' => $id, 'credit' => '0.0000', 'balance' => '0.0000'])->execute();
        Yii::$app->authManager->assign(Yii::$app->authManager->getRole('world-tester'), $id);
        Command::run($id, bin2hex(random_bytes(16)), 'world.start', ['city_id' => $city], static function ($op) use ($id, $city) { return common\modules\world\models\StarterPack::enter($id, $city, $op); });
        (new common\modules\world\modules\craft\models\domain\CraftStorage($db))->move($id, (new Query())->from('craft_item')->where(['code' => 'world-stone-pickaxe'])->one($db), 1);
    }
    $employerSite = common\modules\world\models\NodeFactory::create(common\modules\world\models\NodeTemplate::requireOne(['code' => 'starter-site']), common\modules\world\models\Node::requireOne($city), 9001, 'Employer campsite', 'employer-race-site', null, 'constructing');
    $db->createCommand()->update('world_node', ['status' => 'active', 'condition' => $employerSite->max_condition], ['id' => $employerSite->id])->execute(); $employerSite->refresh();
    $paidMine = common\modules\world\models\NodeFactory::create(common\modules\world\models\NodeTemplate::requireOne(['code' => 'mine']), $employerSite, 9001, 'Hired race mine', 'hired-race-mine', null, 'constructing');
    $db->createCommand()->update('world_node', ['status' => 'active', 'condition' => $paidMine->max_condition], ['id' => $paidMine->id])->execute(); $paidMine->refresh();
    $mini = common\modules\world\models\NodeFactory::create(common\modules\world\models\NodeTemplate::requireOne(['code' => 'mini-storage-level-' . ((int)$paidMine->hierarchy_level + 1)]), $paidMine, 9001, 'Hired race mini-storage', 'hired-race-mini-storage', null, 'constructing');
    $db->createCommand()->update('world_node', ['status' => 'active', 'condition' => $mini->max_condition], ['id' => $mini->id])->execute();
    $db->createCommand()->insert('craft_storage', ['identity_key' => 'stockpile:hired-race', 'kind' => 'stockpile', 'node_id' => $mini->id, 'owner_user_id' => 9001, 'capacity' => 5])->execute(); $paidStock = (int)$db->getLastInsertID();
    Command::run($freshUser, bin2hex(random_bytes(16)), 'fixture.hired-fund', [], static function ($op) use ($db, $freshUser, $paidMine) { return (new common\modules\world\modules\economy\models\domain\BudgetFunding($db))->contribute($freshUser, (int)$paidMine->id, common\modules\world\modules\economy\value\Money::parse('2'), 'Race wage', $op); });
    common\modules\world\models\domain\HiredExtraction::configure(common\modules\world\models\Node::requireOne($paidMine->id), 9001, true, '2', $paidStock);
});
$results = economyRace('paid-start', false, ['mining_node_id' => (int)$paidMine->id, 'user_ids' => [9020, 9021]]);
$accepted = (new Query())->from('world_source_work')->where(['node_id' => $paidMine->id])->all($db);
$paidAccount = (new common\modules\world\modules\economy\models\domain\EconomyHierarchy($db))->accounts((int)$paidMine->id)['budget'];
economyCheck(count($accepted) === 1 && count(array_filter($results, static function ($r) { return $r['status'] === 'rejected' && $r['reason'] === 'INSUFFICIENT_WAGE_BUDGET'; })) === 3
    && common\modules\world\modules\economy\value\Money::parse((string)$paidAccount['reserved'])->decimal() === '2.0000', 'two workers and six requests cannot overbook a single funded wage');
$paidWork = $accepted[0]; $definition = json_decode($paidWork['definition_json'], true);
$db->createCommand()->update('world_source_work', ['worked_seconds' => $definition['work_seconds']], ['id' => $paidWork['id']])->execute();
$results = economyRace('paid-delivery', false, ['mining_node_id' => (int)$paidMine->id, 'user_id' => (int)$paidWork['user_id']]);
$paidAccount = (new common\modules\world\modules\economy\models\domain\EconomyHierarchy($db))->accounts((int)$paidMine->id)['budget'];
economyCheck(count(array_filter($results, static function ($r) { return $r['status'] === 'ok'; })) === 6 && (int)(new Query())->from('economy_transfer')->where(['source_account_id' => $paidAccount['id'], 'kind' => 'resource_wage'])->count('*', $db) === 1
    && common\modules\world\modules\economy\value\Money::parse((string)$paidAccount['amount'])->isZero() && common\modules\world\modules\economy\value\Money::parse((string)$paidAccount['reserved'])->isZero()
    && (int)(new Query())->from('craft_inventory')->where(['storage_id' => $paidStock])->sum('item_quantity', $db) === array_sum($definition['output']), 'six competing delivery commands commit one resource batch and one wage, releasing the hold exactly once');

// A separate city avoids mixing the funding policy with the already accepted queue above.
$db->transaction(static function () use ($db, $freshUser, &$reserveCity) {
    // Independent disposable wallet fixture; previous scenarios deliberately spent the first balance.
    $db->createCommand()->update('persone', ['credit' => '60.0000'], ['user_id' => $freshUser])->execute();
    $regionId = (int)(new Query())->select('id')->from('world_node')->where(['root_id' => common\modules\world\models\domain\EconomyRuntime::world($db), 'hierarchy_level' => 2, 'status' => 'active'])->scalar($db);
    $city = common\modules\world\models\NodeFactory::create(common\modules\world\models\NodeTemplate::requireOne(['code' => 'city']), common\modules\world\models\Node::requireOne($regionId), null, 'Starter reserve race', 'starter-reserve-race'); $reserveCity = (int)$city->id;
    Command::run($freshUser, bin2hex(random_bytes(16)), 'fixture.starter-reserve-fund', [], static function ($op) use ($db, $freshUser, $reserveCity) { return (new common\modules\world\modules\economy\models\domain\BudgetFunding($db))->contribute($freshUser, $reserveCity, common\modules\world\modules\economy\value\Money::parse('60'), 'Finite starter reserve fixture', $op); });
});
$results = economyRace('starter-reserve', false, ['node_id' => $reserveCity, 'payout_cr' => '20.0000', 'add_amount_cr' => '20.0000']);
$reserve = new common\modules\world\models\domain\StarterReserve($db);
economyCheck(count(array_filter($results, static function ($r) { return $r['status'] === 'ok'; })) === 3 && $reserve->state($reserveCity)['reserve_cr'] === '60.0000' && $reserve->state($reserveCity)['available_places'] === 3, 'six competing reserve additions cannot promise more than the three funded places');
$results = economyRace('starter-reserve', true, ['node_id' => $reserveCity, 'payout_cr' => '30.0000', 'add_amount_cr' => '0.0000']);
economyCheck(count(array_unique(array_column($results, 'operation_id'))) === 1 && $reserve->state($reserveCity)['reserve_cr'] === '60.0000' && $reserve->state($reserveCity)['available_places'] === 2, 'concurrent rate-update retries preserve the reserve and one policy update');
$beforeReserve = (new Query())->from('world_starter_reserve')->orderBy('id')->all($db);
ob_start(); try { (new m261023_160000_world_starter_reserve(['db' => $db]))->up(); (new m261023_160000_world_starter_reserve(['db' => $db]))->up(); } finally { ob_end_clean(); }
economyCheck($beforeReserve === (new Query())->from('world_starter_reserve')->orderBy('id')->all($db), 'repeating the starter-reserve migration preserves configured policy and earmarked money');

$db->transaction(static function () use ($db, $siteId, &$constructionInput) {
    $cell = (new common\modules\world\models\domain\WorldTree($db))->nextPosition($siteId);
    $where = ['parent_id' => $siteId, 'x' => $cell['x'], 'y' => $cell['y']];
    if ((new Query())->from('world_map_cell')->where($where)->exists($db)) $db->createCommand()->update('world_map_cell', ['state' => 'open'], $where)->execute();
    else $db->createCommand()->insert('world_map_cell', $where + ['state' => 'open', 'price' => '0.0000', 'created_at' => time(), 'updated_at' => time()])->execute();
    $template = common\modules\world\models\NodeTemplate::requireOne(['code' => 'campfire-place']);
    $constructionInput = ['parent_id' => $siteId, 'template_id' => (int)$template->id, 'name' => 'Single construction race', 'labor_budget' => '0', 'top_up' => false, 'terms_digest' => common\modules\world\models\domain\EconomyConstruction::terms($template)['terms_digest']] + $cell;
});
$results = economyRace('construction', false, ['input' => $constructionInput]);
economyCheck(count(array_filter($results, static function ($r) { return $r['status'] === 'ok'; })) === 1 && count(array_filter($results, static function ($r) { return $r['status'] === 'rejected' && in_array($r['reason'], ['MAP_CELL_OCCUPIED', 'OBJECT_LIMIT'], true); })) === 5
    && (int)(new Query())->from('world_build')->where(['owner_user_id' => $freshUser, 'status' => 'building'])->count('*', $db) === 1, 'six competing placements in one cell still create exactly one project without imposing a global project limit');

$storageService = new common\modules\world\models\domain\EconomyStorage($db, $flags);
$slotId = (int)(new common\modules\world\modules\craft\models\domain\CanonicalInventory($freshStock))->backpack($freshUser)['id'];
$slotPreview = $storageService->preview($freshUser, $slotId, 'backpack-1');
// Dedicated disposable fixture funds, independent of earlier wage/reserve races.
$db->createCommand()->update('persone', ['credit' => '1000.0000'], ['user_id' => $freshUser])->execute();
$slotWallet = (float)(new Query())->select('credit')->from('persone')->where(['user_id' => $freshUser])->scalar($db);
$results = economyRace('slots', false, ['storage_id' => $slotId, 'code' => 'backpack-1', 'quote_id' => $slotPreview['quote_id'], 'expected_revisions' => $slotPreview['expected_revisions']]);
economyCheck(count(array_filter($results, static function ($r) { return $r['status'] === 'ok'; })) === 1
    && $storageService->state($freshUser, $slotId)['capacity'] === $slotPreview['terms']['capacity_after']
    && (float)(new Query())->select('credit')->from('persone')->where(['user_id' => $freshUser])->scalar($db) === $slotWallet - (float)$slotPreview['terms']['price_cr'], 'six competing slot purchases expand and debit exactly once at the progressive price');

// Simulate interrupted additive DDL by removing one constraint/index, retaining all data.
$table = 'world_economy_usage';
$beforeUsage = (new Query())->from($table)->orderBy('id')->all($db);
$index = null;
foreach ($db->schema->getTableIndexes($table, true) as $candidate) if ($candidate->isUnique && in_array('kind', $candidate->columnNames, true)) { $index = $candidate; break; }
if (!$index) throw new RuntimeException('Missing usage uniqueness before migration retry.');
// InnoDB uses the leading operation_id index to support this FK.
$removedForeign = [];
foreach ($db->schema->getTableForeignKeys($table, true) as $foreign) if (in_array('operation_id', $foreign->columnNames, true)) {
    $db->createCommand()->dropForeignKey($foreign->name, $table)->execute(); $removedForeign[] = $foreign->name;
}
$db->createCommand()->dropIndex($index->name, $table)->execute();
ob_start(); try { (new m261017_120000_world_economy_profiles(['db' => $db]))->up(); (new m261017_120000_world_economy_profiles(['db' => $db]))->up(); } finally { ob_end_clean(); }
$db->schema->refresh();
$found = false; foreach ($db->schema->getTableIndexes($table, true) as $candidate) if ($candidate->name === $index->name) $found = true;
$restoredForeign = array_map(static function ($foreign) { return $foreign->name; }, $db->schema->getTableForeignKeys($table, true));
economyCheck($found && !array_diff($removedForeign, $restoredForeign) && $beforeUsage === (new Query())->from($table)->orderBy('id')->all($db), 'partial DDL retry restores uniqueness and foreign keys while repeated migration preserves rows');
$jointHelpers = [9028, 9029];
foreach ($jointHelpers as $helper) {
    $db->createCommand()->insert('user', ['id' => $helper, 'username' => 'RaceBuilder' . $helper])->execute();
    $db->createCommand()->insert('persone', ['id' => $helper, 'user_id' => $helper, 'credit' => '0.0000', 'balance' => '0.0000'])->execute();
    $app->authManager->assign($app->authManager->getRole('world-tester'), $helper);
}
$jointBuild = common\modules\world\models\Build::find()->where(['owner_user_id' => $freshUser, 'status' => 'building'])->orderBy(['id' => SORT_DESC])->one();
if (!$jointBuild) throw new RuntimeException('Missing joint race project.');
Command::run($freshUser, bin2hex(random_bytes(16)), 'fixture.joint.prepare', ['build_id' => (int)$jointBuild->id], static function ($op) use ($db, $freshUser, $jointHelpers, $jointBuild) {
    $db->createCommand()->delete('world_mining_worker', ['user_id' => $freshUser])->execute();
    $jointBuild->required_seconds = 60; if (!$jointBuild->save(false)) throw new RuntimeException('Joint race duration write failed.');
    $jointBuild->configure($freshUser, 'Joint race project', '6.0000', $op, true);
    foreach (array_merge([$freshUser], $jointHelpers) as $user) common\modules\world\models\BuildWork::start($jointBuild, $user);
    // Every builder has exactly sixty payable seconds, even if process startup is slow.
    $at = time() - 60;
    $db->createCommand()->update('world_build_work', ['accounted_at' => $at, 'last_seen_at' => $at, 'started_at' => $at], ['build_id' => $jointBuild->id])->execute();
    return [];
});
$creditTotal = static function () use ($db) { return round((float)(new Query())->from('persone')->sum('credit', $db) + (float)(new Query())->from('economy_account')->sum('amount', $db), 4); };
$beforeJoint = $creditTotal();
$jointPayload = ['build_id' => (int)$jointBuild->id, 'user_ids' => array_merge([$freshUser], $jointHelpers), 'stop_user' => $jointHelpers[1]];
$results = economyRace('build-finish', false, $jointPayload);
$jointBuild->refresh(); $receipt = $jointBuild->result();
economyCheck(count(array_filter($results, static function ($row) { return $row['status'] === 'ok' && $row['build_status'] === 'completed'; })) === 6
    && $receipt['paid_cr'] === '4.0000' && $receipt['released_cr'] === '2.0000' && array_column($receipt['participants'], 'seconds') === [20, 20, 20]
    && array_column($receipt['participants'], 'paid_cr') === ['0.0000', '2.0000', '2.0000'] && $creditTotal() === $beforeJoint,
    'owner heartbeat, helper heartbeat and helper stop compete safely: every caller sees completion and both helpers are paid once');
$payCount = (int)(new Query())->from('economy_transfer')->where(['kind' => 'construction_wage', 'purpose' => 'Строительство #' . $jointBuild->id])->count('*', $db);
$results = economyRace('build-finish', false, $jointPayload);
economyCheck($payCount === 2 && count(array_filter($results, static function ($row) { return $row['status'] === 'ok'; })) === 6
    && $jointBuild->result() === $receipt && $creditTotal() === $beforeJoint
    && (int)(new Query())->from('economy_transfer')->where(['kind' => 'construction_wage', 'purpose' => 'Строительство #' . $jointBuild->id])->count('*', $db) === 2,
    'six new late completion commands return the original receipts without minting credits or paying twice');

(new m261202_050000_unified_object_budget(['db' => $db, 'compact' => true]))->up();
$collectionFlags = new common\modules\world\models\domain\WorldFlags($db, $app->getModule('world'));
$economy = new common\modules\world\modules\economy\models\domain\NodeEconomy($db, $collectionFlags);
$collection = new common\modules\world\modules\economy\models\domain\BudgetCollection($db, $collectionFlags);
$economy->invest($freshUser, bin2hex(random_bytes(16)), ['node_id' => $forestId, 'amount' => '1.0000', 'purpose' => 'Collection race']);
$input = $collection::input($siteId, 'all');
$quote = $collection->preview($freshUser, $input);
$beforeCollection = $creditTotal();
$results = economyRace('budget-collect', false, ['user_id' => $freshUser, 'input' => $input,
    'quote_id' => $quote['quote_id'], 'expected_revisions' => $quote['expected_revisions']]);
economyCheck(count(array_filter($results, static fn($result) => $result['status'] === 'ok')) === 1
    && $creditTotal() === $beforeCollection
    && array_column($economy->view($freshUser, $siteId, 1, true)['budget_tree']['children'], 'available', 'id')[$forestId] === '0.0000',
    'six competing confirmations collect the same child budgets once');

$economy->invest($freshUser, bin2hex(random_bytes(16)), ['node_id' => $siteId, 'amount' => '2.0000', 'purpose' => 'Grant race']);
$grants = new common\modules\world\modules\economy\models\domain\BudgetGrants($db, $collectionFlags);
$input = ['source_node_id' => $siteId, 'destination_node_id' => $forestId, 'amount' => '1.0000', 'purpose' => 'На развитие'];
$grantCount = static fn() => (int)(new Query())->from('economy_budget_grant')->count('*', $db);
$initialGrants = $grantCount();
$initialCredits = $creditTotal();
$payload = ['user_id' => $freshUser, 'input' => $input];
$results = economyRace('budget-grant', true, $payload);
economyCheck(count(array_column($results, 'operation_id')) === 6 && count(array_unique(array_column($results, 'operation_id'))) === 1
    && $grantCount() === $initialGrants + 1 && $initialCredits === $creditTotal(),
    'six simultaneous direct grant retries yield one operation and one grant');
$quote = $grants->preview($freshUser, $input);
$results = economyRace('budget-grant', false, $payload + ['quote_id' => $quote['quote_id'], 'expected_revisions' => $quote['expected_revisions']]);
economyCheck(count(array_column($results, 'operation_id')) === 1 && count(array_keys(array_column($results, 'reason'), 'QUOTE_ALREADY_USED', true)) === 5
    && $grantCount() === $initialGrants + 2 && $initialCredits === $creditTotal(),
    'six separate confirmations of a single grant quote move credits once');

$donor = 9020;
$pilot = new common\modules\world\models\domain\PilotFunding($db);
$settlement = static fn() => array_column($pilot->snapshot()['cities'], null, 'city_id')[$reserveCity];
economyCheck(!$settlement()['two_starts_funded'], 'two cheap starts are not two full 250 Cr starts');
$db->createCommand()->update('persone', ['credit'=>'440.0000'], ['user_id'=>$donor])->execute();
Command::run($donor, bin2hex(random_bytes(16)), 'fixture.pilot-fund', [], static function ($op) use ($db, $donor, $reserveCity) {
    (new common\modules\world\modules\economy\models\domain\BudgetFunding($db))->contribute($donor, $reserveCity, Money::parse('440'), 'Pilot funding', $op);
    return (new common\modules\world\models\domain\StarterReserve($db))->configure($donor, $reserveCity, '250', '440', $op, true);
});
economyCheck($settlement()['two_starts_funded'] && !$settlement()['two_reward_sets_funded'], 'two 250 Cr starts do not imply funded rewards');

// The same last lot is quoted to two independent customers before the barrier.
$miniId = (int)(new Query())->select('node_id')->from('craft_storage')->where(['id'=>$paidStock])->scalar($db);
$db->createCommand()->update('world_node', ['settings_json'=>'{"allow_sales":true}', 'visibility'=>'public'], ['id'=>$miniId])->execute();
$carrot = (new Query())->from('craft_item')->where(['code'=>'world-carrot'])->one($db);
$seed = Command::run(9001, bin2hex(random_bytes(16)), 'fixture.last-carrot', [], static function ($op) use ($db, $carrot, $paidStock) {
    $store = new CraftStorage($db);
    $store->operationId = $op;
    $inventory = new CanonicalInventory($store);
    $target = (new StorageAccessPolicy($db))->storage(9001, $paidStock, true);
    $plan = $inventory->planCraft([], $target, [], [], $carrot, 1);
    $inventory->applyCraft(9001, $plan, $target, [], $carrot, 'fixture');
    return [];
});
$lotId = (int)(new Query())->select('id')->from('craft_inventory')->where(['storage_id'=>$paidStock, 'item_id'=>$carrot['id']])->scalar($db);
$db->createCommand()->insert('world_harvest_lot', ['inventory_id'=>$lotId, 'harvested_at'=>time(), 'price'=>'0.5000', 'operation_id'=>$seed['operation_id']])->execute();
// The previous quota case deliberately left the seller just below the daily cap.
$db->createCommand()->delete('world_economy_usage', ['user_id'=>9001, 'kind'=>'sales_daily'])->execute();
$buyers = [9020, 9021];
$db->createCommand()->update('persone', ['credit'=>'1.0000'], ['user_id'=>$buyers])->execute();
$shop = new GardenHarvest($db, new WorldFlags($db, $app->getModule('world')));
$purchase = ['inventory_id'=>$lotId, 'quantity'=>1];
$orders = [];
foreach ($buyers as $buyer) {
    $quote = $shop->preview($buyer, $miniId, 'buy', $purchase);
    $orders[] = ['user_id'=>$buyer, 'node_id'=>$miniId, 'input'=>$purchase, 'key'=>bin2hex(random_bytes(16)),
        'quote_id'=>$quote['quote_id'], 'expected_revisions'=>$quote['expected_revisions']];
}
$credit = static fn($buyer) => Money::parse((string)(new Query())->select('credit')->from('persone')->where(['user_id'=>$buyer])->scalar($db))->decimal();
$quantity = static fn($buyer) => (int)(new Query())->from('craft_inventory')->where(['user_id'=>$buyer, 'item_id'=>$carrot['id']])->sum('item_quantity', $db);
// The parent shares income up the hierarchy. Count purchases separately from deductions.
$balance = static fn() => Money::parse((string)(new Query())->from('economy_account')->where(['currency'=>'Cr'])->sum('amount', $db));
$payments = static fn() => (int)(new Query())->from('economy_transfer')->where(['kind'=>'crop_purchase'])->count('*', $db);
$beforePayments = $payments();
$beforeStock = array_map($quantity, $buyers);
$beforeAccount = $balance();
$first = economyRace('harvest-buy', false, [], $orders);
$winner = array_search('ok', array_column($first, 'status'), true);
economyCheck($winner !== false && ($first[1-$winner]['reason'] ?? '') === 'REVISION_CHANGED',
    'two valid buyers compete for the last carrot and one stale quote is rejected ' . json_encode(array_column($first, 'reason')));
foreach (['commit', 'retry'] as $attempt) {
    if ($attempt === 'retry') {
        $again = economyRace('harvest-buy', false, [], $orders);
        economyCheck(($again[$winner]['operation_id'] ?? null) === $first[$winner]['operation_id']
            && ($again[1-$winner]['reason'] ?? '') === 'REVISION_CHANGED', 'both original purchase keys replay safely');
    }
    foreach ($buyers as $index=>$buyer) {
        economyCheck($quantity($buyer) === $beforeStock[$index] + (int)($index === $winner)
            && $credit($buyer) === ($index === $winner ? '0.5000' : '1.0000'), "$attempt: only the winner pays and gets the carrot ($buyer)");
    }
    economyCheck((int)(new Query())->select('item_quantity')->from('craft_inventory')->where(['id'=>$lotId])->scalar($db) === 0
        && $balance()->decimal() === $beforeAccount->add(Money::parse('0.5'))->decimal()
        && $payments() === $beforePayments + 1
        && (new Query())->from('economy_transfer')->where(['kind'=>'crop_purchase', 'operation_id'=>$first[$winner]['operation_id'],
            'source_user_id'=>$buyers[$winner], 'destination_account_id'=>$paidAccount['id'], 'amount'=>'0.5000'])->exists($db), "$attempt: empty lot and one payment to the parent object");
}

echo 'Economy concurrency checks passed.' . PHP_EOL;

}
