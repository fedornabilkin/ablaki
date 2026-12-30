<?php

use common\modules\world\models\Membership;
use common\modules\world\models\domain\Casino;
use yii\db\Connection;
use yii\db\Query;

function worldRead(string $path, ?string $token, array $query = []): object
{
    [$status, , $json] = fixtureApiRequest('GET', 'v1/world/' . $path, $token, $query);
    if ($status !== 200 || !is_object($json)) throw new RuntimeException("GET $path returned $status " . ($json->code ?? ''));
    return $json;
}

function checkWorldListPages(Connection $db, string $token, int $site): void
{
    $lists = [
        "nodes/$site/demolitions" => ['node_id', 'items', '_meta'],
        'equipment/1/wear' => ['instance_id', 'name', 'storage_id', 'storage_kind', 'return_node_id',
            'durability', 'max_durability', 'exposure_class', 'daily_wear', 'items', '_meta', 'server_time'],
        'crops' => ['items', '_meta'],
        'professions' => ['items', '_meta', 'server_time'],
        'achievements' => ['items', '_meta'],
    ];
    // FinanceReadSnapshot needs a top-level transaction. Remove only our own fixture rows.
    $codes = [];
    try {
        for ($i = 1; $i <= 21; ++$i) {
            $code = 'fixture_page_' . $i;
            $db->createCommand()->insert('achievement', ['name' => $code, 'code' => $code])->execute();
            $codes[] = $code;
        }
        foreach ($lists as $path => $keys) {
            $query = match ($path) {
                'professions' => ['q' => 'explorer'],
                'achievements' => ['q' => 'fixture_page_', 'status' => 'missing'],
                default => [],
            };
            $first = worldRead($path, $token, $query);
            $total = $first->_meta->totalCount;
            $last = intdiv($total + 19, 20);
            $ids = [];
            foreach (array_unique([1, max(1, $last), $last + 1]) as $number) {
                $page = $number === 1 ? $first : worldRead($path, $token, $query + ['page' => $number]);
                $expected = ['totalCount' => $total, 'pageCount' => $last, 'currentPage' => $number, 'perPage' => 20];
                economyCheck(array_keys((array)$page) === $keys && (array)$page->_meta === $expected
                    && is_int($total) && is_array($page->items)
                    && count($page->items) === max(0, min(20, $total - 20 * ($number - 1))),
                    "$path preserves its envelope and page $number");
                array_push($ids, ...array_column($page->items, 'id'));
            }
            if ($path === 'achievements') {
                $ordered = array_map('intval', (new Query())->select('id')->from('achievement')
                    ->where(['code' => $codes])->orderBy(['id' => SORT_DESC])->column($db));
                economyCheck($total === 21 && $ids === $ordered, 'the last achievement keeps its place across the page boundary');
            } elseif ($path === 'crops' && $total > 0) {
                $crop = $first->items[0];
                $code = (new Query())->select('code')->from('craft_item')->where(['id' => $crop->yield_item_id])->scalar($db);
                economyCheck($crop->item_code === $code, 'crop card depicts the harvest rather than the seeds');
            } elseif ($path === 'professions') {
                economyCheck($total === 1 && $first->items[0]->code === 'explorer' && !$first->items[0]->enrolled,
                    'profession search preserves the unenrolled result');
            }
            [$invalid] = fixtureApiRequest('GET', 'v1/world/' . $path, $token, ['page' => 0]);
            economyCheck($invalid === 422, "$path rejects page zero");
        }
        $empty = worldRead('crops', $token, ['q' => 'no_such_fixture_crop']);
        economyCheck($empty->items === [] && (array)$empty->_meta === [
            'totalCount' => 0, 'pageCount' => 0, 'currentPage' => 1, 'perPage' => 20,
        ], 'no matches yield zero pages and an empty list');
    } finally {
        $db->createCommand()->delete('achievement', ['code' => $codes])->execute();
    }
}

