<?php
/** New balance on the disposable fixture, following the published-terms regressions. */
require __DIR__ . '/world-feedback-food.php';
set_exception_handler(static function (Throwable $error): void { fwrite(STDERR, (string)$error . PHP_EOL); exit(1); });

use common\modules\world\models\{Command, Node, NodeFactory, NodeTemplate};
use common\modules\world\models\domain\{EconomyProfile, EconomyProfilePublisher, EconomyQuota, EconomyRuntime, FurnishingPlacement, HousingBenefits, NpcInfrastructure, NpcMaintenance, PlacementProvisioner, WorldFlags, WorldHousing};
use common\modules\world\modules\economy\models\domain\{EconomyHierarchy, TreasuryLedger};
use common\modules\world\modules\economy\value\Money;
use yii\db\Query;

$candidate = EconomyProfile::load();
EconomyProfile::validate($candidate);
require_once $yiiRoot . '/console/world-migrations/m261204_140000_builder_elixir.php';
$migration = new m261204_140000_builder_elixir(['db' => $db]);
$migration->up(); $migration->up();
$doseRecipe = (new Query())->from('craft_recipe')->where(['code' => \common\modules\world\domain\ConstructionTime::ELIXIR])->one($db);
economyCheck((int)$doseRecipe['cost_credits'] === 1000 && (int)(new Query())->from('craft_recipe_item')->where(['recipe_id' => $doseRecipe['id']])->count('*', $db) === 2,
    'rerunning the elixir migration keeps one paid recipe with two ingredients');
$contract = new \common\modules\world\models\domain\ConstructionSpec($db);
$offer = $contract->publication(['delivery' => 'construction', 'max_condition' => 8000, 'duration_seconds' => 777, 'materials' => [['item_id' => 1, 'quantity' => 1]]]);
economyCheck(!isset($offer['duration_seconds']) && $contract::presentation($offer)['duration_seconds'] === 4800
    && $contract::presentation($offer, 10)['duration_seconds'] === 480, 'contractors derive a new offer from strength and apply world speed once');
economyCheck($contract::presentation(['delivery' => 'construction', 'duration_seconds' => 777])['duration_seconds'] === 60
    && $contract::presentation(['delivery' => 'ready'])['duration_seconds'] === 0, 'historical offers use their default building strength and ready purchases have no construction');

economyCheck($candidate['objects']['drilling-rig']['price_cr'] === '1500.0000' && \common\modules\world\domain\ConstructionTime::profileSeconds($candidate['objects']['drilling-rig']) === 9600, 'rig remains a funded premium goal with 160 minutes of active construction');
economyCheck($candidate['objects']['house']['price_cr'] === '550.0000' && \common\modules\world\domain\ConstructionTime::profileSeconds($candidate['objects']['house']) === 4800, 'house is a reachable premium upgrade above the twenty-credit shelter');
foreach ([0, 21, 2.5, '5'] as $bonus) {
    $invalid = $candidate; $invalid['housing_benefits']['house']['extraction_daily_bonus'] = $bonus;
    try { EconomyProfile::validate($invalid); throw new RuntimeException('Invalid bonus accepted'); }
    catch (InvalidArgumentException $e) { economyCheck(true, 'house bonus rejects invalid quantities'); }
}
foreach ([['reward_cr', '0.0000'], ['target_budget_cr', '1.0000'], ['bot_user_id', 9001], ['settle_public_obligations', 1]] as [$field, $value]) {
    $invalid = $candidate; $invalid['npc'][$field] = $value;
    try { EconomyProfile::validate($invalid); throw new RuntimeException('Invalid NPC policy accepted'); }
    catch (InvalidArgumentException $e) { economyCheck(true, 'NPC profile rejects invalid amounts and identity overrides'); }
}
$publisher = new EconomyProfilePublisher($db);
$beforePublication = $npcTotal();
$acceptedState = static function () use ($db): array {
    $state = [];
    foreach (['persone', 'economy_account', 'world_node', 'world_build', 'world_crop_cycle', 'craft_inventory'] as $table) {
        $state[$table] = (new Query())->from($table)->orderBy('id')->all($db);
    }
    return $state;
};
$beforeState = $acceptedState();
$oldTemplate = NodeTemplate::requireOne(['code' => 'mine']);
$oldTerms = \common\modules\world\models\domain\EconomyConstruction::terms($oldTemplate);
$quote = $publisher->preview($candidate);
$publisher->publish($candidate, $quote['digest'], 9001, 'New balance acceptance');
economyCheck($npcTotal() === $beforePublication, 'publishing the new prices and benefits does not create money');
economyCheck($acceptedState() === $beforeState, 'publication preserves existing construction prices, time, progress, durability, crops, inventories and every wallet');
$newTemplate = NodeTemplate::requireOne(['code' => 'mine']);
economyCheck($newTemplate->worldWorkSeconds() === 2400
    && \common\modules\world\models\domain\EconomyConstruction::terms($newTemplate)['price_cr'] === '90.0000', 'new mine quotes receive the published forty-minute and ninety-credit terms');
