<?php
require_once __DIR__ . '/fixtures/world-tree.php';

function checkWorldRegionPages(string $token, object $root): void
{
    $path = "nodes/$root->id";
    $card = worldRead($path, $token);
    $page = worldRead("$path/navigation", $token);
    $regions = array_column($page->world->children, null, 'code');
    economyCheck($root->parent_id === null && $card->parent_id === null && $page->world->parent_id === null
        && $card->id === $page->focus_id && $page->world->children_loaded
        && !$root->children_loaded && count($root->childIds) < $card->child_count,
        'the root has no parent and the path to a site is only a partial list of regions');

    // This legacy fixture has not been converted. It must not advertise invented countries.
    $atlas = worldRead("$path/navigation", $token, ['view'=>'atlas']);
    economyCheck(!isset($page->world->countries) && count($atlas->camps) >= 1 && count($atlas->camps) <= 2
        && $regions['north']->parent_id === $root->id, 'legacy regions keep their actual parent until import');
    foreach ($atlas->camps as $camp) {
        // Follow the same map request as the atlas, including its filtered tree and map data.
        $view = worldRead("nodes/{$camp->id}/navigation", $token, ['view'=>'atlas']);
        $site = FixtureNavigationVisitor::rows($view->world)[$camp->id];
        economyCheck($camp->world_id === $root->id && $view->focus_id === $camp->id && $site->children_loaded
            && isset($site->map->cells) && $site->type === 'PLOT' && $site->details->plot_kind === 'campsite',
            'every camp shortcut points to an accessible, existing campsite');
    }

    $filter = ['q' => 'край', 'per-page' => 1];
    foreach ([1 => 'north', 2 => 'south'] as $number => $code) {
        $list = worldRead("$path/children", $token, $filter + ['page' => $number]);
        $meta = $list->_meta;
        economyCheck([$meta->totalCount, $meta->pageCount, $meta->currentPage, $meta->perPage] === [2, 2, $number, 1]
            && array_column($list->items, 'id') === [$regions[$code]->id] && !property_exists($list, 'children_loaded'),
            "region search page $number matches its map card and stays paginated");
    }
    $point = $regions['south']->coordinates;
    $box = ['bbox' => "$point->x,$point->y,$point->x,$point->y"];
    $only = worldRead("$path/children", $token, $box + $filter);
    $empty = worldRead("$path/children", $token, $box + ['q' => $regions['north']->name]);
    economyCheck(array_column($only->items, 'id') === [$regions['south']->id] && $only->_meta->totalCount === 1
        && $empty->items === [] && $empty->_meta->totalCount === 0,
        'search and inclusive bounds both apply before counting and paging');
    [$status, , $error] = fixtureApiRequest('GET', "v1/world/$path/children", $token, ['bbox' => '1,0,-1,0']);
    economyCheck($status === 422 && $error->code === 'INVALID_VIEWPORT', 'inverted bounds are rejected');
}

