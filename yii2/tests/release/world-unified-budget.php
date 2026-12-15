<?php
// Upgrade an isolated populated world with an open receipt AND an unpaid deduction.
require __DIR__ . '/world-forum80.php';

use common\modules\world\models\domain\WorldAccessPolicy;
use common\modules\world\modules\economy\models\domain\{BudgetCollection, BudgetRules, BudgetSpending, CollectionPolicy, EconomyHierarchy, HierarchyFinanceReport, NodeFinanceReport, TreasuryLedger};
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
$beforeGrant = $balance($parent);
$lots = static fn() => (new Query())->select(['id', 'remaining_amount'])->from('economy_funding_lot')->orderBy('id')->all($db);
$beforeLots = $lots();
fixtureTrigger($db, 'skip_grant_allocation', 'INSERT', 'economy_grant_allocation', null);
try {
    $grants->execute(9001, $key, $grant);
    throw new LogicException('A grant succeeded without recording its funding allocation.');
} catch (RuntimeException $error) {
    checkCraft($error->getMessage() === 'Budget grant write failed.' && $beforeLots === $lots()
        && $balance($parent)->compare($beforeGrant) === 0 && $balance($node)->compare($start) === 0
        && !(new Query())->from('game_command')->where(['request_key' => $key])->exists($db),
        'a missing grant allocation rolls back both accounts, funding lots and the receipt');
} finally {
    dropFixtureTrigger($db, 'skip_grant_allocation', 'economy_grant_allocation');
}
$paid = $grants->execute(9001, $key, $grant);
checkCraft($paid === $grants->execute(9001, $key, $grant) && $balance($node)->compare($start->add(Money::parse('3'))) === 0
    && (new Query())->from('game_quote')->count('*', $db) === $quoteCount, 'transfer from the active recipient selection needs no quote and pays exactly once');
$nested = $db->transaction(fn() => $tree->create(['code' => 'grant-fixture-house', 'slug' => 'grant-fixture-house', 'name' => 'Nested house',
    'node_type' => 'BUILDING', 'parent_id' => $node, 'owner_user_id' => 9001, 'visibility' => 'private'], ['building_kind' => 'house', 'operational_status' => 'active']));
$db->transaction(fn() => $hierarchy->provision((int)$nested['id'], $operationId()));
$targets = array_column($economy->view(9001, $parent, 1, true)['grant_targets'], null, 'id');
checkCraft($targets[$nested['id']]['parent_id'] === $node, 'eligible nested budget is attached to its own branch');
try {
    $grants->execute(9001, bin2hex(random_bytes(16)), array_merge($grant, ['amount' => '900000.0000']));
    throw new RuntimeException('Overspending was accepted');
} catch (GameError $e) { checkCraft($e->reason === 'INSUFFICIENT_BUDGET', 'one-click grant still verifies available funds'); }

$collection = new BudgetCollection($db, $flags);
$child = (int)$nested['id'];
$fund = fn(int $id, string $value) => $economy->invest(9002, bin2hex(random_bytes(16)),
    ['node_id' => $id, 'amount' => $value, 'purpose' => 'На развитие']);
$fund($child, '1.2345');
$childBudget = (int)$hierarchy->accounts($child)['budget']['id'];
$db->transaction(fn() => $spending->reserve($childBudget, Money::parse('0.25'), 'Стройка', $operationId()));
$summary = fn(int $id) => $economy->view(9001, $id, 1, true)['child_balances'];
checkCraft($summary($node) === ['budget' => '1.2345', 'available' => '0.9845', 'levels' => [1]]
    && $summary($child) === null, 'only a parent shows the descendant total and the free portion, excluding itself');
