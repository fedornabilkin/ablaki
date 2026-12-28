<?php

use common\modules\world\models\{Build, BuildWork, Node};
use yii\db\Connection;

function checkLegacyObjects(string $owner, string $visitor, int $site): void
{
    $fields = ['id', 'parent_id', 'root_id', 'template_id', 'hierarchy_level', 'node_type', 'name',
        'status', 'visibility', 'owner_user_id', 'building_kind', 'position_x', 'position_y', 'revision'];
    $first = worldRead('objects', $owner, ['envelope' => 1]);
    $next = $first->_links->next->href;
    parse_str(parse_url($next, PHP_URL_QUERY), $params);
    economyCheck(parse_url($next, PHP_URL_PATH) === '/v1/world/objects' && $params['page'] === '2'
        && $params['envelope'] === '1', 'the next object page preserves the list route and envelope');
    $second = worldRead('objects', $owner, $params);
    $items = array_merge($first->items, $second->items);
    $ids = array_column($items, 'id');
    $sorted = $ids;
    rsort($sorted, SORT_NUMERIC);
    economyCheck($ids === $sorted && count(array_unique($ids)) === count($items) && count($first->items) === 20
        && $first->_meta->totalCount === count($items) && $first->_meta->perPage === 20
        && $first->_meta->pageCount === 2 && $first->_meta->currentPage === 1 && $second->_meta->currentPage === 2
        && $second->_meta->totalCount === count($items) && !isset($second->_links->next)
        && $second->_links->prev->href === $first->_links->self->href,
        'two object pages retain descending IDs, distinct rows, totals and reverse link');
    foreach ($items as $item) {
        if (array_keys((array)$item) !== $fields) throw new RuntimeException('Unexpected public object fields');
    }
    $byId = array_column($items, null, 'id');
    $room = Node::requireOne(['code' => 'fixture-room']);
    $private = (int)$room->id;
    $root = (int)$room->root_id;
    foreach ([$root, $site, $private] as $id) {
        $object = worldRead("objects/$id", $owner);
        $node = worldRead("nodes/$id", $owner);
        economyCheck(json_encode($byId[$id]) === json_encode($object)
            && [$object->id, $object->node_type, $object->parent_id, $object->owner_user_id, $object->position_x, $object->position_y]
                === [$node->id, $node->type, $node->parent_id, $node->owner->id, $node->coordinates->x, $node->coordinates->y],
            "object page, legacy card and node agree on $id");
    }
    $query = ['q' => $room->name, 'parent_id' => $room->parent_id, 'sort' => 'id'];
    $match = worldRead('objects', $owner, $query);
    $hidden = worldRead('objects', $visitor, $query);
    [$status, , $error] = fixtureApiRequest('GET', "v1/world/objects/$private", $visitor);
    economyCheck($match->_meta->totalCount === 1 && $match->items == [$byId[$private]]
        && $hidden->items === [] && $hidden->_meta->totalCount === 0
        && $status === 404 && $error->code === 'NODE_NOT_FOUND',
        'private objects are hidden from detail, search results and totals for a visitor');
    $regions = worldRead('objects', $owner, ['q' => 'край', 'parent_id' => $root, 'sort' => 'id']);
    $regionIds = array_column($regions->items, 'id');
    economyCheck(count($regionIds) === 2 && $regionIds[0] < $regionIds[1]
        && $regions->items == [$byId[$regionIds[0]], $byId[$regionIds[1]]],
        'search, parent and explicit sorting preserve the compact object fields');
    $subset = worldRead('objects', $owner, ['fields' => 'id,name,settings_json']);
    economyCheck(array_keys((array)$subset->items[0]) === ['id', 'name'],
        'Yii field selection cannot expose settings through a list');
}