function checkWorldPublicFields(Connection $db, string $token, int $site): void
{
    $square = worldRead('square', null);
    economyCheck(array_keys((array)$square) === ['id', 'name', 'city_id', 'city_name']
        && is_int($square->id) && is_int($square->city_id) && is_string($square->name) && is_string($square->city_name)
        && $square == worldRead('square', $token), 'guests and members see only the public square reference');

    $statistics = worldRead("nodes/$site/statistics", $token);
    economyCheck(array_keys((array)$statistics) === ['items'] && count($statistics->items) > 0, 'statistics contain only aggregates');
    $counts = array_column($statistics->items, 'count', 'type');
    ksort($counts);
    economyCheck($counts === ['CHEST' => 1, 'PLOT' => 2], 'statistics exclude the archived building and its bed');
    foreach ($statistics->items as $item) {
        economyCheck(array_keys((array)$item) === ['type', 'count'] && is_string($item->type)
            && is_int($item->count) && $item->count > 0, 'only type and count are public in statistics');
    }

    [$status, , $refusal] = fixtureApiRequest('GET', "v1/world/nodes/$site/campsite", $token);
    economyCheck($status === 403 && $refusal->code === 'CAMPSITE_OWNER_REQUIRED'
        && !array_intersect(['node', 'wallet_credit', 'supplies', 'storages', 'actions', 'links'], array_keys((array)$refusal)),
        'a visitor cannot read the private starter campsite summary');
    foreach ([$token, 'fresh-member'] as $member) {
        $actions = worldRead("nodes/$site/actions", $member);
        $card = worldRead("nodes/$site", $member);
        $owner = $member === 'fresh-member';
        $keys = $owner ? ['node_id', 'items', 'server_time'] : ['items'];
        economyCheck(array_keys((array)$actions) === $keys && $actions->items
            && (!$owner || ($actions->node_id === $site && is_int($actions->server_time)))
            && json_encode($actions->items) === json_encode($card->actions), 'actions agree with the same player’s card');
        if ($owner) {
            $summary = worldRead("nodes/$site/campsite", $member);
            checkApiJsonSchema($summary, 'object node:object links:object actions:list', 'campsite');
            $reference = (array)$summary->node;
            unset($reference['actions']);
            $expected = (array)$card;
            unset($expected['actions']);
            economyCheck(json_encode($reference) === json_encode($expected) && $card->id === $site
                && $summary->links->shelter === "/v1/world/nodes/$site/shelter"
                && json_encode($summary->actions) === json_encode($card->actions)
                && in_array('supplies.gather', array_column($card->actions, 'code'), true)
                && !in_array('supplies.gather', array_column($summary->node->actions, 'code'), true),
                'the starter site reference matches the card but only the owner action list offers supplies');
        } else {
            economyCheck(!in_array('supplies.gather', array_column($card->actions, 'code'), true),
                'a public card does not offer starter supplies');
        }
        foreach ($actions->items as $action) {
            $fields = ['code', 'allowed', 'reasons'];
            if ($owner && $action->code !== 'open') {
                array_push($fields, 'preview', 'execute');
                if (isset($action->payload)) $fields[] = 'payload';
            }
            if (array_keys((array)$action) !== $fields || !is_bool($action->allowed) || !is_string($action->code)
                || !is_array($action->reasons)) throw new RuntimeException('Unexpected action fields');
            foreach ($action->reasons as $reason) {
                if (array_keys((array)$reason) !== ['code', 'message']) throw new RuntimeException('Unexpected refusal fields');
            }
        }
    }

    foreach (['garden' => 'settlement_id:integer',
        'nights' => 'enabled:boolean', 'shelter' => 'claimed:boolean'] as $path => $fields) {
        checkApiJsonSchema(worldRead("nodes/$site/$path", 'fresh-member'), "object $fields", $path);
    }

    checkBuildingReads($db, $token, $square->city_id);
}

