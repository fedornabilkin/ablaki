<?php
// The enclosing suite supplies a fully migrated disposable world with fixture member 9001.
require_once __DIR__ . '/api-response-contracts.php';
// The same campsite can be read by its member and by a visitor without changing its owner.
final class WorldFixtureIdentity extends CraftIdentity
{
    public function __construct(private readonly int $id) {}
    public static function findIdentityByAccessToken($token, $type = null)
    {
        return match ($token) {
            'craft-test' => new self(9001),
            'fresh-member' => new self(9004),
            default => null,
        };
    }
    public function getId(): int { return $this->id; }
}
new yii\web\Application([
    'id' => 'api', 'basePath' => $yiiRoot . '/api', 'runtimePath' => $app->runtimePath,
    'vendorPath' => $yiiRoot . '/vendor', 'controllerNamespace' => 'api\\controllers',
    'bootstrap' => ['world'], 'container' => $apiConfig['container'],
    'modules' => [
        'user' => $apiConfig['modules']['user'] + ['class' => dektrium\user\Module::class],
        'world' => [
            'class' => common\modules\world\Module::class,
            'flags' => ['world_read' => true, 'world_write' => true, 'storage_v2' => true, 'economy_tick' => true],
        ],
    ],
    'components' => [
        'user' => ['class' => yii\web\User::class, 'identityClass' => WorldFixtureIdentity::class, 'enableSession' => false],
        'db' => $db, 'authManager' => $app->authManager,
        'request' => ['cookieValidationKey' => 'fixture', 'scriptFile' => __FILE__, 'scriptUrl' => '/index.php', 'hostInfo' => 'http://fixture.invalid'],
        'response' => ['class' => FixtureJsonResponse::class],
        'urlManager' => $apiConfig['components']['urlManager'],
        'cache' => ['class' => yii\caching\ArrayCache::class],
    ],
]);
try {
    runApiResponseContracts('world', 'craft-test');
    [$status, , $activity] = fixtureApiRequest('GET', 'v1/world/activity', 'craft-test', ['scope' => 'personal']);
    if ($status !== 200) throw new RuntimeException("Personal activity returned $status");
    checkApiJsonSchema($activity, 'object items:list cursor:integer', 'Personal activity');
    require_once __DIR__ . '/world-read-api-cases.php';
    require_once __DIR__ . '/world-node-api-cases.php';
    require_once __DIR__ . '/notification-api-cases.php';
    require_once __DIR__ . '/object-rename-api-cases.php';
    require_once __DIR__ . '/presence-api-cases.php';
    checkPresenceApiCases($db, 'craft-test', $siteId, $forestId, $freshUser);
    checkObjectRenameApiCases($db, 'craft-test');
    checkNotificationApiCases($db, 'craft-test');
    (new m261202_050000_unified_object_budget(['db' => $db, 'compact' => true]))->up();
    checkWorldNodeViews('craft-test', $siteId, $forestId, false);
    checkWorldPublicFields($db, 'craft-test', $siteId);
    $branch = "v1/world/nodes/$siteId";
    [$status, , $hidden] = fixtureApiRequest('GET', "$branch/economy", 'craft-test', ['include' => 'grant_targets']);
    economyCheck($status === 200 && $hidden->child_balances === null && $hidden->budget_tree === null,
        'the finance API hides the entire budget tree from visitors');
    [$status] = fixtureApiRequest('POST', "$branch/budget-collect-preview", 'craft-test', [], ['level' => 'all']);
    economyCheck($status === 403, 'the finance API denies a visitor a collection quote');
    $db->createCommand()->update('world_node', ['owner_user_id' => 9001], ['id' => [$siteId, $forestId]])->execute();
    checkWorldNodeViews('craft-test', $siteId, $forestId, true);
    checkWorldMemberReads($db, 'craft-test', $siteId);
    checkWorldListPages($db, 'craft-test', $siteId);
    [$status] = fixtureApiRequest('POST', "v1/world/nodes/$forestId/invest", 'craft-test', [], [
        'amount' => '1', 'purpose' => 'Проверка сбора', 'request_key' => 'fixture-collection-fund',
    ]);
    economyCheck($status === 200, 'the child receives the test contribution');
    [$status, , $visible] = fixtureApiRequest('GET', "$branch/economy", 'craft-test', ['include' => 'grant_targets']);
    economyCheck($status === 200 && in_array(1, $visible->child_balances->levels, true)
        && $visible->budget_tree->id === $siteId && $visible->budget_tree->budget === $visible->balances->budget
        && in_array($forestId, array_column($visible->budget_tree->children, 'id'), true),
        'the owner sees the current object and its owned subtree in the finance tab');
    [$status, , $two] = fixtureApiRequest('POST', "$branch/budget-collect-preview", 'craft-test', [], ['level' => 'first_two']);
    economyCheck($status === 200 && $two->terms->level === 'first_two' && $two->terms->amount === $visible->child_balances->available,
        'the API accepts children and grandchildren as a cumulative selection');
    [$status, , $quote] = fixtureApiRequest('POST', "$branch/budget-collect-preview", 'craft-test', [], ['level' => 'all']);
    economyCheck($status === 200 && $quote->terms->amount === $visible->child_balances->available, 'quote matches the free portion');
    [$status, , $receipt] = fixtureApiRequest('POST', "$branch/budget-collect", 'craft-test', [], [
        'level' => 'all', 'request_key' => 'fixture-collection-pay', 'quote_id' => $quote->quote_id,
        'expected_revisions' => (array)$quote->expected_revisions,
    ]);
    economyCheck($status === 200 && $receipt->amount === $quote->terms->amount && in_array($forestId, $receipt->changed_node_ids, true),
        'the finance API transfers quoted funds to the parent');
} finally {
    Yii::$app = $app;
}