checkCraft($economy->view(9002, $parent, 1, true)['child_balances'] === null, 'no disclosure of another owner’s child balances');
$tx = $db->beginTransaction();
try {
    // The levy recipient can differ from the physical parent. It must not move this budget.
    $subject = fn(int $id) => (new Query())->select('id')->from('economy_subject')->where(['node_id' => $id])->scalar($db);
    $db->createCommand()->update('economy_parent_history', ['parent_subject_id' => $subject($parent)],
        ['subject_id' => $subject($child), 'effective_to' => null])->execute();
    checkCraft($summary($node) === ['budget' => '1.2345', 'available' => '0.9845', 'levels' => [1]],
        'a different levy recipient must not hide a physical child from the balance');
    $view = $economy->view(9001, $parent, 1, true);
    $branch = array_column($view['budget_tree']['children'], null, 'id')[$node];
    checkCraft($branch['budget'] === $balance($node)->decimal() && $branch['children'][0]['id'] === $child
        && $branch['children'][0]['budget'] === '1.2345' && $branch['children'][0]['available'] === '0.9845',
        'the API returns own amounts at each depth without double counting a nested budget');
    if ($db->driverName === 'pgsql') {
        // PostgreSQL NUMERIC can hold a sum beyond the range of an individual Money.
        $db->createCommand()->update('economy_account', ['amount' => '900000000000000', 'reserved' => '0'],
            ['id' => $hierarchy->accounts($node)['budget']['id']])->execute();
        $db->createCommand()->update('world_node', ['owner_user_id' => 9002], ['id' => $gardenId])->execute();
        checkCraft($summary($parent) === ['budget' => '900000000000001.2345', 'available' => '900000000000000.9845', 'levels' => [1, 2]],
            'a wide branch total keeps the exact fraction and the reservation');
    }
} finally {
    $tx->rollBack();
}
foreach ([null, 0, -1, 33, '2', true] as $invalid) {
    try {
        BudgetCollection::input($parent, $invalid);
        throw new RuntimeException('Invalid collection depth accepted');
    } catch (GameError $e) { checkCraft($e->status === 422, 'invalid depth never falls back to all'); }
}
$all = BudgetCollection::input($parent, 'all');
try {
    $collection->preview(9002, $all);
    throw new RuntimeException('Foreign owner was allowed to collect');
} catch (GameError $e) { checkCraft($e->status === 403, 'only the owner can collect'); }
$confirm = fn(array $payload, array $quote, string $key) => $collection->execute(
    9001, $key, $payload, $quote['quote_id'], (array)$quote['expected_revisions']
);
$second = BudgetCollection::input($parent, 2);
$gardenFree = $balance($gardenId)->subtract(Money::parse('0.5'));
checkCraft($collection->preview(9001, $second)['terms']['amount'] === $gardenFree->add(Money::parse('0.9845'))->decimal(),
    'a garden below an estate without its own account is a second-level budget');
$gardenBudget = (int)$hierarchy->accounts($gardenId)['budget']['id'];
$gardenHold = $db->transaction(fn() => $spending->reserve($gardenBudget, $gardenFree, 'Работы в огороде', $operationId()));
$quote = $collection->preview(9001, $second);
$db->createCommand()->update('world_node', ['owner_user_id' => 9002], ['id' => $node])->execute();
$hiddenBranch = $economy->view(9001, $parent, 1, true);
checkCraft($hiddenBranch['child_balances']['budget'] === $balance($gardenId)->decimal()
    && $hiddenBranch['child_balances']['available'] === '0.0000'
    && !in_array($node, array_column($hiddenBranch['budget_tree']['children'], 'id'), true)
    && !in_array($child, array_column($hiddenBranch['grant_targets'], 'id'), true),
    'a foreign intermediate node hides its entire branch without hiding an unrelated garden');
try {
    $confirm($second, $quote, bin2hex(random_bytes(16)));
    throw new RuntimeException('Collection after change of ownership succeeded');
} catch (GameError $e) { checkCraft($e->reason === 'NO_COLLECTIBLE_FUNDS', 'ownership rechecked at confirmation'); }
$db->createCommand()->update('world_node', ['owner_user_id' => 9001], ['id' => $node])->execute();
$quote = $collection->preview(9001, $second);
$fund($child, '1.0000');
try {
    $confirm($second, $quote, bin2hex(random_bytes(16)));
    throw new RuntimeException('Collection amount changed without consent');
} catch (GameError $e) { checkCraft($e->reason === 'COLLECTION_CHANGED', 'new income requires a fresh calculation'); }
$quote = $collection->preview(9001, $second);
$key = bin2hex(random_bytes(16));
$before = $total();
$oldParent = $balance($parent);
$oldDirect = $balance($node);
$branchTotals = fn() => (new HierarchyFinanceReport($db, $flags))->view(9001, $parent, 1, '')['totals'];
$beforeCollection = $branchTotals();
$paid = $confirm($second, $quote, $key);
checkCraft($paid['amount'] === '1.9845' && $paid['changed_node_ids'] === [$parent, $child]
    && $balance($node)->compare($oldDirect) === 0 && $balance($child)->decimal() === '0.2500'
    && $balance($parent)->compare($oldParent->add(Money::parse('1.9845'))) === 0 && $before === $total(),
    'one exact level credits the parent, preserves reserves and skips the intermediate account');
