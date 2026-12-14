<?php
use common\modules\world\models\domain\WorldSnapshot;

$domain = dirname(__DIR__, 2) . '/common/modules/world/models/domain';
require $domain . '/WorldComponent.php';
require $domain . '/WorldVisitor.php';
require $domain . '/WorldComposite.php';
require $domain . '/WorldSnapshotVisitor.php';
require $domain . '/WorldSnapshot.php';

$base = ['server_time' => 100, 'capabilities' => ['world_read' => true]];
$empty = WorldSnapshot::fromPage($base + ['navigation' => null, 'map' => null]);
if ($empty !== ['contract_version' => 1, 'tree_version' => 1, 'server_time' => 100,
    'capabilities' => $base['capabilities'], 'focus_id' => null, 'world' => null]) {
    throw new RuntimeException('An empty world must not synthesize a focus or map.');
}

$node = static fn(int $id, ?int $parent, int $count): array => [
    'id' => $id, 'parent_id' => $parent, 'root_id' => 1, 'type' => $parent ? 'PLOT' : 'WORLD',
    'code' => null, 'name' => "Node $id", 'label' => "Node $id", 'child_count' => $count,
    'descendant_count' => $count, 'population_total' => 0, 'coordinates' => null, 'footprint' => null,
    'status' => 'active', 'visibility' => 'public', 'revision' => 1, 'portable' => false,
    'details' => (object)[], 'permissions' => ['manage' => false], 'actions' => [],
    'owned_by_me' => false, 'has_finances' => false, 'map' => ['width' => 3, 'height' => 3],
];
$root = $node(1, null, 3);
$focus = $node(2, 1, 2);
$focus['revision'] = 2;
$page = $base + [
    'navigation' => ['node' => $focus, 'breadcrumbs' => [$root, $node(2, 1, 2)],
        'siblings' => ['items' => [$node(3, 1, 1), $node(2, 1, 2)]]],
    'map' => ['items' => [$node(5, 2, 0), $node(4, 2, 0)], 'cells' => [], 'equipment_cells' => [],
        'can_expand' => false, 'exploration' => null, 'pricing' => [], 'internal' => 'hidden'],
];
$snapshot = WorldSnapshot::fromPage($page);
$world = $snapshot['world'];
[$selected, $sibling] = $world['children'];
if ($snapshot['focus_id'] !== 2 || array_column($world['children'], 'id') !== [2, 3]
    || array_column($selected['children'], 'id') !== [5, 4] || $selected['state']['revision'] !== 2
    || $world['children_loaded'] || $sibling['children_loaded'] || !$selected['children_loaded']
    || !$selected['children'][0]['children_loaded'] || $selected['children'][0]['children'] !== []) {
    throw new RuntimeException('Overlapping page sections must preserve order, focus and partial branches.');
}
if ($world['map'] !== $root['map'] || $sibling['map'] !== $root['map']
    || $selected['map'] !== $focus['map'] + ['cells' => [], 'equipment_cells' => [], 'can_expand' => false,
        'exploration' => null, 'pricing' => []]) {
    throw new RuntimeException('Only the focus may receive the selected map fields, including nulls.');
}

$page['navigation']['breadcrumbs'][0]['parent_id'] = 2;
try {
    WorldSnapshot::fromPage($page);
    throw new RuntimeException('A cyclic page must fail closed.');
} catch (LogicException $expected) {
    // Both the original page builder and the shared composite reject a cyclic path.
}
echo "PASS empty, overlapping, partial and cyclic world snapshots\n";
