<?php
// The enclosing suite supplies a fully migrated disposable world with fixture member 9001.
require_once __DIR__ . '/api-response-contracts.php';
try {
    require __DIR__ . '/world-api-application.php';
    runApiResponseContracts('world', 'craft-test');
    [$status, , $activity] = fixtureApiRequest('GET', 'v1/world/activity', 'craft-test', ['scope' => 'personal']);
    if ($status !== 200) throw new RuntimeException("Personal activity returned $status");
    checkApiJsonSchema($activity, 'object items:list cursor:integer', 'Personal activity');
    require_once __DIR__ . '/world-read-api-cases.php';
    require_once __DIR__ . '/world-node-api-cases.php';
    require_once __DIR__ . '/world-object-api-cases.php';
    require_once __DIR__ . '/notification-api-cases.php';
    require_once __DIR__ . '/object-rename-api-cases.php';
    require_once __DIR__ . '/presence-api-cases.php';
    checkPresenceApiCases($db, 'craft-test', $siteId, $forestId, $freshUser);
    require_once __DIR__ . '/work-command-api-cases.php';
    require_once __DIR__ . '/mining-api-cases.php';
    require_once __DIR__ . '/mining-locks.php';
    checkMiningLocks($db);
    checkMiningHeartbeat($db, $forestId);
    if ($db->driverName === 'pgsql') {
        require __DIR__.'/camp-survey-update.php';
    } else {
        require_once dirname(__DIR__, 2) . '/console/world-migrations/m261229_080000_camp_survey.php';
        (new m261229_080000_camp_survey(['db' => $db, 'compact' => true]))->up();
    }
    $db->schema->refresh();
    require_once __DIR__ . '/world-command-cases.php';
    (new WorldCommandCases($db, $siteId, $forestId))->run();
    checkObjectRenameApiCases($db, 'craft-test');
    checkNotificationApiCases($db, 'craft-test');
    (new m261202_050000_unified_object_budget(['db' => $db, 'compact' => true]))->up();
    [$status, , $headers] = fixtureApiRequest('GET', 'v1/world/storages', 'fresh-member', ['scope' => 'reachable', 'include_storage_id' => '2147483647']);
    economyCheck($status === 200 && property_exists($headers, 'included') && $headers->included === null, 'absent store returns no embedded contents');
    [$status] = fixtureApiRequest('GET', 'v1/world/storages', 'fresh-member', ['scope' => 'reachable', 'include_storage_id' => '0']);
    economyCheck($status === 422, 'warehouse selection validates ID');
    (new WorldCommandCases($db, $siteId, $forestId))->run(106);
    checkWorldNodeViews('craft-test', $siteId, $forestId, false);
    checkLegacyObjects('craft-test', 'fresh-member', $siteId);
    checkStarterObject($db, $siteId);
    checkWorldPublicFields($db, 'craft-test', $siteId);
    require_once __DIR__ . '/world-family-api-cases.php';
    checkWorldFamilyReads($db, $siteId, $forestId);
    $branch = "v1/world/nodes/$siteId";
    [$status, , $hidden] = fixtureApiRequest('GET', "$branch/economy", 'craft-test', ['include' => 'budget_tree']);
    economyCheck($status === 200 && $hidden->other_recipients === [] && $hidden->budget_tree === null,
        'the finance API hides the entire budget tree from visitors');
    [$status] = fixtureApiRequest('POST', "$branch/budget-collect-preview", 'craft-test', [], ['level' => 'all']);
    economyCheck($status === 403, 'the finance API denies a visitor a collection quote');
    $db->createCommand()->update('world_node', ['owner_user_id' => 9001], ['id' => [$siteId, $forestId]])->execute();
    $outline = [['x' => 0, 'y' => 0], ['x' => 1, 'y' => 0], ['x' => 1, 'y' => 1], ['x' => 0, 'y' => 1]];
    $db->createCommand()->update('world_node', ['footprint_json' => json_encode($outline)], ['id' => $forestId])->execute();
    checkWorldNodeViews('craft-test', $siteId, $forestId, true, $outline);
    $db->createCommand()->update('world_node', ['footprint_json' => null], ['id' => $forestId])->execute();
    checkWorldMemberReads($db, 'craft-test', $siteId);
    checkWorldListPages($db, 'craft-test', $siteId);
    [$status] = fixtureApiRequest('POST', "v1/world/nodes/$forestId/invest", 'craft-test', [], [
        'amount' => '1', 'purpose' => 'Проверка сбора', 'request_key' => 'fixture-collection-fund',
    ]);
    economyCheck($status === 200, 'the child receives the test contribution');
    checkWorldBalanceReads('craft-test', $forestId);
    [$status, , $visible] = fixtureApiRequest('GET', "$branch/economy", 'craft-test', ['include' => 'budget_tree']);
    economyCheck($status === 200 && !property_exists($visible, 'child_balances') && !property_exists($visible, 'grant_targets')
        && $visible->budget_tree->id === $siteId && $visible->budget_tree->budget === $visible->balances->budget
        && in_array($forestId, array_column($visible->budget_tree->children, 'id'), true),
        'the owner sees the current object and its owned subtree in the finance tab');
    [$status, , $two] = fixtureApiRequest('POST', "$branch/budget-collect-preview", 'craft-test', [], ['level' => 'first_two']);
    economyCheck($status === 200 && $two->terms->level === 'first_two' && $two->terms->amount === FixtureNavigationVisitor::rows($visible->budget_tree)[$forestId]->available,
        'the API accepts children and grandchildren as a cumulative selection');
    [$status, , $quote] = fixtureApiRequest('POST', "$branch/budget-collect-preview", 'craft-test', [], ['level' => 'all']);
    economyCheck($status === 200 && $quote->terms->amount === $two->terms->amount, 'quote matches the free portion');
    [$status, , $receipt] = fixtureApiRequest('POST', "$branch/budget-collect", 'craft-test', [], [
        'level' => 'all', 'request_key' => 'fixture-collection-pay', 'quote_id' => $quote->quote_id,
        'expected_revisions' => (array)$quote->expected_revisions,
    ]);
    economyCheck($status === 200 && $receipt->amount === $quote->terms->amount && in_array($forestId, $receipt->changed_node_ids, true),
        'the finance API transfers quoted funds to the parent');
    checkAbsenceApi($db, $siteId, $freshUser);
    require_once __DIR__ . '/world-storage-api-cases.php';
    checkStorageReads($db);
    require_once __DIR__ . '/world-finance-api-cases.php';
    checkFinanceBranches($db, $city, $siteId, $forestId);
} finally {
    Yii::$app = $app;
}
