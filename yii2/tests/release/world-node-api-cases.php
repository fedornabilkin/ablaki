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

function checkWorldNodeViews(string $token, int $site, int $forest, bool $owner): void
{
    $navigation = worldRead("nodes/$site/navigation", $token, ['include' => 'tree']);
    $rows = FixtureNavigationVisitor::branch($navigation->world)->accept(new FixtureNavigationVisitor());
    economyCheck($navigation->focus_id === $site && $rows[$site]->children_loaded && $rows[$forest]->parent_id === $site,
        'the requested site and its child are linked in the navigation tree');
    foreach ([$site, $forest] as $id) {
        $object = worldRead("objects/$id", $token);
        $node = worldRead("nodes/$id", $token);
        $row = $rows[$id];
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
