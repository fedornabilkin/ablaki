<?php

use common\modules\world\models\domain\{WorldComponent, WorldVisitor};
use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\CanonicalJson;
use yii\db\{Connection, Query};

/** Reconcile the actual wire tree with independent single-account responses on this small fixture. */
final class FixtureBudgetVisitor implements WorldVisitor
{
    public array $parents = [];

    public function __construct(private readonly array $accounts) {}

    public function visit(WorldComponent $component): array
    {
        $row = $component->record();
        $id = $row['id'];
        $account = $this->accounts[$id] ?? null;
        if (!$account || array_key_exists($id, $this->parents)
            || $row['budget'] !== $account->amount || $row['available'] !== $account->available) {
            throw new RuntimeException("Unexpected, repeated or inconsistent budget #$id");
        }
        $this->parents[$id] = null;
        $amount = Money::parse($account->amount);
        $reserved = Money::parse($account->reserved);
        foreach ($component->children() as $child) {
            [$balance, $hold] = $child->accept($this);
            $this->parents[$child->record()['id']] = $id;
            $amount = $amount->add($balance);
            $reserved = $reserved->add($hold);
        }
        return [$amount, $reserved];
    }
}

/** Last case in the disposable world. Each HTTP read starts its own snapshot. */
function checkFinanceBranches(Connection $db, int $city, int $site, int $house): void
{
    $nodes = (new Query())->select(['id', 'code'])->from('world_node')->indexBy('code')->column($db);
    $empty = (int)$nodes['fixture-site'];
    $garden = (int)$nodes['fixture-garden'];
    $bed = (int)$nodes['fixture-bed-1'];
    $foreign = (int)$nodes['fixture-house'];
    $hierarchy = new EconomyHierarchy($db);
    $update = static fn(string $table, $id, array $fields) => $db->createCommand()->update($table, $fields, ['id' => $id])->execute();
    $update('world_node', $city, ['owner_user_id' => 9001]);
    $update('world_node', $house, ['name' => 'Контрольный дом']);
    $update('world_node', [$foreign, $nodes['fixture-warehouse']], ['owner_user_id' => 9004]);
    $db->createCommand()->update('world_node', ['owner_user_id' => 9004],
        ['and', ['parent_id' => $garden], ['<>', 'id', $bed]])->execute();
    $balances = [$city => '10', $site => '2', $house => '3', $empty => '0', $garden => '4', $bed => '0.0001'];
    foreach ($balances + [$foreign => '99', $nodes['fixture-room'] => '88'] as $id => $amount) {
        $update('economy_account', $hierarchy->accounts($id)['budget']['id'], ['amount' => $amount, 'reserved' => $id === $house ? 1 : 0]);
    }
    $economy = static fn(int $id) => worldRead("nodes/$id/economy", 'craft-test', ['include' => 'budget_tree']);
    $report = static fn(int $id, array $filter = []) => worldRead("nodes/$id/finance-hierarchy", 'craft-test', $filter);
    $targetIds = static function (object $view): array {
        $rows = FixtureNavigationVisitor::rows($view->budget_tree);
        return array_merge(array_keys(array_filter($rows, static fn($row) => $row->can_receive)), array_column($view->other_recipients, 'id'));
    };
    $before = $economy($city);
    economyCheck($report($site)->balances->budget->amount === '5.0000' && $targetIds($economy($garden)) === [$bed],
        'the house initially contributes to its campsite and is outside the garden');

    // Publish a new financial link without moving the house or editing the old revision.
    $old = $hierarchy->current($house)['history_id'];
    $rule = (new Query())->from('economy_parent_history')->where(['id' => $old])->one($db);
    $update('economy_parent_history', $old, ['effective_to' => time()]);
    unset($rule['id']);
    $rule['revision']++;
    $rule['parent_subject_id'] = $hierarchy->accounts($garden)['budget']['subject_id'];
    $rule['effective_from'] = time();
    $db->createCommand()->insert('economy_parent_history', $rule)->execute();
    $db->createCommand()->update('economy_parent_rule', ['history_id' => $db->getLastInsertID(), 'revision' => $rule['revision']],
        ['subject_id' => $rule['subject_id']])->execute();

    $view = $economy($city);
    $accounts = [];
    foreach ($balances as $id => $amount) $accounts[$id] = worldRead("objects/$id/budget", 'craft-test');
    $visitor = new FixtureBudgetVisitor($accounts);
    [$total, $reserved] = FixtureNavigationVisitor::branch($view->budget_tree)->accept($visitor);
    $map = [$city => null, $site => $city, $house => $site, $empty => $city, $garden => $empty, $bed => $garden];
    $targets = $targetIds($view);
    sort($targets);
    $expected = [$site, $house, $empty, $garden, $bed];
    sort($expected);
    economyCheck($visitor->parents == $map && $view->budget_tree == $before->budget_tree
        && $view->other_recipients === [] && $targets === $expected
        && $total->decimal() === '19.0001' && $reserved->decimal() === '1.0000',
        'the owned map keeps the zero intermediary, counts each account once and stops at another owner');
    $financial = $report($city);
    $links = array_column($financial->items, 'parent_node_id', 'id');
    economyCheck($links == array_replace($map, [$house => $garden, $garden => $city]) && $financial->node_count === 6
        && $financial->balances->budget->amount === $total->decimal() && $financial->balances->budget->reserved === $reserved->decimal()
        && $report($site)->balances->budget->amount === '2.0000' && FixtureNavigationVisitor::rows($economy($site)->budget_tree)[$house]->budget === '3.0000'
        && $economy($house)->collection_rule->parent_node_id === $garden,
        'financial membership follows the new recipient while collection still follows placement');
    $filtered = $report($garden, ['q' => 'Контрольный дом']);
    $page = $report($garden, ['page' => 2]);
    $external = $economy($garden);
    economyCheck(array_column($filtered->items, 'id') === [$house] && $page->items === []
        && $filtered->balances == $page->balances && $filtered->balances->budget->amount === '7.0001'
        && $targetIds($external) === [$bed, $house] && $external->budget_tree->children[0]->budget === '0.0001',
        'search and paging only select rows and the external grant target does not inflate the physical branch');

    require_once __DIR__ . '/world-grant-api-cases.php';
    checkBudgetGrants($db, $city, $house, $garden);

    $path = "v1/world/nodes/$city/budget-collect";
    foreach ([[1, '2.0000', 1], [2, '6.0000', 2], ['first_two', '8.0000', 3], ['all', '8.0001', 4]] as [$level, $expected, $count]) {
        [$status, , $quote] = fixtureApiRequest('POST', "$path-preview", 'craft-test', [], ['level' => $level]);
        economyCheck($status === 200 && $quote->terms->amount === $expected && $quote->terms->count === $count
            && $quote->terms->level === $level && $quote->terms->node_id === $city && $quote->terms->currency === 'Cr',
            "collection level $level excludes reserves and empty accounts");
    }
    $collect = static fn(object $quote, string $key, int|string $level = 'all') => fixtureApiRequest('POST', $path, 'craft-test', [], [
        'level' => $level, 'request_key' => $key, 'quote_id' => $quote->quote_id, 'expected_revisions' => (array)$quote->expected_revisions,
    ]);
    // The old quotes are hashed in account order, independent of tree traversal, depth and display names.
    $lines = [];
    foreach ([$site, $house, $garden, $bed] as $node) {
        $account = $hierarchy->accounts($node)['budget'];
        $lines[(int)$account['id']] = ['node_id' => $node, 'account_id' => (int)$account['id'],
            'revision' => (int)$account['revision'], 'amount' => $accounts[$node]->available];
    }
    ksort($lines, SORT_NUMERIC);
    $destination = $hierarchy->accounts($city)['budget'];
    economyCheck($quote->terms->destination_id === (int)$destination['id']
        && $quote->expected_revisions->{'account:' . $destination['id']} === (int)$destination['revision']
        && $quote->terms->plan_hash === hash('sha256', CanonicalJson::encode(array_values($lines))),
        'collection preserves the v1 source fingerprint and destination revision');
    $source = $hierarchy->accounts($house)['budget'];
    $snapshot = static fn() => (new Query())->select(['id', 'amount', 'reserved', 'revision'])->from('economy_account')
        ->where(['id' => [...array_keys($lines), $destination['id']]])->orderBy('id')->all($db);
    foreach ([
        ['source', $source, ['revision' => $source['revision'] + 1], 'COLLECTION_CHANGED'],
        ['reserve', $source, ['reserved' => '1.0001'], 'COLLECTION_CHANGED'],
        ['destination', $destination, ['revision' => $destination['revision'] + 1], 'REVISION_CHANGED'],
    ] as [$case, $account, $changes, $reason]) {
        $update('economy_account', $account['id'], $changes);
        $before = $snapshot();
        [$status, , $error] = $collect($quote, "fixture-stale-collection-$case");
        economyCheck($status === 409 && $error->code === $reason && $before === $snapshot()
            && (new Query())->from('game_quote')->where(['id' => $quote->quote_id, 'operation_id' => null])->exists($db),
            "changed $case invalidates the plan without any partial transfer");
        $update('economy_account', $account['id'], array_intersect_key($account, $changes));
    }
    $update('world_node', $house, ['owner_user_id' => 9004]);
    [$status, , $error] = $collect($quote, 'fixture-stale-owner');
    $hidden = $economy($house);
    economyCheck($status === 409 && $error->code === 'COLLECTION_CHANGED' && $targetIds($economy($garden)) === [$bed]
        && $report($garden, ['q' => 'Контрольный дом'])->_meta->totalCount === 0 && $report($garden)->balances->budget->amount === '4.0001'
        && $hidden->balances === null && $hidden->budget_tree === null && $hidden->other_recipients === []
        && !isset(FixtureNavigationVisitor::rows($economy($city)->budget_tree)[$house]),
        'loss of ownership removes the target, balances and search result and invalidates the quote');
    $update('world_node', $house, ['owner_user_id' => 9001]);
    [, , $quote] = fixtureApiRequest('POST', "$path-preview", 'craft-test', [], ['level' => 'all']);
    [$status, , $receipt] = $collect($quote, 'fixture-full-collection');
    [$replay, , $retry] = $collect($quote, 'fixture-full-collection');
    [$conflict, , $different] = $collect($quote, 'fixture-full-collection', 1);
    [$used, , $another] = $collect($quote, 'fixture-other-browser');
    $operation = ['operation_id' => $receipt->operation_id];
    economyCheck($replay === 200 && (array)$retry === (array)$receipt,
        'retry returns the original receipt with the same operation, order and time');
    economyCheck($conflict === 409 && $different->code === 'REQUEST_KEY_REUSED' && $used === 409 && $another->code === 'QUOTE_ALREADY_USED'
        && $receipt->count === 4 && $receipt->changed_node_ids === [$city, ...array_column($lines, 'node_id')]
        && (int)(new Query())->from('economy_transfer')->where($operation + ['kind' => 'budget_collection'])->count('*', $db) === 4
        && (int)(new Query())->from('game_outbox')->where($operation + ['event_type' => 'world.economy.budget-collected'])->count('*', $db) === 1,
        'another payload or browser cannot reuse a collection, one entry per source and one event remain');
    $after = $economy($city);
    $remaining = FixtureNavigationVisitor::rows($after->budget_tree)[$house];
    economyCheck($status === 200 && $receipt->amount === '8.0001'
        && $after->balances->budget === '18.0001' && $remaining->budget === '1.0000'
        && $remaining->available === '0.0000' && $report($city)->balances->budget->amount === '19.0001',
        'retrying collection leaves exactly the reserve and conserves the total');
}