economyReject(static fn() => \common\modules\world\models\domain\EconomyConstruction::check($newTemplate, $freshUser, ['terms_digest' => $oldTerms['terms_digest']], false), 'BUILD_TERMS_CHANGED');
$repeatQuote = $publisher->preview($candidate);
economyCheck(!$publisher->publish($candidate, $repeatQuote['digest'], 9001, 'Repeat pacing publication')['changed'] && $acceptedState() === $beforeState, 'repeating publication neither charges players nor rewrites accepted terms');
$policy = (new NpcInfrastructure($db))->policy();
economyCheck($policy['reward_cr'] === '2.0000' && $policy['target_budget_cr'] === '90.0000' && $policy['idle_budget_cr'] === '0.0000', 'NPC wages and buffers come from the published profile');
economyCheck(\common\modules\world\models\domain\HiredExtraction::rates(Node::requireOne(['code' => 'npc-bot-mine']))['reward_cr'] === '4.0000', 'NPC drilling work pays four existing credits per batch');

$tx = $db->beginTransaction();
try {
    // A separate finite fixture wallet; subsequent operations must conserve it exactly.
    $db->createCommand()->update('persone', ['credit' => '1000.0000'], ['user_id' => $npcUser])->execute();
    $before = $npcTotal(); $private = $npcPrivate();
    $protected = (new Query())->from('economy_spending_commitment')->orderBy('id')->all($db);
    Command::run(9001, bin2hex(random_bytes(16)), 'fixture.balance.circulation', [], static function ($operation) use ($db, $policy, $npcUser) {
        (new TreasuryLedger($db))->receivePersonalPayment($npcUser, (int)$policy['city_node_id'], Money::parse('100'), $operation, 'Finite public receipt');
        (new NpcMaintenance($db))->refresh($policy, $operation);
        return [];
    });
    $pending = (new Query())->from(['o' => 'economy_obligation'])->innerJoin(['a' => 'economy_account'], 'a.id=o.budget_account_id')
        ->innerJoin(['s' => 'economy_subject'], 's.id=a.subject_id')->innerJoin(['n' => 'world_node'], 'n.id=s.node_id')
        ->where(['n.owner_user_id' => $npcUser, 'n.root_id' => $policy['world_id'], 'n.node_type' => ['WORLD','REGION','SETTLEMENT'], 'o.status' => 'pending'])->count('*', $db);
    economyCheck((int)$pending === 0 && $npcTotal() === $before && $npcPrivate() === $private, 'public taxes return to circulation without money issuance or private withdrawals');
    economyCheck($protected === (new Query())->from('economy_spending_commitment')->orderBy('id')->all($db), 'non-tax protected reserves survive NPC maintenance unchanged');
} finally { $tx->rollBack(); }

