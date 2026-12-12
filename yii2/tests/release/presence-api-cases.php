<?php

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