checkCraft($confirm($second, $quote, $key) === $paid && $summary($node)['available'] === '0.0000',
    'retry returns the same receipt and does not drain a reserve');
$received = (new NodeFinanceReport($db, $flags))->view(9001, $parent, 1, '', 'budget_collection', 'incoming');
$afterCollection = $branchTotals();
checkCraft(array_column($received['items'], 'amount') === [$paid['amount']]
    && $afterCollection['internal_collections'] === Money::parse($beforeCollection['internal_collections'])->add(Money::parse($paid['amount']))->decimal()
    && $afterCollection['ledger_balance'] === $beforeCollection['ledger_balance'],
    'reports show the incoming transfer once and preserve the consolidated balance');
$db->transaction(fn() => $spending->release($gardenHold));
$fund($child, '0.0001');
$quote = $collection->preview(9001, $all);
$before = $total();
$oldParent = $balance($parent);
$available = $summary($parent)['available'];
$key = bin2hex(random_bytes(16));
fixtureTrigger($db, 'reject_collection', 'INSERT', 'economy_transfer', null, "NEW.kind = 'budget_collection' AND NEW.source_account_id = $childBudget");
try {
    $confirm($all, $quote, $key);
    throw new RuntimeException('Ignored collection transfer was accepted');
} catch (RuntimeException $e) {
    checkCraft($e->getMessage() === 'Budget transfer write failed.' && $balance($parent)->compare($oldParent) === 0
        && $balance($node)->compare($oldDirect) === 0 && $summary($parent)['available'] === $available,
        'failure of the last transfer rolls back the entire collection');
} finally {
    dropFixtureTrigger($db, 'reject_collection', 'economy_transfer');
}
$paid = $confirm($all, $quote, $key);
checkCraft($paid['amount'] === $available && $before === $total() && $summary($parent)['available'] === '0.0000'
    && $balance($parent)->compare($oldParent->add(Money::parse($available))) === 0
    && $balance($child)->decimal() === '0.2500' && $balance($gardenId)->decimal() === '0.5000'
    && (int)(new Query())->from('economy_transfer')->where(['operation_id' => $paid['operation_id'], 'kind' => 'budget_collection'])->count('*', $db) === $paid['count'],
    'all levels move once with exact amounts, ledger history and intact holds');
$plot = $db->transaction(fn() => $tree->create(['code' => 'collection-plot', 'slug' => 'collection-plot', 'name' => 'Third level',
    'node_type' => 'PLOT', 'parent_id' => $child, 'owner_user_id' => 9001, 'visibility' => 'private'], ['plot_kind' => 'garden', 'area' => 1]));
$deep = (int)$plot['id'];
$db->transaction(fn() => $hierarchy->provision($deep, $operationId()));
$fund($node, '1.0001');
$fund($child, '2.0002');
$fund($deep, '4.0004');
$two = BudgetCollection::input($parent, 'first_two');
$quote = $collection->preview(9001, $two);
checkCraft($summary($parent)['available'] === '7.0007'
    && $collection->preview(9001, BudgetCollection::input($parent, 1))['terms']['amount'] === '1.0001'
    && $quote['terms']['amount'] === '3.0003' && $quote['terms']['count'] === 2,
    'one, first two and all levels use the same physical branch and ignore reserves');
$paid = $confirm($two, $quote, bin2hex(random_bytes(16)));
checkCraft($paid['amount'] === '3.0003' && $balance($child)->decimal() === '0.2500'
    && $balance($deep)->decimal() === '4.0004' && $summary($parent)['available'] === '4.0004',
    'first two levels collect children and grandchildren without touching deeper accounts');
echo "Unified budget checks passed.\n";
