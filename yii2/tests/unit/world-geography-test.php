<?php
use common\modules\world\models\domain\LegacyFiveGrid;
$domain = dirname(__DIR__,2).'/common/modules/world/models/domain/';
require_once $domain.'LegacyFiveGrid.php';
require_once $domain.'WorldMapGeometry.php';
require_once dirname(__DIR__,2).'/common/modules/world/support/CanonicalJson.php';

$map = ['map_width'=>12,'map_height'=>12,'map_origin_x'=>-6,'map_origin_y'=>-6];
$child = ['id'=>8,'position_x'=>5,'position_y'=>5,'footprint_json'=>null];
$children = [$child,['id'=>7]+$child];
$cells = [['id'=>30,'x'=>5,'y'=>5,'state'=>'open'],['id'=>31,'x'=>-6,'y'=>-6,'state'=>'open']];
$plan = LegacyFiveGrid::plan($map,$children,$cells,[1]);
if ($plan !== LegacyFiveGrid::plan($map,array_reverse($children),array_reverse($cells),[1])
    || count($plan['moves']) !== 2 || $plan['collisions'] !== 1 || $plan['moves'][8] === $plan['moves'][7]
    || $plan['tiles'][31] !== ['x'=>-2,'y'=>-2] || $plan['tiles'][30] !== ['x'=>2,'y'=>2]) {
    throw new RuntimeException('Overlapping objects must be split stably, preserving the equipment slot.');
}
if (LegacyFiveGrid::plan($map,[],array_fill(0,26,$cells[0]),[]) !== null
    || LegacyFiveGrid::plan($map,[],[],[26]) !== null) throw new RuntimeException('Capacity checks must not discard rows.');
$polygon = [['x'=>4,'y'=>4],['x'=>6,'y'=>4],['x'=>6,'y'=>5],['x'=>4,'y'=>5]];
$part = ['position_x'=>4,'position_y'=>4,'footprint_json'=>json_encode($polygon)]+$child;
$moved = LegacyFiveGrid::plan($map,[$part],[],[])['moves'][8];
$vertices = json_decode($moved['footprint_json'],true);
if ($vertices[1]['x']-$vertices[0]['x']!==2 || $vertices[0]['x']!==$moved['position_x']) throw new RuntimeException('Footprint distorted.');
