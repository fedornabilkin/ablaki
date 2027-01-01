<?php

use common\modules\world\models\domain\WorldPresence;
use common\modules\world\support\JobQueue;
use yii\db\{Connection, Query};

function checkPresenceApiCases(Connection $db, string $token, int $siteId, int $forestId, int $freshUser): void
{
    $tx = $db->beginTransaction();
    try {
        require_once dirname(__DIR__, 2) . '/console/world-migrations/m261031_120000_world_presence.php';
        require_once dirname(__DIR__, 2) . '/console/world-migrations/m261201_150000_world_travel.php';
        (new m261031_120000_world_presence(['db' => $db]))->up();
        (new m261201_150000_world_travel(['db' => $db]))->up();
        $presencePath = "v1/world/nodes/$siteId/presence";
        $users = ['view' => 'users', 'envelope' => '1'];
        $starter = (int)(new Query())->select('starter_site_id')->from('world_membership')->where(['user_id' => $freshUser])->scalar($db);
        [$status, , $initial] = fixtureApiRequest('GET', "v1/world/nodes/$starter/presence", $token, $users);
        economyCheck($status === 200 && in_array($freshUser, array_column($initial->items, 'id'), true),
            'a member awaiting their first move appears at their starter site');
        $db->createCommand()->insert('world_presence', [
            'user_id' => 9001, 'node_id' => $forestId, 'revision' => 1, 'seen_at' => time() - 600,
        ])->execute();
        $other = 9001;
        $before = (new Query())->from('world_presence')->where(['user_id'=>$other])->one(Yii::$app->db);
        [$status, , $error] = fixtureApiRequest('POST', "v1/world/nodes/$siteId/presence", 'fresh-member', [],
            ['user_id'=>$other, 'revision'=>0, 'heartbeat'=>false, 'request_key'=>'foreign-actor-atlas']);
        economyCheck($status===422 && $error->code==='INVALID_COMMAND' &&
            $before===(new Query())->from('world_presence')->where(['user_id'=>$other])->one(Yii::$app->db),
            'the map never delegates control of another character');
        checkPresenceReplay($db, $token, $siteId, $forestId);
        [$status, , $presence] = fixtureApiRequest('GET', $presencePath, $token);
        $counts = array_column($presence->items, 'count', 'node_id');
        economyCheck($status === 200 && $counts[$siteId] > 0 && !isset($presence->items[0]->username), 'ordinary presence refreshes only expose counts');
        [$status, , $list] = fixtureApiRequest('GET', $presencePath, $token, $users);
        economyCheck($status === 200 && $list->node_id === $siteId && $list->_meta->totalCount === $counts[$siteId]
            && in_array(9001, array_column($list->items, 'id'), true), 'presence list matches the counter including offline characters in visible children');
        $username = (new Query())->select('username')->from('user')->where(['id' => 9001])->scalar($db);
        [$status, , $filtered] = fixtureApiRequest('GET', $presencePath, $token, $users + ['q' => strtoupper($username)]);
        economyCheck($status === 200 && (array)$filtered->items[0] === ['id' => 9001, 'username' => $username],
            'the list searches public usernames without exposing other user fields or routes');
        [$status] = fixtureApiRequest('GET', $presencePath, $token, $users + ['page' => '0']);
        economyCheck($status === 422, 'invalid presence list page is rejected');
        $db->createCommand()->update('world_presence', ['walk_arrives_at' => time() + 600], ['user_id' => 9001])->execute();
        [$status, , $moving] = fixtureApiRequest('GET', $presencePath, $token, $users);
        economyCheck($status === 200 && $moving->_meta->totalCount === $counts[$siteId] - 1
            && !in_array(9001, array_column($moving->items, 'id'), true), 'a character in transit is absent from the list');
        $db->createCommand()->update('world_presence', ['walk_arrives_at' => time() - 1], ['user_id' => 9001])->execute();
        $db->createCommand()->update('world_node', ['visibility' => 'private', 'owner_user_id' => 9002], ['id' => $forestId])->execute();
        [$status, , $hidden] = fixtureApiRequest('GET', $presencePath, $token, $users);
        economyCheck($status === 200 && !in_array(9001, array_column($hidden->items, 'id'), true), 'an invisible subtree is excluded from a public list');
        [$status] = fixtureApiRequest('GET', "v1/world/nodes/$forestId/presence", $token, $users);
        economyCheck($status === 404, 'an invisible object cannot be queried directly');
        $players = $positions = [];
        foreach (range(91001, 91021) as $id) {
            $players[] = [$id, 'Visitor' . $id];
            $positions[] = [$id, $siteId, 1, time()];
        }
        $db->createCommand()->batchInsert('user', ['id', 'username'], $players)->execute();
        $db->createCommand()->batchInsert('world_presence', ['user_id', 'node_id', 'revision', 'seen_at'], $positions)->execute();
        [$status, , $last] = fixtureApiRequest('GET', $presencePath, $token, $users + ['q' => 'Visitor', 'page' => '2']);
        economyCheck($status === 200 && $last->_meta->totalCount === 21 && $last->_meta->pageCount === 2
            && array_column($last->items, 'id') === [91001], 'presence list pages have a stable order and filtered totals');
    } finally {
        $tx->rollBack();
        $db->schema->refresh();
    }
}