function checkBuildingReads(Connection $db, string $token, int $city): void
{
    $membership = Membership::forUser(9001);
    $own = (int)$membership->starter_site_id;
    $root = (int)$membership->world_id;
    $building = (int)(new Query())->from('world_node')->where(['parent_id' => $own,
        'node_type' => 'BUILDING', 'status' => 'active', 'operational_status' => 'active', 'owner_user_id' => 9001])->min('id', $db);
    foreach (['building-operation' => 'operational_status:string', 'building-repair' => 'available:boolean',
        'repair-contracts' => 'items:list', 'demolition' => 'plot_id:null available:boolean reasons:list'] as $path => $fields) {
        $read = worldRead("nodes/$building/$path", $token);
        checkApiJsonSchema($read, "object node_id:integer $fields", $path);
        economyCheck($read->node_id === $building, "$path describes the selected building");
    }
    $tx = $db->beginTransaction();
    try {
        $db->createCommand()->insert('world_npc_policy', ['world_id' => $root, 'site_node_id' => $own,
            'city_node_id' => $city, 'bot_user_id' => 9001, 'created_by' => 9001, 'created_at' => time()])->execute();
        $db->createCommand()->update('world_node', ['code' => Casino::CODE, 'settings_json' => '{"npc_role":"casino"}'],
            ['id' => $building])->execute();
        economyCheck($building > 0 && (array)worldRead('casino', $token) === ['node_id' => $building]
            && fixtureApiRequest('GET', 'v1/world/casino', null)[0] === 401, 'casino sends only the active building ID to a member');
    } finally {
        $tx->rollBack();
    }
}

/** Companion successes to the ID 1 refusals. Use real IDs from the migrated fixture. */
function checkWorldMemberReads(Connection $db, string $token, int $site): void
{
    $city = (int)(new Query())->select('parent_id')->from('world_node')->where(['id' => $site])->scalar($db);
    $bed = (int)(new Query())->from('world_bed')->where(['unlocked' => 1])->min('node_id', $db);
    $stock = (int)(new Query())->from('craft_storage')->where(['owner_user_id' => 9001, 'kind' => 'stockpile',
        'status' => 'active'])->min('node_id', $db);
    $cases = [
        ['events', 'items:list _meta:object _links:object', ['node_id' => $site]],
        ['templates', 'items:list _meta:object', ['parent_id' => $site, 'catalog' => '1']],
        ['workspace', 'node_id:integer recipes:list equipment:list storages:list', ['node_id' => $site]],
        ["beds/$bed/cultivation", 'bed_id:integer dug:boolean'],
        ["nodes/$stock/harvest", 'node_id:integer items:list destinations:list'],
        ["nodes/$city/orders", 'node_id:integer items:list _meta:object'],
        ["nodes/$city/order-items", 'items:list _meta:object'],
        ["nodes/$city/order-stock", 'item_id:integer items:list _meta:object', ['item_id' => 1]],
        ["objects/$site/budget", 'amount:string reserved:string available:string'],
        ["objects/$site/gather", 'items:list gather_available:boolean'],
        ["nodes/$site/construction", 'node_id:integer items:list _meta:object'],
        ["nodes/$site/premises", 'node_id:integer items:list _meta:object'],
        ["nodes/$site/housing", 'node_id:integer supported:boolean'],
        ["nodes/$site/finance-hierarchy", 'node_id:integer balances:object'],
        ["nodes/$site/finance-report", 'node_id:integer balances:object items:list _meta:object'],
        ["nodes/$site/treasury-receipts", 'node_id:integer items:list _meta:object'],
        ["nodes/$site/obligations", 'node_id:integer items:list _meta:object'],
    ];
    foreach ($cases as $case) {
        [$path, $fields] = $case;
        checkApiJsonSchema(worldRead($path, $token, $case[2] ?? []), "object $fields", $path);
    }
    echo "PASS owner and member GET contracts complement the refusal matrix\n";
}
