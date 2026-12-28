<?php
use common\modules\world\models\domain\WorldTerrain;
require_once dirname(__DIR__, 2) . '/common/modules/world/models/domain/WorldTerrain.php';

$city = ['id'=>10, 'root_id'=>1, 'node_type'=>'SETTLEMENT'];
$land = WorldTerrain::grid($city);
if (count(array_unique(str_split($land))) !== 6) throw new RuntimeException('Each city needs all six resources.');
for ($i = 0; $i < 25; ++$i) {
    $camp = ['node_type'=>'PLOT', 'plot_kind'=>'campsite', 'parent_id'=>10, 'root_id'=>1,
        'position_x'=>$i % 5 - 2, 'position_y'=>intdiv($i, 5) - 2];
    $grid = WorldTerrain::grid($camp);
    if ($grid[12] !== $land[$i] || substr_count($grid, $land[$i]) !== 15 || $grid !== WorldTerrain::grid($camp + ['name'=>'new']))
        throw new RuntimeException('Camps must inherit the resource at their actual coordinates.');
    if ($grid !== WorldTerrain::grid(['terrain_v1'=>$grid, 'parent_id'=>11] + $camp)) throw new RuntimeException('Saved terrain changed.');
}