function checkWorldNodeViews(string $token, int $site, int $forest, bool $owner, ?array $outline = null): void
{
    $navigation = worldRead("nodes/$site/navigation", $token);
    $rows = FixtureNavigationVisitor::rows($navigation->world);
    economyCheck($navigation->focus_id === $site && $rows[$site]->children_loaded && $rows[$forest]->parent_id === $site,
        'the requested site and its child are linked in the navigation tree');
    economyCheck(($rows[$forest]->details->map_kind ?? null) === 'forest'
        && ($rows[$site]->details->map_kind ?? null) === 'camp'
        && !isset($rows[$site]->template_id) && !isset($rows[$site]->details->template_id)
        && !isset($navigation->world->details->map_kind),
        'map art follows the visible world templates for both visitors and owners');
    $focus = $rows[$site];
    $land = $focus->map->terrain;
    economyCheck($land->version === 1 && preg_match('/^[0-5]{25}$/D', $land->tiles)
        && substr_count($land->tiles, $land->tiles[12]) >= 15 && !isset($rows[$forest]->map->terrain),
        'only the focused camp receives the persistent 5x5 landscape and its local resource majority');
    $inside = FixtureNavigationVisitor::rows(worldRead("nodes/$forest/navigation", $token)->world)[$forest];
    $point = $rows[$forest]->coordinates;
    $index = (($point->y + 2) % 5 + 5) % 5 * 5 + (($point->x + 2) % 5 + 5) % 5;
    economyCheck($inside->map->terrain->tiles === str_repeat($land->tiles[$index], 25),
        'a direct plot opening inherits its own cell on the camp map');
    $path = worldRead("nodes/$site/navigation", $token, ['view' => 'path']);
    $pathRows = FixtureNavigationVisitor::rows($path->world);
    economyCheck($path->tree_version === 2 && $path->focus_id === $site && !$pathRows[$site]->children_loaded
        && !isset($pathRows[$forest]) && !isset($pathRows[$site]->map->cells)
        && $pathRows[$site]->label === $focus->label && count($pathRows) < count($rows),
        'the breadcrumb request only loads the path to the focus, without siblings, children or map cells');
    economyCheck(json_encode($rows[$forest]->footprint) === json_encode($outline),
        'the forest retains its exact polygon or a null footprint');
    economyCheck($navigation->tree_version === 2 && !isset($navigation->navigation) && !isset($navigation->map)
        && isset($focus->map->cells, $focus->map->equipment_cells, $focus->map->pricing, $focus->map->can_expand)
        && !property_exists($rows[$forest]->map, 'cells') && !property_exists($navigation->world->map, 'cells'),
        'only the focus receives the map and each child appears once');
    if (!$owner) {
        checkWorldRegionPages($token, $rows[$navigation->world->id]);
        [$status, , $home] = fixtureApiRequest('GET', 'v1/world', $token);
        economyCheck($status === 200 && $home->tree_version === 2 && $home->contract_version === 1,
            'the home screen exposes the same tree contract');
        $homeNodes = FixtureNavigationVisitor::rows($home->world);
        economyCheck($homeNodes[$home->focus_id]->children_loaded && isset($homeNodes[$home->focus_id]->map->cells),
            'the home focus is reachable and includes a loaded map');
        require_once __DIR__ . "/public-atlas-visibility.php";
        checkPublicPlacement($site, $forest);
        $public = worldRead('atlas', null);
        economyCheck(count($public->path) === 1 && $public->path[0]->id === $home->world->id
            && $public == worldRead('atlas', $token), 'atlas audience is independent of session');
        $first = $public->items[0];
        $next = worldRead('atlas', null, ['id' => $first->id]);
        economyCheck(end($next->path)->id === $first->id
            && $public->path[0]->presence_count >= array_sum(array_column($public->items, 'presence_count')),
            'visible children open directly and counts include visible branches');
        echo 'Public atlas JSON bytes (root, child): ' . strlen(json_encode($public, JSON_UNESCAPED_UNICODE))
            . ', ' . strlen(json_encode($next, JSON_UNESCAPED_UNICODE)) . "\n";
        foreach ([...$public->path, ...$public->items] as $entry) {
            economyCheck(!array_diff(array_keys((array)$entry), ['id','type','label','status','coordinates',
                'map','footprint','plot_kind','map_kind','presence_count','working']), 'public fields only');
        }
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            economyCheck(in_array(fixtureApiRequest($method, 'v1/world/atlas', null)[0], [404, 405], true),
                "public map rejects $method");
            economyCheck(in_array(fixtureApiRequest($method, 'v1/world/atlas/chronicle', null)[0], [404, 405], true),
                "public chronicle rejects $method");
        }
        economyCheck(fixtureApiRequest('POST', "v1/world/nodes/$site/presence", null)[0] === 401
            && fixtureApiRequest('GET', "v1/world/nodes/$site/navigation", null)[0] === 401,
            'guest cannot travel or read the player map');
        $private = \common\modules\world\models\Node::requireOne(['code' => 'fixture-room']);
        $room = worldRead('atlas', null, ['id' => $private->id]);
        economyCheck(end($room->path)->id === (int)$private->id && end($room->path)->type === 'ROOM'
            && !isset($room->exteriors) && !isset($room->map->equipment_cells),
            'guests see the placed room through its real ancestors without inventory or silhouettes');
        [$status, , $error] = fixtureApiRequest('GET', "v1/world/nodes/$private->id/navigation", 'fresh-member');
        economyCheck($status === 404 && $error->code === 'NODE_NOT_FOUND' && !property_exists($error, 'world'),
            'requesting a private focus does not expose its navigation branch');
        $view = worldRead("nodes/$private->id/navigation", 'fresh-member', ['view'=>'atlas','visual'=>'1']);
        economyCheck(array_keys((array)$view) === ['visual_map'] && $view->visual_map == $room,
            'a signed-in visitor sees the same geometry without a private navigation grant');
    }
    foreach ([$site, $forest] as $id) {
        $object = worldRead("objects/$id", $token);
        $node = worldRead("nodes/$id", $token);
        $row = $rows[$id];
        foreach (['width', 'height', 'x', 'y'] as $field) {
            if (!is_int($row->map->$field) || $node->map->$field !== $row->map->$field) {
                throw new RuntimeException("Map bounds differ on $id.$field");
            }
        }
        foreach (['coordinates', 'footprint'] as $field) {
            if (json_encode($row->$field) !== json_encode($node->$field)) {
                throw new RuntimeException("Map geometry differs on $id.$field");
            }
        }
        $reference = [$id, $object->root_id, $object->parent_id, $object->name, $object->node_type,
            $object->status, $object->visibility, $object->revision, $object->owner_user_id, $object->building_kind,
            $object->position_x, $object->position_y];
        economyCheck($object->id === $id && $reference === [
            $node->id, $node->root_id, $node->parent_id, $node->name, $node->type, $node->status, $node->visibility,
            $node->revision, $node->owner->id, $node->details->building_kind, $node->coordinates->x, $node->coordinates->y,
        ], "object and node agree on identity, revision and coordinates for $id");
        $card = clone $row;
        unset($card->childIds, $card->children_loaded);
        $card->map = $node->map; // Bounds have already been checked above.
        if ($card != $node) throw new RuntimeException("Navigation differs from the authorised card for $id");
        economyCheck($node->owned_by_me === $owner && $node->permissions->manage === $owner
            && $row->owner->owned_by_me === $owner, 'permissions follow the current owner');
        if (!$owner) {
            $private = array_flip(['settings_json', 'area', 'exposure_class', 'budget', 'balances', 'budget_tree',
                'other_recipients', 'wallet_credit', 'email', 'auth_key']);
            foreach ([$object, $node, $row, $node->details, $row->owner, $row->owner->user] as $part) {
                if (array_intersect_key((array)$part, $private)) throw new RuntimeException("Private field exposed on $id");
            }
        }
    }
}
