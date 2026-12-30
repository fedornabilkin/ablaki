<?php

use common\modules\world\models\{Build, BuildWork, Node, NodeFactory, NodeTemplate};
use common\modules\world\models\domain\WorldActivity;
use yii\db\{Connection, Query};

/** Compare the same entity after Yii serialization. Only the response clock may advance. */
function worldFields(object $value): array
{
    $fields = (array)$value;
    unset($fields['server_time']);
    return $fields;
}

function checkWorldFamilyReads(Connection $db, int $site, int $forest): void
{
    $member = 'fresh-member';
    $card = worldRead("nodes/$site", $member);
    $membership = worldRead('onboarding', $member);
    $presence = worldRead("nodes/$site/presence", $member);
    $users = worldRead("nodes/$site/presence", $member, ['view' => 'users']);
    $owner = $card->owner->user;
    economyCheck($membership->starter_site_id === $site && $presence->current->node_id === $site
        && $presence->current->node_name === $card->name && $presence->ttl === 90
        && (array)array_column($users->items, null, 'id')[$owner->id] === ['id' => $owner->id, 'username' => $owner->username],
        'membership, current place and public owner agree without exposing private profile fields');

    checkWorldBuildDetails($db, $site, $forest);

    $templates = worldRead('templates', $member, ['parent_id' => $site, 'catalog' => '1', 'per-page' => 100]);
    economyCheck(count($templates->items) > 0 && array_keys((array)$templates->items[0]) === [
        'id', 'code', 'kind', 'name', 'hierarchy_level', 'build_seconds', 'enabled', 'player_buildable',
        'materials_json', 'defaults_json', 'economy', 'map_kind', 'description', 'world_time_rate', 'world_build_seconds',
        'builder_elixir_used', 'material_summary', 'minimum_labor_budget', 'available', 'unavailable_reason', 'compatible',
    ], 'the template catalogue has an explicit public schema');
    economyCheck((array_column($templates->items, 'map_kind', 'code')['forest-plot'] ?? null) === 'forest', 'template uses atlas art');
    $point = (new Query())->select(['x'=>'position_x','y'=>'position_y'])->from('world_node')->where(['id'=>$forest,'parent_id'=>$site])->one($db);
    $targeted = worldRead('templates', $member, ['parent_id'=>$site, 'per-page'=>100] + $point);
    $suitable = array_filter($targeted->items, static fn($item)=>$item->compatible);
    economyCheck($suitable && !array_filter($suitable, static fn($item)=>$item->available || $item->unavailable_reason !== 'В этих координатах уже расположен объект.'),
        'an occupied cell cannot offer a construction preview');
    economyCheck(fixtureApiRequest('GET','v1/world/templates',$member,['parent_id'=>$site,'x'=>'0'])[0] === 422,
        'a partial cell address cannot silently fall back to the whole catalogue');
    $build = worldRead('builds', $member)->items[0];
    $detail = worldRead("builds/$build->id", $member);
    economyCheck(!property_exists($build, 'work') && worldFields($build) == worldFields($detail->build),
        'construction details and the list agree without personal work in the list');

    $overview = worldRead('economy', $member, ['include' => 'character']);
    $character = $overview->character;
    economyCheck(worldFields($character->progression) == worldFields(worldRead('economy/progression', $member))
        && $character->construction->active === null && worldRead('builds/active', $member)->build === null
        && (array)worldRead('economy/automation', $member) === ['enabled' => false],
        'character overview agrees with progression and preserves idle and disabled states');
    $tx = $db->beginTransaction();
    try {
        $node = NodeFactory::create(NodeTemplate::requireOne(['code' => 'field-kitchen']), Node::requireOne($site),
            $owner->id, 'Kitchen fixture', 'kitchen-family', null, 'constructing');
        $db->createCommand()->update('world_node', ['status' => 'active', 'condition' => $node->max_condition], ['id' => $node->id])->execute();
        $kitchen = worldRead("economy/kitchen/$node->id", $member);
        economyCheck($kitchen->node_id === (int)$node->id && worldFields($kitchen->health) == worldFields($overview->economy->health),
            'kitchen and economy share the same personal health');
    } finally {
        $tx->rollBack();
    }

    $garden = worldRead("nodes/$site/garden", $member);
    $premises = worldRead("nodes/$site/premises", $member);
    economyCheck($garden->settlement_id === $premises->settlement_id && $garden->settlement_name === $premises->settlement_name,
        'garden and premises resolve the same settlement');
    foreach (['premises', 'housing', 'shelter', 'nights', 'garden', 'finance-report'] as $private) {
        economyCheck(fixtureApiRequest('GET', "v1/world/nodes/$site/$private", 'craft-test')[0] === 403,
            "a visitor cannot inspect the owner's $private");
    }
    $tx = $db->beginTransaction();
    try {
        $db->createCommand()->update('world_build', ['status' => 'building', 'worked_seconds' => 0], ['id' => $build->id])->execute();
        BuildWork::start(Build::requireOne($build->id), $owner->id);
        $active = worldRead('builds/active', $member)->build;
        $overview = worldRead('economy', $member, ['include' => 'character']);
        $detail = worldRead("builds/$build->id", $member);
        economyCheck($active->id === $build->id && count($detail->work) > 0 && !property_exists($active, 'work')
            && worldFields($active) == worldFields($detail->build)
            && worldFields($active) == worldFields($overview->character->construction->active),
            'active construction, overview and details share the build while only details include work');
    } finally {
        $tx->rollBack();
    }
    $room = Node::requireOne(['code' => 'fixture-room'])->id;
    $expansion = worldRead("nodes/$room/equipment-expansion", 'craft-test');
    economyCheck(!$expansion->supported && !$expansion->writable && $expansion->expansion === null
        && fixtureApiRequest('GET', "v1/world/nodes/$room/equipment-expansion", $member)[0] === 404,
        'only the owner can inspect a private room without an expansion policy');
    $mine = worldRead("objects/$forest/mining", $member);
    economyCheck($mine->node_id === $forest && $mine->ready && !$mine->working && $mine->output_storages
        && $mine->live_work === [], 'a paused mine exposes destinations and no active workers');
    [$status, , $denied] = fixtureApiRequest('GET', "v1/world/objects/$forest/mining", 'craft-test');
    economyCheck($status === 403 && $denied->code === 'OWNER_REQUIRED' && !property_exists($denied, 'output_storages'),
        'a visitor cannot inspect the owner-only mining state or its destinations');
    $local = worldRead("ground", $member);
    economyCheck($local->node_id === $site && isset($local->position->x_mm) && is_array($local->backpack), 'discard preview knows only the current location');
    $ground = worldRead("nodes/$site/ground", $member);
    economyCheck($ground->items === [] && $ground->next_after === null
        && fixtureApiRequest('GET', "v1/world/nodes/$site/ground", 'craft-test')[0] === 409,
        'empty ground ends pagination and cannot be searched from another site');
}