function checkStarterObject(Connection $db, int $site): void
{
    $user = 9015;
    $token = 'new-settler';
    $city = (int)Node::requireOne($site)->parent_id;
    $tx = $db->beginTransaction();
    try {
        $db->createCommand()->insert('user', ['id' => $user, 'username' => 'NewSettler'])->execute();
        $db->createCommand()->insert('persone', ['id' => $user, 'user_id' => $user, 'credit' => '250.0000', 'balance' => '0.0000'])->execute();
        $db->createCommand()->insert('world_test_participant', ['user_id' => $user, 'cohort' => 'mvp-fixture', 'enabled' => 1, 'created_at' => time()])->execute();
        $auth = Yii::$app->authManager;
        $auth->assign($auth->getRole('world-tester'), $user);
        $before = worldRead('start', $token, ['node_id' => $city]);
        $alias = worldRead('start', $token, ['city_id' => $city]);
        economyCheck($before->node === null && $alias == $before && $before->starter_funding === null
            && $before->funding->node_id === $city,
            'a new player has no site and both city parameters give the same funding preview');
        [$status, , $invalid] = fixtureApiRequest('GET', 'v1/world/start', $token, ['node_id' => '0']);
        economyCheck($status === 422 && $invalid->code === 'INVALID_ID', 'invalid starter location is rejected');

        $taken = Node::requireOne($site);
        foreach ([['x' => 1], ['x' => 99999, 'y' => 0], ['x' => (int)$taken->position_x, 'y' => (int)$taken->position_y]] as $bad) {
            [$status] = fixtureApiRequest('POST', 'v1/world/start', $token, [], ['city_id' => $city] + $bad, ['Idempotency-Key' => bin2hex(random_bytes(16))]);
            economyCheck($status === 422 && worldRead('start', $token)->node === null, 'invalid or occupied starter cell cannot create a camp');
        }
        $point = (new \common\modules\world\models\domain\WorldTree($db))->nextPosition($city);
        $enter = static function (string $key) use ($city, $token, $point): object {
            [$status, , $body] = fixtureApiRequest('POST', 'v1/world/start', $token, [], ['city_id' => $city] + $point, ['Idempotency-Key' => $key]);
            if ($status !== 200) throw new RuntimeException("Joining returned $status " . ($body->code ?? ''));
            return $body;
        };
        $started = $enter('fixture-first-start');
        $id = $started->node->id;
        $build = $started->build->id;
        $saved = Node::requireOne($id);
        $terrain = \common\modules\world\models\domain\WorldTerrain::grid(Node::requireOne($city)->getAttributes());
        $at = (($point['y'] + 2) % 5 + 5) % 5 * 5 + (($point['x'] + 2) % 5 + 5) % 5;
        economyCheck((int)$saved->position_x === $point['x'] && (int)$saved->position_y === $point['y']
            && $saved->terrain_v1[12] === $terrain[$at] && substr_count($saved->terrain_v1, $terrain[$at]) === 15,
            'the selected city cell determines the persistent camp resource profile');
        BuildWork::start(Build::requireOne($build), $user);
        $again = $enter('fixture-repeat-start');
        $active = worldRead('builds/active', $token)->build;
        $card = worldRead("objects/$id", $token);
        $current = worldRead('start', $token);
        foreach ([$current, $started, $again] as $entry) {
            $fields = (array)$entry->node;
            $expected = (array)$card;
            // Stored receipts use canonical key order.
            ksort($fields);
            ksort($expected);
            if ($fields !== $expected) throw new RuntimeException('Starter reference differs from object card');
        }
        economyCheck($card->status === 'constructing' && $card->owner_user_id === $user && $card->parent_id === $city
            && $active->id === $build && $active->node_id === $id && !isset($again->build)
            && $enter('fixture-first-start') == $started && (int)Build::find()->where(['owner_user_id' => $user])->count() === 1,
            'reopening the starter site and replaying entry preserve the same node, project and receipt');
        $db->createCommand()->update('world_node', ['status' => 'archived'], ['id' => $id])->execute();
        economyCheck(worldRead('start', $token)->node === null
            && fixtureApiRequest('GET', "v1/world/objects/$id", $token)[0] === 404,
            'an archived starter site is absent from both entry and object detail');
    } finally {
        $tx->rollBack();
    }
}
