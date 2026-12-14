<?php

use common\modules\world\models\domain\{WorldComponent, WorldComposite, WorldVisitor};

/** Walk the received links, without rebuilding a different tree by parent_id. */
final class FixtureNavigationVisitor implements WorldVisitor
{
    public static function branch(object $node): WorldComposite
    {
        $record = (array)$node;
        unset($record['children']);
        return new WorldComposite($record, array_map(self::branch(...), $node->children));
    }

    public function visit(WorldComponent $component): array
    {
        $record = $component->record();
        $record['childIds'] = array_map(static fn(WorldComponent $child) => $child->record()['id'], $component->children());
        $result = [$record['id'] => (object)$record];
        foreach ($component->children() as $child) {
            $branch = $child->accept($this);
            if ($child->record()['parent_id'] !== $record['id'] || array_intersect_key($branch, $result)) {
                throw new RuntimeException('Navigation contains a duplicate ID or a broken edge');
            }
            $result += $branch;
        }
        return $result;
    }
}

function checkWorldRegionPages(string $token, object $root): void
{
    $path = "nodes/$root->id";
    $card = worldRead($path, $token);
    $page = worldRead("$path/navigation", $token, ['include' => 'map']);
    $regions = array_column($page->map->items, null, 'code');
    economyCheck($root->parent_id === null && $card->parent_id === null && $page->navigation->node->parent_id === null
        && $card->id === $page->map->node_id && $card->map == $page->map->bounds
        && !$root->children_loaded && count($root->childIds) < $card->child_count,
        'the root has no parent and the path to a site is only a partial list of regions');

    $filter = ['q' => 'край', 'per-page' => 1];
    foreach ([1 => 'north', 2 => 'south'] as $number => $code) {
        $list = worldRead("$path/children", $token, $filter + ['page' => $number]);
        $meta = $list->_meta;
        economyCheck([$meta->totalCount, $meta->pageCount, $meta->currentPage, $meta->perPage] === [2, 2, $number, 1]
            && $list->items == [$regions[$code]] && !property_exists($list, 'children_loaded'),
            "region search page $number matches its map card and stays paginated");
    }
    $point = $regions['south']->coordinates;
    $box = ['bbox' => "$point->x,$point->y,$point->x,$point->y"];
    $only = worldRead("$path/children", $token, $box + $filter);
    $empty = worldRead("$path/children", $token, $box + ['q' => $regions['north']->name]);
    economyCheck($only->items == [$regions['south']] && $only->_meta->totalCount === 1
        && $empty->items === [] && $empty->_meta->totalCount === 0,
        'search and inclusive bounds both apply before counting and paging');
    [$status, , $error] = fixtureApiRequest('GET', "v1/world/$path/children", $token, ['bbox' => '1,0,-1,0']);
    economyCheck($status === 422 && $error->code === 'INVALID_VIEWPORT', 'inverted bounds are rejected');
}

