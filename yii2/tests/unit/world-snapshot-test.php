<?php
use common\modules\world\models\domain\{WorldComposite, WorldSnapshotVisitor};

$domain = dirname(__DIR__, 2) . '/common/modules/world/models/domain';
require $domain . '/WorldComponent.php';
require $domain . '/WorldVisitor.php';
require $domain . '/WorldComposite.php';
require $domain . '/WorldSnapshotVisitor.php';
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
$cards = [$root, $focus, $node(3, 1, 1), $node(5, 2, 0), $node(4, 2, 0)];
$map = ['cells' => [], 'equipment_cells' => [], 'can_expand' => false, 'exploration' => null, 'pricing' => []];
$world = WorldComposite::tree($cards, 1)->accept(new WorldSnapshotVisitor(2, $map));
[$selected, $sibling] = $world['children'];
if (array_column($world['children'], 'id') !== [2, 3]
    || array_column($selected['children'], 'id') !== [5, 4] || $selected['revision'] !== 2
    || $world['children_loaded'] || $sibling['children_loaded'] || !$selected['children_loaded']
    || !$selected['children'][0]['children_loaded'] || $selected['children'][0]['children'] !== []) {
    throw new RuntimeException('The world snapshot must preserve order, focus and partial branches.');
}
if ($world['map'] !== $root['map'] || $sibling['map'] !== $root['map']
    || $selected['map'] !== $focus['map'] + ['cells' => [], 'equipment_cells' => [], 'can_expand' => false,
        'exploration' => null, 'pricing' => []]) {
    throw new RuntimeException('Only the focus may receive the selected map fields, including nulls.');
}

echo "PASS partial branches and focus map in the world snapshot\n";
