<?php
// Upgrade an isolated populated world with an open receipt AND an unpaid deduction.
require __DIR__ . '/world-forum80.php';

use common\modules\world\models\domain\WorldAccessPolicy;
use common\modules\world\modules\economy\models\domain\{BudgetRules, BudgetSpending, CollectionPolicy, EconomyHierarchy, TreasuryLedger};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\Query;

$hierarchy = new EconomyHierarchy($db);
$ledger = new TreasuryLedger($db);
$operationId = function () use ($db) {
    $id = bin2hex(random_bytes(16));
    $db->createCommand()->insert('game_operation', ['id' => $id, 'user_id' => null, 'type' => 'fixture.budget', 'created_at' => time()])->execute();
    return $id;
};
$pay = fn($value) => $db->transaction(fn() => $ledger->receivePersonalPayment(9002, $gardenId, Money::parse($value), $operationId(), 'Fixture harvest'));
$accounts = $hierarchy->accounts($gardenId);
$db->transaction(function () use ($ledger, $accounts, $gardenId, $operationId) {
    $ledger->collect($gardenId, $accounts, $ledger->planCollection($gardenId, $accounts, time()), $operationId());
});
$spending = new BudgetSpending($db);
$hold = $db->transaction(fn() => $spending->reserve((int)$accounts['budget']['id'], Money::parse('0.5'), 'Accepted work', $operationId()));
$pay('1');
$invoice = (new Query())->from('economy_obligation')->where(['status' => 'pending'])->one($db);
checkCraft($invoice && (new Query())->from('economy_treasury_receipt')->where(['closed_at' => null])->exists($db), 'legacy transfer and receipt await settlement');
$balance = fn(int $node) => Money::parse((string)$hierarchy->accounts($node)['budget']['amount']);
$total = fn() => Money::parse((string)(new Query())->from('economy_account')->sum('amount', $db))->decimal();
$before = $total();
$migration = new m261202_050000_unified_object_budget(['db' => $db, 'compact' => true]);
$migration->up();
$paid = (new Query())->from('economy_obligation')->where(['id' => $invoice['id'], 'status' => 'paid'])->one($db);
$transfer = (new Query())->from('economy_transfer')->where(['id' => $paid['payment_transfer_id']])->one($db);
$parent = $hierarchy->current($gardenId)['parent_node_id'];
$root = (int)(new Query())->select('root_id')->from('world_node')->where(['id' => $gardenId])->scalar($db);
checkCraft($transfer['amount'] == $invoice['amount'] && $transfer['destination_account_id'] == $hierarchy->accounts($parent)['budget']['id'], 'existing invoice paid at the accepted amount to the original recipient budget');
checkCraft($total() === $before && !(new Query())->from('economy_treasury_receipt')->where(['closed_at' => null])->exists($db)
    && !(new Query())->from('economy_budget_reservation')->where(['released_at' => null])->exists($db), 'transition conserves money and releases only invoice holds');
checkCraft(Money::parse((string)$spending->commitment($hold)['remaining_amount'])->decimal() === '0.5000'
    && Money::parse((string)$hierarchy->accounts($gardenId)['budget']['reserved'])->decimal() === '0.5000', 'a pre-existing work reservation remains fully funded');
$count = (new Query())->from('economy_transfer')->count('*', $db);
$migration->up();
checkCraft((new Query())->from('economy_transfer')->count('*', $db) === $count && $total() === $before, 'repeating transition makes no transfers');
$db->createCommand()->update('world_node', ['owner_user_id' => 9001], ['id' => $parent])->execute();
$policy = new CollectionPolicy($db, $flags, new WorldAccessPolicy(9001));
$admin = new CollectionPolicy($db, $flags, new WorldAccessPolicy(9001, true));
$set = function ($service, $node, $rate) {
    $input = CollectionPolicy::input(['scope' => 'children', 'rate_bps' => $rate], $node);
    $preview = $service->preview(9001, $input);
    $service->publish(9001, bin2hex(random_bytes(16)), $input, $preview['quote_id'], (array)$preview['expected_revisions']);
};
checkCraft($hierarchy->current($gardenId)['rate_bps'] === 1000 && $hierarchy->current($gardenId)['source'] === 'world', 'unconfigured parent uses the world rate');
$db->createCommand()->update('world_node', ['owner_user_id' => 9002], ['id' => $root])->execute();
try { $set($admin, $root, 1500); throw new RuntimeException('Administrator changed a foreign rate'); }
catch (GameError $e) { checkCraft($e->status === 403, 'administering the world does not grant ownership of its rate'); }
$db->createCommand()->update('world_node', ['owner_user_id' => 9001], ['id' => $root])->execute();
$set($admin, $root, 1500);
checkCraft($hierarchy->current($gardenId)['rate_bps'] === 1500 && $hierarchy->current($root)['rate_bps'] === 0, 'world fallback changes live while the root pays nothing');
$set($policy, $parent, 2000);
$start = $balance($gardenId);
$parentStart = $balance($parent);
$count = (new Query())->from('economy_treasury_receipt')->count('*', $db);
$pay('10');
checkCraft($balance($gardenId)->compare($start->add(Money::parse('8'))) === 0 && $balance($parent)->compare($parentStart->add(Money::parse('1.7'))) === 0,
    'child retains 8 of 10, parent retains 1.7 of its 2 under the 15 percent world rate');