/** Reuse the same reader before and after hiring. No change of owner or permissions. */
function checkWorldBuildDetails(Connection $db, int $site, int $forest): void
{
    $tx = $db->beginTransaction();
    try {
        $build = Build::requireOne(['node_id' => $forest]);
        $id = (int)$build->id;
        $db->createCommand()->update('world_build', [
            'status' => 'building', 'job_kind' => 'repair', 'initial_condition' => 1000,
            'worked_seconds' => 15, 'required_seconds' => 150,
        ], ['id' => $id])->execute();
        $db->createCommand()->update('world_node', ['condition' => 1000, 'max_condition' => 10000],
            ['id' => $forest])->execute();
        $path = "nodes/$forest";
        $visitor = worldRead($path, 'craft-test');
        economyCheck($visitor->details->condition === 1900 && $visitor->details->repair_active
            && !isset($visitor->details->work_live_seconds) && !property_exists($visitor->details, 'last_build_id'), 'a visitor sees repair progress without a project link');

        checkBuildCommands($db, $id, $forest);
        BuildWork::start(Build::requireOne($id), 9001);
        // A stopped heartbeat contributes exactly its last minute on every read.
        $past = time() - 180;
        $db->createCommand()->update('world_build_work', [
            'started_at' => $past, 'last_seen_at' => $past, 'accounted_at' => $past,
        ], ['build_id' => $id, 'user_id' => 9001])->execute();
        $helper = worldRead($path, 'craft-test');
        $owner = worldRead($path, 'fresh-member');
        // This fixture already owns a transaction. Read the selected map in that snapshot.
        $reader = new \common\modules\world\models\domain\WorldQuery($db, new \common\modules\world\models\domain\WorldAccessPolicy(9001));
        $state = FixtureNavigationVisitor::rows($reader->snapshot($site))[$forest];
        $mapped = json_decode(json_encode($state, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        economyCheck($helper->details->last_build_id === $id && $owner->details->last_build_id === $id
            && $helper->details->condition === 5500 && $owner->details->condition === 5500
            && $helper->details->max_condition === 10000 && $helper->details->repair_active === true
            && !isset($helper->details->work_live_seconds) && json_encode($mapped->details) === json_encode($helper->details),
            'helper and owner retain the project link and capped live repair progress on the card and map');
        $private = array_flip(['settings_json', 'area', 'exposure_class', 'is_lodging', 'active_project_id', 'work', 'labor_budget']);
        foreach ([$visitor, $helper, $mapped] as $node) {
            if ($node->permissions->manage || $node->permissions->storage || array_intersect_key((array)$node->details, $private)) {
                throw new RuntimeException('A public repair disclosed private fields or granted management.');
            }
        }
        economyCheck($owner->permissions->manage && is_string($owner->details->settings_json)
            && $owner->details->production_enabled && $helper->details->production_enabled,
            'only the owner gets the settings while public production flags agree');
        $now = time();
        $db->createCommand()->update('world_build_work', ['accounted_at' => $now, 'last_seen_at' => $now],
            ['build_id' => $id, 'user_id' => 9001])->execute();
        $live = worldRead($path, 'craft-test')->details;
        $map = ((object)FixtureNavigationVisitor::rows($reader->snapshot($site))[$forest])->details;
        foreach ([$live, $map] as $detail) {
            economyCheck(($detail->work_live_seconds ?? 0) > 0 && $detail->work_live_seconds <= BuildWork::HEARTBEAT_SECONDS
                && $detail->repair_active && !isset($detail->live_work) && !isset($detail->user_id),
                'a fresh repair advertises a bounded lifetime without worker details');
        }
        $db->createCommand()->update('world_build_work', ['ended_at' => $now],
            ['build_id' => $id, 'user_id' => 9001])->execute();
        $former = worldRead($path, 'craft-test')->details;
        economyCheck($former->last_build_id === $id && !isset($former->work_live_seconds) && $former->condition === 1900 && !property_exists($former, 'settings_json'),
            'a former helper keeps the last project link without live work or settings');
        $db->createCommand()->update('world_build', ['job_kind' => 'construction', 'initial_condition' => 0],
            ['id' => $id])->execute();
        $construction = worldRead($path, 'craft-test')->details;
        economyCheck($construction->condition === 1000 && $construction->repair_active === false
            && $construction->last_build_id === $id, 'ordinary construction starts at zero strength');
        $db->createCommand()->update('world_build_work', ['ended_at' => null],
            ['build_id' => $id, 'user_id' => 9001])->execute();
        $live = worldRead($path, 'craft-test')->details;
        economyCheck(($live->work_live_seconds ?? 0) > 0 && !$live->repair_active, 'live construction has its own expiry');
        $db->createCommand()->update('world_build', ['worked_seconds' => 150], ['id' => $id])->execute();
        economyCheck(!isset(worldRead($path, 'craft-test')->details->work_live_seconds), 'finished work hides tools even with a recent heartbeat');
    } finally {
        $tx->rollBack();
    }
}

function checkWorldBalanceReads(string $token, int $node): void
{
    $account = worldRead("objects/$node/budget", $token);
    $balances = worldRead("nodes/$node/economy", $token)->balances;
    $report = worldRead("nodes/$node/finance-report", $token);
    economyCheck((array)$account === (array)$report->balances->budget && (array)$account === [
        'amount' => $balances->budget, 'reserved' => $balances->reserved, 'available' => $balances->available,
    ] && $balances->treasury === $report->balances->treasury->amount,
        'account, object economy and reconciliation report agree to four decimal places');
}

function checkAbsenceApi(Connection $db, int $site, int $user): void
{
    $member = 'fresh-member';
    $start = time() - 1500;
    $context = WorldActivity::context($db, $site);
    $key = ['user_id' => $user, 'world_id' => $context['world_id']];
    $db->createCommand()->insert('world_absence', $key + ['started_at' => $start, 'ended_at' => $start + 1000])->execute();
    $period = (int)$db->getLastInsertID();
    $db->createCommand()->insert('world_absence_stay', $key + ['node_id' => $site, 'arrived_at' => $start])->execute();
    $emit = static function (int $at, string $source) use ($db, $context): void {
        $db->transaction(static fn() => (new WorldActivity($db))->consume(['activity' => $context], ['id' => $source,
            'event_type' => 'world.construction.finished', 'created_at' => $at]));
    };
    $source = bin2hex(random_bytes(16));
    $emit($start + 10, $source);
    $emit($start + 10, $source);
    $page = static fn() => worldRead('activity/absence', $member, ['period' => $period]);
    $summary = $page();
    $event = $summary->items[0]->event;
    $history = worldRead('activity', $member, ['node_id' => $site]);
    $item = array_column($history->items, null, 'id')[$event->id];
    economyCheck($item->node_id === $site && $item->node_name === $event->node_name && $item->world_id === $event->world_id
        && $item->cursor === $event->cursor && $summary->next === null, 'history and absence identify the same visible event');
    economyCheck(fixtureApiRequest('GET', 'v1/world/chronicle', null, ['cursor' => 'bad'])[0] === 422,
        'the public chronicle rejects an invalid cursor');
    $chronicle = worldRead('chronicle', null);
    $atlasFeed = worldRead('atlas/chronicle', null);
    economyCheck(worldFields($atlasFeed) == worldFields($chronicle), 'new and legacy public feeds share safe data and cursors');
    $publicItem = array_column($chronicle->items, null, 'id')[$event->id];
    economyCheck($publicItem->map_node_id === $site && !property_exists($item, 'map_node_id'),
        'only the public projection adds a verified atlas target');
    unset($publicItem->map_node_id);
    economyCheck($event->id === $source . ':object' && $summary->total === 1
        && $publicItem == $item,
        'redelivery creates a single event and the public chronicle agrees with object history');
    checkNotificationPages($db, $user, $member, $site, $source);
    $emit($start + 20, bin2hex(random_bytes(16)));
    $replay = worldRead('activity', $member, ['node_id' => $site, 'after' => (string)$history->cursor]);
    $live = (new WorldActivity($db))->history($user, 'object', $site, null, $history->cursor);
    economyCheck(!$replay->reset && count($replay->items) === 1 && $replay->items[0]->id !== $event->id
        && $replay->items == json_decode(json_encode($live['items'])) && $replay->cursor === $live['cursor'],
        'reconnection and live history resume after the last cursor with the same audience');
    $read = static fn($token, $version) => fixtureApiRequest('POST', 'v1/world/activity/absence/read', $token, [],
        ['period' => $period, 'version' => $version]);
    economyCheck($read('craft-test', $summary->version)[0] === 404, 'absence confirmations are private');
    [$status, , $ack] = $read($member, $summary->version);
    $current = $page();
    economyCheck($status === 200 && $ack->ok && !$current->period->read && $current->version !== $summary->version
        && $read($member, $current->version)[0] === 200 && $page()->period->read,
        'older acknowledgements leave late events unread until the current version is confirmed');
}

function checkNotificationPages(Connection $db, int $user, string $token, int $site, string $source): void
{
    $operation = (new Query())->select('id')->from('game_operation')->scalar($db);
    $db->createCommand()->insert('game_outbox', ['id' => $source, 'operation_id' => $operation,
        'user_id' => $user, 'event_type' => 'world.construction.finished', 'event_version' => 1,
        'payload_json' => '{}', 'created_at' => 1])->execute();
    $db->createCommand()->insert('game_notification', ['user_id' => $user, 'source_event_id' => $source,
        'notification_type' => 'construction', 'title' => '', 'body' => '', 'created_at' => 1])->execute();
    $id = (int)$db->getLastInsertID();
    [$status, , $page] = fixtureApiRequest('GET', 'v1/notifications', $token, ['page' => 1]);
    [, , $cursor] = fixtureApiRequest('GET', 'v1/notifications', $token);
    economyCheck($status === 200 && $page->items[0]->id === $id && $page->items[0]->target === "/world/nodes/$site"
        && $page->items[0] == $cursor->items[0], 'numbered and cursor pages return the same visible destination');
}