function checkWorldNodeViews(string $token, int $site, int $forest, bool $owner, ?array $outline = null): void
{
    $navigation = worldRead("nodes/$site/navigation", $token, ['include' => 'tree']);
    $rows = FixtureNavigationVisitor::branch($navigation->world)->accept(new FixtureNavigationVisitor());
    economyCheck($navigation->focus_id === $site && $rows[$site]->children_loaded && $rows[$forest]->parent_id === $site,
        'the requested site and its child are linked in the navigation tree');
    $page = worldRead("nodes/$site/navigation", $token, ['include' => 'map']);
    $map = worldRead("nodes/$site/map", $token);
    economyCheck(json_encode($map) === json_encode($page->map), 'standalone and navigation maps agree for this reader');
    $focus = $rows[$site];
    economyCheck(json_encode($rows[$forest]->geo->footprint) === json_encode($outline),
        'the forest retains its exact polygon or a null footprint');
    economyCheck($focus->childIds === array_column($page->map->items, 'id')
        && $focus->map->cells == $page->map->cells && $focus->map->equipment_cells == $page->map->equipment_cells
        && $focus->map->can_expand === $page->map->can_expand && $focus->map->pricing == $page->map->pricing
        && !property_exists($rows[$forest]->map, 'cells') && !property_exists($navigation->world->map, 'cells'),
        'the map and navigation agree on ordered visible children and only the focus receives cells');
    if (!$owner) {
        checkWorldRegionPages($token, $rows[$navigation->world->id]);
        [$status, , $home] = fixtureApiRequest('GET', 'v1/world', $token, ['view' => 'home', 'include' => 'tree']);
        economyCheck($status === 200 && $home->tree_version === 1 && $home->contract_version === 1,
            'the home screen exposes the same tree contract');
        $homeNodes = FixtureNavigationVisitor::branch($home->world)->accept(new FixtureNavigationVisitor());
        economyCheck($homeNodes[$home->focus_id]->children_loaded && isset($homeNodes[$home->focus_id]->map->cells),
            'the home focus is reachable and includes a loaded map');
        $private = \common\modules\world\models\Node::requireOne(['code' => 'fixture-room']);
        [$status, , $error] = fixtureApiRequest('GET', "v1/world/nodes/$private->id/navigation", 'fresh-member', ['include' => 'tree']);
        economyCheck($status === 404 && $error->code === 'NODE_NOT_FOUND' && !property_exists($error, 'world'),
            'requesting a private focus does not expose its navigation branch');
    }
    foreach ([$site, $forest] as $id) {
        $object = worldRead("objects/$id", $token);
        $node = worldRead("nodes/$id", $token);
        $row = $rows[$id];
        $mapped = $id === $site ? $page->navigation->node : array_column($map->items, null, 'id')[$id];
        $bounds = $id === $site ? $map->bounds : $mapped->map;
        foreach (['width', 'height', 'x', 'y'] as $field) {
            if (!is_int($bounds->$field) || $bounds->$field !== $node->map->$field || $bounds->$field !== $row->map->$field) {
                throw new RuntimeException("Map bounds differ on $id.$field");
            }
        }
        foreach (['coordinates', 'footprint'] as $field) {
            if (json_encode($mapped->$field) !== json_encode($node->$field) || json_encode($row->geo->$field) !== json_encode($node->$field)) {
                throw new RuntimeException("Map geometry differs on $id.$field");
            }
        }
        $state = $row->state;
        $reference = [$id, $object->root_id, $object->parent_id, $object->name, $object->node_type,
            $object->status, $object->visibility, $object->revision, $object->owner_user_id, $object->building_kind,
            $object->position_x, $object->position_y];
        economyCheck($object->id === $id && $reference === [
            $node->id, $node->root_id, $node->parent_id, $node->name, $node->type, $node->status, $node->visibility,
            $node->revision, $node->owner->id, $node->details->building_kind, $node->coordinates->x, $node->coordinates->y,
        ] && $reference === [
            $row->id, $row->root_id, $row->parent_id, $row->name, $row->type, $state->status, $state->visibility,
            $state->revision, $row->owner->id, $state->details->building_kind, $row->geo->coordinates->x, $row->geo->coordinates->y,
        ], "object, node and navigation agree on identity, revision and coordinates for $id");
        foreach (['code', 'label', 'child_count', 'descendant_count', 'population_total', 'extensions', 'owner'] as $key) {
            if (json_encode($row->$key) !== json_encode($node->$key)) throw new RuntimeException("Navigation differs on $id.$key");
        }
        foreach (['presence_count', 'is_here', 'portable', 'can_contain_nodes', 'treasury_enabled', 'details', 'permissions', 'actions'] as $key) {
            if (json_encode($state->$key) !== json_encode($node->$key)) throw new RuntimeException("State differs on $id.$key");
        }
        economyCheck($node->owned_by_me === $owner && $node->permissions->manage === $owner
            && $row->owner->owned_by_me === $owner, 'permissions follow the current owner');
        if (!$owner) {
            $private = array_flip(['settings_json', 'area', 'exposure_class', 'budget', 'balances', 'budget_tree',
                'child_balances', 'wallet_credit', 'email', 'auth_key']);
            foreach ([$object, $node, $row, $state, $node->details, $state->details, $row->owner, $row->owner->user] as $part) {
                if (array_intersect_key((array)$part, $private)) throw new RuntimeException("Private field exposed on $id");
            }
        }
    }
}