function checkPresenceReplay(Connection $db, string $token, int $site, int $forest): void
{
    $tx = $db->beginTransaction();
    try {
        $post = static fn(int $id, array $body) => fixtureApiRequest('POST', "v1/world/nodes/$id/presence", $token, [], $body);
        $body = ['request_key' => 'fixture-walk-to-site', 'revision' => 1, 'heartbeat' => false];
        $notifications = (new Query())->from('game_notification');
        $before = $notifications->count('*', $db);
        $receipt = (new Query())->select('result_json')->from('game_command')
            ->where(['user_id' => 9001, 'request_key' => $body['request_key']]);
        $operations = (new Query())->from('game_operation')->where(['user_id' => 9001, 'type' => 'world.presence.visit']);
        $initialCount = (int)$operations->count('*', $db);
        fixtureTrigger($db, 'skip_movement', 'UPDATE', 'world_presence', null, 'NEW.user_id = 9001');
        try {
            $post($site, $body);
            throw new RuntimeException('Ignored movement was accepted');
        } catch (RuntimeException $error) {
            economyCheck($error->getMessage() === 'Presence write failed.' && !$receipt->exists($db)
                && (int)$operations->count('*', $db) === $initialCount, 'failed movement rolls back the operation and leaves the key free');
        } finally {
            dropFixtureTrigger($db, 'skip_movement', 'world_presence');
        }
        [$status, , $first] = $post($site, $body);
        economyCheck($status === 200 && $first->changed_node_ids === [$site] && $first->current->revision === 2
            && $first->current->node_id === null && $first->current->journey->target_node_id === $site
            && $first->current->journey->target_node_name !== null, 'departure identifies its destination and the new revision');
        // The fixture can finish in one second. Keep it in transit until the explicit arrival below.
        $db->createCommand()->update('world_presence', ['walk_arrives_at' => time() + 300], ['user_id' => 9001])->execute();
        [$status, , $walking] = fixtureApiRequest('GET', "v1/world/nodes/$site/presence", $token);
        economyCheck($status === 200 && $walking->current->node_id === null && $walking->current->journey->target_node_id === $site
            && $walking->current->map_path === [], 'a journey is not arrival at its target');
        $stored = $receipt->scalar($db);
        $snapshot = json_decode($stored, false, 512, JSON_THROW_ON_ERROR);
        $snapshot->current->node_name = null;
        $snapshot->current->journey->target_node_name = $first->current->journey->target_node_name;
        economyCheck(json_encode($snapshot) === json_encode($first) && !str_contains($stored, 'node_name'),
            'only visible names are added to the stored movement receipt');
        [$status, , $retry] = $post($site, $body);
        economyCheck($status === 200 && json_encode($retry) === json_encode($first), 'losing a reply and retrying returns the identical movement');
        foreach ([[$forest, $body], [$site, ['heartbeat' => true] + $body], [$site, ['revision' => 2] + $body]] as [$node, $changed]) {
            [$status, , $error] = $post($node, $changed);
            economyCheck($status === 409 && $error->code === 'REQUEST_KEY_REUSED', 'the key binds the target, heartbeat and revision');
        }
        [$status, , $stale] = $post($site, ['request_key' => 'fixture-stale-walk'] + $body);
        economyCheck($status === 409 && $stale->code === 'PRESENCE_CHANGED', 'another tab cannot reuse the old position');

        $job = ['type' => WorldPresence::ARRIVAL_JOB, 'business_key' => $first->operation_id];
        $db->createCommand()->update('world_presence', ['walk_arrives_at' => time() - 1], ['user_id' => 9001])->execute();
        $db->createCommand()->update('game_job', ['available_at' => time() - 1], $job)->execute();
        $queue = new JobQueue($db);
        $claim = $queue->claim([WorldPresence::ARRIVAL_JOB]);
        $arrive = [new WorldPresence($db), 'arrive'];
        economyCheck($claim && $claim['business_key'] === $first->operation_id && $queue->perform($claim, $arrive)
            && !$queue->perform($claim, $arrive), 'the arrival is applied once even on worker redelivery');
        $db->createCommand()->update('world_node', ['name' => 'Новая стоянка'], ['id' => $site])->execute();
        [$status, , $renamed] = $post($site, $body);
        $first->current->journey->target_node_name = 'Новая стоянка';
        economyCheck($status === 200 && json_encode($renamed) === json_encode($first), 'replay after arrival refreshes only the visible label');
        [$status, , $now] = fixtureApiRequest('GET', "v1/world/nodes/$site/presence", $token);
        economyCheck($status === 200 && $now->current->node_id === $site && $now->current->journey === null
            && $now->current->revision === 2, 'reading the current location after replay still shows arrival');
        $path = array_map('intval', (new Query())->select('ancestor_id')->from('world_node_closure')
            ->where(['descendant_id' => $site])->orderBy(['distance' => SORT_DESC])->column($db));
        economyCheck(count($path) > 1 && $now->current->map_path === $path && end($path) === $site
            && $now->current->node_name === 'Новая стоянка', 'own visible branch is ordered from world to current site');
        $pulse = ['request_key' => 'fixture-retry-pulse', 'revision' => 2, 'heartbeat' => true];
        [$status, , $here] = $post($site, $pulse);
        [$repeatStatus, , $repeat] = $post($site, $pulse);
        economyCheck($status === 200 && $repeatStatus === 200 && json_encode($here) === json_encode($repeat)
            && $here->current->node_id === $site && $here->current->revision === 2 && $here->changed_node_ids === [$site]
            && (new Query())->select('event_type')->from('game_outbox')->where(['operation_id' => $here->operation_id])
                ->column($db) === ['world.node.changed'], 'a repeated heartbeat preserves the revision and never starts another trip');
        $db->createCommand()->update('world_node', ['visibility' => 'private', 'owner_user_id' => 9002], ['id' => $site])->execute();
        [$status, , $private] = fixtureApiRequest('GET', "v1/world/nodes/$path[0]/presence", $token);
        economyCheck($status === 200 && $private->current->map_path === [] && $private->current->node_name === null,
            'a newly private location reveals neither name nor partial ancestry on the world map');
        [$status, , $hidden] = $post($site, $body);
        $first->current->journey->target_node_name = null;
        economyCheck($status === 200 && json_encode($hidden) === json_encode($first) && $receipt->scalar($db) === $stored,
            'replay hides a newly private name without overwriting the original receipt');
        $events = (new Query())->select('event_type')->from('game_outbox')->where(['operation_id' => $first->operation_id])
            ->orderBy('event_type')->column($db);
        economyCheck($events === ['world.character.arrived', 'world.character.departed', 'world.node.changed']
            && (int)$operations->count('*', $db) === $initialCount + 2
            && $notifications->count('*', $db) === $before && (int)(new Query())->from('game_job')->where($job)->count('*', $db) === 1,
            'only one departure, arrival, refresh and job are recorded and no extra notifications appear');
    } finally {
        $tx->rollBack();
    }
}
