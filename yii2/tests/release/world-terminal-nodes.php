<?php
/** Disposable fixtures: terminal structure, inherited finance and legacy money migration. */
require __DIR__ . '/world-cohort-presence.php';

use common\modules\world\models\{Node, NodeFactory, NodeTemplate, TemplateSearch};
use common\modules\world\models\domain\{CommonNodePolicy, PlacementProvisioner, WorldAccessPolicy, WorldQuery};
use common\modules\world\modules\economy\models\Account;
use common\modules\world\modules\economy\models\domain\{BudgetSpending, EconomyHierarchy, LeafFinanceMigration, NodeEconomy, NodeFinanceReport};
use common\modules\world\modules\economy\value\Money;
use yii\db\Query;

$counts = static fn() => array_map(static fn($table) => (new Query())->from($table)->count('*', $db),
    ['economy_subject', 'economy_account', 'economy_transfer']);
$beforeRead = $counts();
$finance = new NodeEconomy($db, $flags);
$report = new NodeFinanceReport($db, $flags);
$ownerCard = (new WorldQuery($db, new WorldAccessPolicy($freshUser)))->node($siteId);
$adminCard = (new WorldQuery($db, new WorldAccessPolicy(9001, true)))->node($siteId);
$financeAllowed = static fn($card) => array_column($card['actions'], 'allowed', 'code')['finance'];
economyCheck($ownerCard['owned_by_me'] && $financeAllowed($ownerCard), 'owner has a budget action');
economyCheck($adminCard['permissions']['manage'] && !$adminCard['owned_by_me'] && !$financeAllowed($adminCard),
    'administration does not grant financial ownership');
$siteBudget = $finance->view($freshUser, $siteId, 1, true);
$otherBudget = $finance->view(9001, $siteId, 1, true);
economyCheck($siteBudget['finance_node_id'] === $siteId && $siteBudget['can_view_finances'] && $siteBudget['balances'] !== null,
    'owner reads the same account as the site card');
economyCheck(!$otherBudget['can_view_finances'] && $otherBudget['balances'] === null && $otherBudget['budget_tree'] === null
    && !$otherBudget['can_grant'] && $otherBudget['can_invest'], 'contributing to a site does not reveal accounts');
$report->view($freshUser, $siteId, 1, '', 'all', 'all');
economyReject(static fn() => $report->view(9001, $siteId, 1, '', 'all', 'all'), 'FINANCE_OWNER_REQUIRED');
economyCheck($counts() === $beforeRead, 'reading the financial card, report and tree creates no accounts or transfers');