checkCraft((new Query())->from('economy_treasury_receipt')->count('*', $db) === $count && !(new Query())->from('economy_obligation')->where(['status' => 'pending'])->exists($db), 'new income creates neither treasury receipts nor unpaid deductions');
$set($policy, $parent, 0);
checkCraft($hierarchy->current($gardenId)['rate_bps'] === 0, 'explicit zero is a valid parent rule');
$set($policy, $parent, null);
checkCraft($hierarchy->current($gardenId)['rate_bps'] === 1500, 'removing the parent rule restores the world rule');
try { $set($admin, $root, null); throw new RuntimeException('World rule removed'); }
catch (GameError $e) { checkCraft($e->reason === 'WORLD_RULE_REQUIRED', 'world rule always exists'); }
try {
    (new CollectionPolicy($db, $flags, new WorldAccessPolicy(9002)))->preview(9002, ['node_id' => $parent, 'scope' => 'children', 'rate_bps' => 0]);
    throw new RuntimeException('Foreign owner changed the rate');
} catch (GameError $e) { checkCraft($e->reason === 'FORBIDDEN', 'another owner cannot set the parent rate'); }
$newNode = $db->transaction(fn() => $tree->create(['code' => 'single-account-site', 'slug' => 'single-account-site', 'name' => 'New camp',
    'node_type' => 'PLOT', 'parent_id' => $parent, 'owner_user_id' => 9001, 'visibility' => 'private'], ['plot_kind' => 'campsite', 'area' => 4, 'allow_building' => 1]));
$node = (int)$newNode['id'];
$beforeProvision = (new BudgetRules($db))->prospective($node);
$accounts = $db->transaction(fn() => $hierarchy->provision($node, $operationId()));
checkCraft(array_keys($accounts) === ['budget'] && $beforeProvision['rate_bps'] === 1500 && $hierarchy->current($node)['rate_bps'] === 1500, 'a new object has one account and inherits the same world rate before and after provisioning');
$wallet = fn() => Money::parse((string)(new Query())->select('credit')->from('persone')->where(['user_id' => 9002])->scalar($db));
$before = $total(); $personal = $wallet();
$tx = $db->beginTransaction();
$pay('1.0001');
$tx->rollBack();
checkCraft($before === $total() && $wallet()->compare($personal) === 0, 'rolling back the purchase rolls back the wallet and the full chain');
$set($policy, $parent, 1000);
$start = $balance($gardenId);
for ($i = 0; $i < 10; $i++) $pay('0.0001');
checkCraft($balance($gardenId)->compare($start->add(Money::parse('0.0009'))) === 0, 'splitting tiny sales preserves fractional deductions');
$economy = new \common\modules\world\modules\economy\models\domain\NodeEconomy($db, $flags);
$grants = new \common\modules\world\modules\economy\models\domain\BudgetGrants($db, $flags);
$quoteCount = (new Query())->from('game_quote')->count('*', $db);
$input = ['node_id' => $parent, 'amount' => '5.0000', 'purpose' => 'Прямой взнос'];
$walletBefore = $wallet(); $start = $balance($parent);
$key = bin2hex(random_bytes(16));
$funded = $economy->invest(9002, $key, $input);
checkCraft($funded === $economy->invest(9002, $key, $input) && $wallet()->compare($walletBefore->subtract(Money::parse('5'))) === 0
    && $balance($parent)->compare($start->add(Money::parse('5'))) === 0, 'direct contribution debits the wallet exactly once after a retry');
$targets = array_column($economy->view(9001, $parent, 1, true)['grant_targets'], null, 'id');
checkCraft(isset($targets[$node]) && $targets[$node]['parent_id'] === null && !isset($targets[$parent]), 'recipient list contains the owned child and excludes the source');
checkCraft(!$economy->view(9002, $parent, 1, true)['grant_targets'], 'another user cannot enumerate grant recipients');
$grant = ['source_node_id' => $parent, 'destination_node_id' => $node, 'amount' => '3.0000', 'purpose' => 'На развитие'];
$key = bin2hex(random_bytes(16)); $start = $balance($node);
$paid = $grants->execute(9001, $key, $grant);
checkCraft($paid === $grants->execute(9001, $key, $grant) && $balance($node)->compare($start->add(Money::parse('3'))) === 0
    && (new Query())->from('game_quote')->count('*', $db) === $quoteCount, 'transfer from the active recipient selection needs no quote and pays exactly once');
$nested = $db->transaction(fn() => $tree->create(['code' => 'grant-fixture-house', 'slug' => 'grant-fixture-house', 'name' => 'Nested house',
    'node_type' => 'BUILDING', 'parent_id' => $node, 'owner_user_id' => 9001, 'visibility' => 'private'], ['building_kind' => 'house', 'operational_status' => 'active']));
$db->transaction(fn() => $hierarchy->provision((int)$nested['id'], $operationId()));
$targets = array_column($grants->targets(9001, $parent), null, 'id');
checkCraft($targets[$nested['id']]['parent_id'] === $node, 'eligible nested budget is attached to its own branch');
try {
    $grants->execute(9001, bin2hex(random_bytes(16)), array_merge($grant, ['amount' => '900000.0000']));
    throw new RuntimeException('Overspending was accepted');
} catch (GameError $e) { checkCraft($e->reason === 'INSUFFICIENT_BUDGET', 'one-click grant still verifies available funds'); }
echo "Unified budget checks passed.\n";