$tx = $db->beginTransaction();
try {
    $fixtures = Command::run($freshUser, bin2hex(random_bytes(16)), 'fixture.balance.homes', [], static function ($operation) use ($db, $freshUser, $siteId) {
        $ids = [];
        foreach (['shelter' => 'starter-shelter', 'house-a' => 'house', 'house-b' => 'house'] as $key => $code) {
            $node = NodeFactory::create(NodeTemplate::requireOne(['code' => $code]), Node::requireOne($siteId), $freshUser, $key, 'balance-' . $key, null, 'constructing');
            $db->createCommand()->update('world_node', ['status' => 'active', 'operational_status' => 'active', 'condition' => $node->max_condition], ['id' => $node->id])->execute(); $node->refresh();
            $storage = (new PlacementProvisioner($db))->interior($node);
            $db->createCommand()->insert('world_build', ['node_id' => $node->id, 'parent_id' => $siteId, 'owner_user_id' => $freshUser, 'required_seconds' => 60, 'worked_seconds' => 60, 'labor_budget' => '0.0000', 'materials_json' => '{}', 'status' => 'completed', 'revision' => 1, 'created_at' => time(), 'finished_at' => time()])->execute();
            $bed = (new Query())->select('id')->from('craft_item')->where(['code' => 'classic-bed'])->scalar($db);
            $db->createCommand()->insert('craft_inventory', ['user_id' => $freshUser, 'item_id' => $bed, 'item_quantity' => 1, 'storage_id' => $storage, 'slot' => 1, 'revision' => 1])->execute();
            FurnishingPlacement::synchronize($db, [$node->id], $operation);
            $ids[$key] = (int)$node->id;
        }
        return $ids;
    });
    $housing = new WorldHousing($db, new WorldFlags($db, $app->getModule('world')));
    $lodge = static function (string $key) use ($housing, $freshUser, $fixtures) {
        $input = ['node_id' => $fixtures[$key], 'replace_current' => true];
        $quote = $housing->preview($freshUser, $input, 'lodge');
        $housing->execute($freshUser, bin2hex(random_bytes(16)), $input, $quote['quote_id'], (array)$quote['expected_revisions'], 'lodge');
    };
    $lodge('shelter');
    economyCheck(EconomyQuota::state($db, $freshUser, 'extraction_daily')['maximum'] === 20, 'bed in a shelter does not grant the premium home bonus');
    $lodge('house-a');
    $quota = EconomyQuota::state($db, $freshUser, 'extraction_daily');
    economyCheck($quota['maximum'] === 25, 'one occupied house grants five extra daily batches');
    $consumeKey = bin2hex(random_bytes(16));
    $consume = static function ($operation) use ($db, $freshUser, $quota) {
        if ($quota['remaining']) EconomyQuota::consume($db, $freshUser, 'extraction_daily', $quota['remaining'], $operation);
        return EconomyQuota::state($db, $freshUser, 'extraction_daily');
    };
    $quota = Command::run($freshUser, $consumeKey, 'fixture.balance.quota', [], $consume);
    economyCheck($quota['remaining'] === 0 && Command::run($freshUser, $consumeKey, 'fixture.balance.quota', [], $consume) === $quota, 'premium batches are consumed once and obey the shared daily limit');
    $quota = EconomyQuota::state($db, $freshUser, 'extraction_daily');
    $lodge('house-b');
    // Compare both snapshots at the same time; server_time itself is not a bonus.
    economyCheck(EconomyQuota::state($db, $freshUser, 'extraction_daily', $quota['server_time']) === $quota, 'a second house cannot stack bonuses or reset used batches');
    $lodge('shelter');
    $withoutBonus = EconomyQuota::state($db, $freshUser, 'extraction_daily');
    economyCheck($withoutBonus['maximum'] === 20 && $withoutBonus['used'] === 25 && $withoutBonus['remaining'] === 0, 'leaving the house cannot refund already-used premium batches');
    $lodge('house-b');
    economyCheck(EconomyQuota::state($db, $freshUser, 'extraction_daily')['remaining'] === 0, 'returning home on the same day does not restore quota');
    $db->createCommand()->update('world_node', ['condition' => 0], ['id' => $fixtures['house-b']])->execute();
    economyCheck(HousingBenefits::extractionBonus($db, $freshUser, $candidate) === 0, 'a broken occupied house loses its bonus');
    $db->createCommand()->update('world_node', ['condition' => 100, 'owner_user_id' => 9002], ['id' => $fixtures['house-b']])->execute();
    economyCheck(HousingBenefits::extractionBonus($db, $freshUser, $candidate) === 0, 'foreign housing cannot grant the ownership bonus');
    $db->createCommand()->update('world_node', ['owner_user_id' => $freshUser], ['id' => $fixtures['house-b']])->execute();
    $storage = (new Query())->select('id')->from('craft_storage')->where(['node_id' => $fixtures['house-b'], 'kind' => 'placement'])->scalar($db);
    $db->createCommand()->delete('craft_inventory', ['storage_id' => $storage])->execute();
    economyCheck(HousingBenefits::extractionBonus($db, $freshUser, $candidate) === 0, 'an empty house cannot retain the bed benefit');
} finally { $tx->rollBack(); }
$tx = $db->beginTransaction();
try {
    $intro = (new Query())->select('r.*')->from(['r' => 'world_crop_revision'])->innerJoin(['c' => 'world_crop'], 'c.id=r.crop_id')
        ->where(['c.code' => 'starter-carrot', 'r.status' => 'published'])->one($db);
    \common\modules\world\models\domain\IntroCropPolicy::requireAvailable($db, $freshUser, $intro);
    $bed = (int)(new Query())->select('node_id')->from('world_bed')->orderBy('node_id')->scalar($db);
    foreach (['harvested', 'cleared', 'withered'] as $status) {
        \common\modules\world\models\Command::run($freshUser, bin2hex(random_bytes(16)), 'fixture.intro-crop', [], static function ($op) use ($db, $bed, $freshUser, $intro, $status) {
            $db->createCommand()->insert('world_crop_cycle', ['bed_id' => $bed, 'owner_user_id' => $freshUser,
                'crop_revision_id' => $intro['id'], 'operation_id' => $op, 'status' => $status, 'planted_at' => time() - 1200,
                'ready_at' => time(), 'terms_json' => '{}'])->execute();
            return [];
        }, true);
    }
    economyReject(static fn() => \common\modules\world\models\domain\IntroCropPolicy::requireAvailable($db, $freshUser, $intro), 'INTRO_CROP_COMPLETED');
    \common\modules\world\models\domain\IntroCropPolicy::requireAvailable($db, $npcUser, $intro);
    \common\modules\world\models\domain\IntroCropPolicy::requireAvailable($db, $freshUser, ['config_json' => '{}']);
    economyCheck(true, 'intro crop limit counts completed and abandoned sowings per user, preserving uncapped legacy revisions');
} finally { $tx->rollBack(); }
echo "World balance checks passed.\n";
