<?php
use common\modules\world\models\domain\{BuildSite, PlacementMap};
use common\modules\world\modules\craft\models\domain\{EquipmentSlot, ItemCharacteristics, ItemProfile};
use common\modules\world\support\GameError;

$world = dirname(__DIR__, 2) . '/common/modules/world/';
require $world . 'support/GameError.php';
require $world . 'domain/ConstructionTime.php';
require $world . 'models/domain/ExplorationCatalog.php';
require $world . 'models/domain/AutomationElixir.php';
foreach (['WorldLayout','WorldMapGeometry','PlacementMap','BuildSite'] as $name) require $world . "models/domain/$name.php";
foreach (['ItemProfile','EquipmentSlot','ItemCharacteristics'] as $name) require $world . "modules/craft/models/domain/$name.php";
function expectPlacement(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function rejectPlacement(callable $run, string $reason): void
{
    try { $run(); } catch (GameError $err) { expectPlacement($err->reason === $reason, $err->reason); return; }
    throw new RuntimeException("Expected $reason");
}

$bounds = ['map_width'=>5,'map_height'=>5,'map_origin_x'=>-2,'map_origin_y'=>-2];
$poly = '[{"x":0,"y":1},{"x":2,"y":1},{"x":2,"y":2},{"x":0,"y":2}]';
$children = [['position_x'=>0,'position_y'=>1,'footprint_json'=>$poly]];
$map = new PlacementMap($bounds, $children, [1], [['x'=>2,'y'=>2,'state'=>'open'],['x'=>1,'y'=>0,'state'=>'discovered']], true);
expectPlacement(BuildSite::point(['x'=>'-1','y'=>'0']) === ['x'=>-1,'y'=>0] && BuildSite::point([]) === null, 'preview address');
foreach ([['x'=>'1'], ['y'=>0,'x'=>[]], ['x'=>'3.1','y'=>0], ['x'=>0,'y'=>'1000001']] as $query) {
    rejectPlacement(fn()=>BuildSite::point($query), 'INVALID_MAP_CELL');
}
expectPlacement($map->coordinates(25) === ['x'=>2,'y'=>2] && $map->coordinates(26) === null, 'slot address');
$map->assertBuildCell(2,2);
$map->assertBuildCell(-1,-1,true);
rejectPlacement(fn()=>$map->assertBuildCell(-1,-1), 'MAP_CELL_CLOSED');
rejectPlacement(fn()=>$map->assertBuildCell(1,0,true), 'MAP_CELL_CLOSED');
rejectPlacement(fn()=>$map->assertFree(3,0), 'OUTSIDE_MAP');
rejectPlacement(fn()=>$map->assertFree(0,0), 'TERRITORY_CENTRE');
rejectPlacement(fn()=>$map->assertFree(1,1), 'MAP_CELL_OCCUPIED');
rejectPlacement(fn()=>$map->assertFree(-2,-2), 'MAP_CELL_OCCUPIED');
rejectPlacement(fn()=>$map->assertFootprint('[{"x":-1,"y":1},{"x":1,"y":1},{"x":1,"y":2},{"x":-1,"y":2}]', -1, 1), 'MAP_CELL_OCCUPIED');
foreach ([[1,0],[-1,0],[0,1],[0,-1]] as [$x,$y]) {
    $cells = array_map(fn($i)=>['x'=>$x*$i,'y'=>$y*$i,'state'=>'open'], [0,1,2]);
    $yard = new PlacementMap($bounds, [], [], $cells, true);
    foreach ([1,2] as $i) $yard->assertBuildCell($i*$x,$i*$y);
    rejectPlacement(fn()=>$yard->assertBuildCell(0,0), 'TERRITORY_CENTRE');
}

$base = ['id'=>1,'active'=>1,'code'=>'classic-bench','kind'=>'station'];
$station = ['name'=>'Bench'];
$slot = ['size'=>1,'slot_type'=>'equipment','exposure_class'=>'covered','status'=>'active','compatibility_json'=>'{}'];
$rule = new EquipmentSlot($slot);
$plot = ['node_type'=>'PLOT'];
$bench = ItemProfile::fromRows($base, $station);
$anvil = ItemProfile::fromRows(['code'=>'classic-anvil'] + $base, $station);
$chest = ItemProfile::fromRows(['storage_kind'=>'chest','code'=>'classic-chest'] + $base);
$material = ItemProfile::fromRows(['kind'=>'material','code'=>'ore'] + $base);
$bed = ItemProfile::fromRows(['code'=>'classic-bed'] + $base, null, ['exposures_json'=>'["indoor"]','lodging'=>1]);
foreach ([$bench,$anvil] as $item) {
    expectPlacement(!$rule->incompatibleAt($item,$plot,'forge',true), 'forge accepts tools');
    expectPlacement((bool)$rule->incompatibleAt($item,$plot,'forge',false), 'inactive ancestor');
}
expectPlacement(!$rule->incompatibleAt($bench,$plot,'forest-plot',true) && $rule->incompatibleAt($anvil,$plot,'forest-plot',true)
    && !$rule->incompatibleAt($anvil,$plot,'mine',true) && $rule->incompatibleAt($bench,$plot,'mine',true), 'special worksite pairs');
$list = new EquipmentSlot(['compatibility_json'=>'{"item_codes":["classic-bench","classic-bed"]}'] + $slot);
expectPlacement(!$list->incompatibleAt($bench,$plot,'mine',true) && $list->incompatibleAt($anvil,$plot,'mine',true)
    && $list->mismatch($bed) && $bed->lodging, 'allowlist cannot bypass exposure');
expectPlacement(!(new EquipmentSlot(['exposure_class'=>'indoor']+$slot))->mismatch($bed), 'bed indoors');
expectPlacement((new EquipmentSlot(['status'=>'closed']+$slot))->mismatch($chest) !== null && $rule->mismatch($material) !== null, 'disabled slot, material');
expectPlacement((new EquipmentSlot(['compatibility_json'=>'{']+$slot))->mismatch($bench) !== null, 'damaged compatibility');
foreach ([[$base,$station,null],[['storage_kind'=>'chest']+$base,null,null],[$base,null,['exposures_json'=>'[]','lodging'=>1]],[['kind'=>'material']+$base,null,null]] as [$row,$stationRow,$ruleRow]) {
    $item = ItemProfile::fromRows($row,$stationRow,$ruleRow);
    expectPlacement($item == ItemProfile::fromRows(['icon'=>'missing']+$row,$stationRow,$ruleRow), 'icon independence');
    expectPlacement(ItemCharacteristics::describe([$row],[1=>$item]) === ItemCharacteristics::describe([['icon'=>'unknown']+$row],[1=>$item]), 'stable public traits');
}
foreach (['industry','bed','unknown'] as $icon) {
    $changed = ItemProfile::fromRows(['icon'=>$icon,'code'=>'classic-anvil'] + $base, $station);
    expectPlacement($changed->placementGroup() === 'equipment' && $changed->placeable(), 'station independent of icon');
}
expectPlacement($bed->placementGroup() === 'furnishing' && $chest->placementGroup() === 'furnishing', 'indoor items');
expectPlacement($material->placementGroup(true) === 'nature' && !$material->placeable(), 'seed group is not permission');
foreach ([['material','world-magic-herb','nature'], ['tool','classic-axe','equipment'],
    ['consumable','world-builder-elixir','equipment'], ['consumable','world-travel-ration','furnishing']] as [$kind,$code,$group]) {
    $profile = ItemProfile::fromRows(compact('kind','code') + $base);
    expectPlacement($profile->placementGroup() === $group && !$profile->placeable(), 'catalogue only: ' . $code);
}
echo "PASS placement geometry, template address and equipment compatibility\n";
