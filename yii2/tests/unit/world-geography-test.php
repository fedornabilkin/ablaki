<?php
use common\modules\world\models\domain\WorldGeography;

require dirname(__DIR__, 2) . '/common/modules/world/models/domain/WorldGeography.php';

$north = ['id' => 28, 'code' => 'north', 'type' => 'REGION', 'status' => 'active'];
$south = ['code' => 'south', 'id' => 36] + $north;
$world = ['type' => 'WORLD', 'code' => 'ablaki', 'id' => 17, 'children_loaded' => false,
    'children' => [$north, ['code' => 'unassigned', 'id' => 47] + $north]];
$first = WorldGeography::countries($world);
if ($first !== [['type' => 'COUNTRY', 'code' => 'severia', 'name' => 'Северия', 'parent_id' => 17,
    'children' => [['type' => 'REGION', 'id' => 28]], 'children_loaded' => false]]) {
    throw new RuntimeException('Partial country paths must only expose visible regions.');
}
$world['children_loaded'] = true;
$world['children'][] = $south;
$all = WorldGeography::countries($world);
if (count($all) !== 2 || !$all[1]['children_loaded'] || $all[1]['children'][0]['id'] !== 36
    || WorldGeography::countries(['code' => 'another-world'] + $world)
    || WorldGeography::countries(['children' => [['status' => 'archived'] + $north, ['type' => 'BUILDING'] + $south]] + $world)) {
    throw new RuntimeException('Country membership must be scoped by world and active geography.');
}