$tx = $db->beginTransaction();
try {
    $parent = Node::requireOne($siteId);
    $template = NodeTemplate::requireOne(['code' => 'mini-storage-level-5']);
    $leaf = NodeFactory::create($template, $parent, $freshUser, '', 'terminal-fixture', null, 'constructing');
    $db->createCommand()->update('world_node', ['status' => 'active', 'condition' => $leaf->max_condition], ['id' => $leaf->id])->execute(); $leaf->refresh();
    $id = (int)$leaf->id; $hierarchy = new EconomyHierarchy($db);
    $dto = (new WorldQuery($db, new WorldAccessPolicy($freshUser)))->node($id);
    economyCheck(!$dto['has_finances'] && !$dto['can_contain_nodes'] && !$dto['treasury_enabled'], 'terminal DTO has no finances, treasury or child-object capability');
    economyCheck($dto['permissions']['storage'] && !(new CommonNodePolicy())->permitsChild($leaf->getAttributes()), 'terminal objects retain item ownership but reject object nesting');
    economyCheck((new TemplateSearch())->search([], $id)->getTotalCount() === 0, 'terminal build catalogue is empty');
    // Even an administrator-defined edge cannot bypass the terminal parent policy.
    $db->createCommand()->insert('world_template_parent', ['template_id' => $template->id, 'parent_template_id' => $template->id])->execute();
    economyReject(static fn() => NodeFactory::create($template, $leaf, $freshUser, 'Forbidden', 'terminal-forbidden', null, 'constructing'), 'VALIDATION_FAILED');
    economyCheck($hierarchy->financialNode($id) === $siteId, 'terminal payments resolve to the nearest composite parent');
    economyReject(static fn() => Account::state($id, $freshUser), 'PARENT_BUDGET_REQUIRED');
    economyReject(static fn() => (new NodeEconomy($db, $flags))->obligations($freshUser, $id, 1), 'PARENT_BUDGET_REQUIRED');
    $view = (new NodeEconomy($db, $flags))->view($freshUser, $id);
    economyCheck(!$financeAllowed($dto) && $view['finance_node_id'] === $siteId && !$view['can_view_finances'] && $view['balances'] === null && !$view['can_invest'] && !$view['can_grant'] && !$view['can_pay'], 'terminal finance reads expose no accounts or financial commands');
    $denials = $db->beginTransaction();
    try {
        $db->createCommand()->update('world_node', ['owner_user_id' => 9001], ['id' => $id])->execute();
        economyReject(static fn() => $hierarchy->financialNode($id), 'FINANCIAL_OWNER_MISMATCH');
        $db->createCommand()->update('economy_registry', ['wallet_ready' => 0], ['id' => 1])->execute();
        $unavailable = $finance->view($freshUser, $siteId);
        economyCheck(!$unavailable['wallet_ready'] && !$unavailable['can_invest'] && $unavailable['can_view_finances'],
            'wallet downtime prevents payment but preserves authorised reads');
        economyReject(static fn() => $finance->preview($freshUser, [
            'node_id' => $siteId, 'amount' => '1', 'purpose' => 'fixture',
        ]), 'EXACT_WALLET_NOT_READY');
    } finally { $denials->rollBack(); }
    $operation = bin2hex(random_bytes(16));
    $db->createCommand()->insert('game_operation', ['id' => $operation, 'user_id' => $freshUser, 'type' => 'fixture.terminal', 'created_at' => time()])->execute();
    $automatic = $template->name . ' №' . $id;
    economyCheck($dto['name'] === $automatic && $dto['label'] === $automatic, 'a newly placed unnamed object uses its own ID');
    economyReject(static fn() => $leaf->renameFor($freshUser + 1, 'Чужой', $automatic, $operation), 'OWNER_REQUIRED');
    $leaf->renameFor($freshUser, "  Склад\u{A0}   номер-2 ", $automatic, $operation);
    $named = Node::requireOne($id);
    economyCheck($named->name === 'Склад номер-2' && $named->label === $named->name, 'owner renames a placed node and its map label together');
    economyReject(static fn() => $named->renameFor($freshUser, 'Опоздавшее имя', $automatic, $operation), 'NODE_NAME_CHANGED');
    $named->renameFor($freshUser, '   ', 'Склад номер-2', $operation);
    $leaf->refresh();
    economyCheck($leaf->name === $automatic && (int)$leaf->parent_id === $siteId, 'clearing a name restores the template and ID on the same map cell');
    $db->createCommand()->update('world_node', ['code' => 'build-fixture-rename', 'name' => $template->name, 'label' => $template->name], ['id' => $id])->execute();
    $migration = new m261202_060000_number_default_object_names(['db' => $db]);
    $migration->safeUp();
    $leaf->refresh();
    economyCheck($leaf->name === $automatic, 'existing construction with the old template default receives its ID');
    $revision = $leaf->revision;
    $migration->safeUp();
    $leaf->refresh();
    economyCheck($leaf->revision === $revision, 'repeating the name migration leaves numbered objects untouched');
    $leaf->renameFor($freshUser, 'Мой склад', $automatic, $operation);
    $migration->safeUp();
    economyCheck(Node::requireOne($id)->name === 'Мой склад', 'name migration preserves distinct player names');
    $accounts = $hierarchy->provision($id, $operation);
    economyCheck(!(new Query())->from('economy_subject')->where(['node_id' => $id])->exists($db), 'provisioning a terminal object never creates its own financial subject');
    $placement = (new PlacementProvisioner($db))->interior($leaf);
    (new PlacementProvisioner($db))->openObjectMap($leaf);
    $storage = new \common\modules\world\modules\craft\models\domain\WorldStorage($db, $flags);
    economyCheck(in_array($placement, array_column($storage->list($freshUser, $id)['items'], 'id'), true), 'terminal placement storage remains accessible');
    economyCheck(count($storage->placementOptions($freshUser, $id)['items']) > 0, 'terminal object still offers compatible items for placement');
    $bedItem = (new Query())->from('craft_item')->where(['code' => 'classic-bed'])->one($db);
    $craftStore = new \common\modules\world\modules\craft\models\domain\CraftStorage($db); $craftStore->operationId = $operation;
    $craftStore->move($freshUser, $bedItem, 1);
    $options = $storage->placementOptions($freshUser, $id, ['x' => 0, 'y' => 0]);
    economyCheck(!array_filter($options['items'], static fn($item)=>$item['available']), 'the building reserves its centre against new items');
    $yard = (new Query())->select(['x','y'])->from('world_map_cell')->where(['parent_id'=>$id,'state'=>'open'])
        ->andWhere(['not',['x'=>0,'y'=>0]])->orderBy('id')->one($db);
    economyCheck((bool)$yard,'a terminal yard has an open place on the approach');
    $options = $storage->placementOptions($freshUser, $id, $yard);
    $choice = array_values(array_filter($options['items'], static fn($item) => $item['name'] === $bedItem['name'] && $item['available']))[0];
    $quote = $storage->preview($freshUser, $choice['input']); $key = bin2hex(random_bytes(16));
    $competing = $storage->preview($freshUser, $choice['input']);
    $placed = $storage->transfer($freshUser, $key, $choice['input'], $quote['quote_id'], (array)$quote['expected_revisions']);
    economyCheck($storage->transfer($freshUser, $key, $choice['input'], $quote['quote_id'], (array)$quote['expected_revisions']) === $placed
        && (new Query())->from('craft_inventory')->where(['storage_id' => $placement, 'item_id' => $bedItem['id'], 'item_quantity' => 1])->exists($db),
        'a compatible item is placed in the terminal object exactly once');

    economyReject(static fn()=>$storage->transfer($freshUser, bin2hex(random_bytes(16)), $choice['input'],
        $competing['quote_id'], (array)$competing['expected_revisions']), 'REVISION_CHANGED');
    $afterPlace = $storage->placementOptions($freshUser, $id, $yard);
    economyCheck(!array_filter($afterPlace['items'], static fn($item)=>$item['available']),
        'an installed bed leaves no second destination on that cell');

    // Reproduce real pre-change accounts and a live commitment, not a contribution through new routing.
    $db->createCommand()->insert('economy_subject', ['node_id' => $id, 'created_at' => time()])->execute(); $subject = (int)$db->getLastInsertID();
    $old = [];
    foreach (['budget' => '11.0000', 'treasury' => '7.0000'] as $role => $amount) {
        $db->createCommand()->insert('economy_account', ['subject_id' => $subject, 'role' => $role, 'currency' => 'Cr', 'amount' => $amount, 'reserved' => '0.0000'])->execute();
        $old[$role] = (int)$db->getLastInsertID();
    }
    $spending = new BudgetSpending($db); $hold = $spending->reserve($old['budget'], Money::parse('3'), 'Legacy held work', $operation);
    $total = $npcTotal(); $before = $hierarchy->accounts($siteId);
    (new LeafFinanceMigration($db))->run('terminal-fixture');
    $after = $hierarchy->accounts($siteId);
    foreach (['budget' => '11', 'treasury' => '7'] as $role => $amount) {
        economyCheck(Money::parse((string)$after[$role]['amount'])->compare(Money::parse((string)$before[$role]['amount'])->add(Money::parse($amount))) === 0, 'legacy terminal ' . $role . ' moves intact to the parent');
        economyCheck((new Query())->from('economy_account')->where(['id' => $old[$role], 'amount' => 0, 'reserved' => 0])->exists($db), 'retired terminal account is empty');
    }
    economyCheck((int)$spending->commitment($hold)['account_id'] === (int)$after['budget']['id'] && $npcTotal() === $total, 'migration preserves money and rebinds the live reserved commitment');
    $journal = (new Query())->from('economy_transfer')->orderBy('id')->all($db);
    (new LeafFinanceMigration($db))->run('terminal-fixture');
    economyCheck($hierarchy->accounts($siteId) === $after && (new Query())->from('economy_transfer')->orderBy('id')->all($db) === $journal, 'repeating migration does not transfer twice or rewrite history');
    $spending->release($hold);
    economyCheck(Money::parse((string)$hierarchy->accounts($siteId)['budget']['reserved'])->compare(Money::parse((string)$before['budget']['reserved'])) === 0, 'accepted work can release its migrated reserve from the parent');
} finally { $tx->rollBack(); }
echo "World terminal-node checks passed.\n";
require __DIR__ . '/world-placement-cases.php';
require __DIR__ . '/world-signals.php';
