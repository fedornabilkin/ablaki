<?php
use common\modules\world\models\domain\WorldTerrain;
require_once dirname(__DIR__, 2) . '/common/modules/world/models/domain/WorldTerrain.php';

foreach (range(1, 128) as $id) {
    $city = ['id'=>$id, 'root_id'=>1, 'node_type'=>'SETTLEMENT'];
    $land = WorldTerrain::grid($city);
    if ($land !== WorldTerrain::grid($city) || count(array_unique(str_split($land))) !== 6) throw new RuntimeException('Each city needs all six resources.');
    foreach (range(0, 5) as $k) {
        $open = [strpos($land, (string)$k)]; $seen = [];
        while ($open) {
            $i = array_pop($open);
            if (isset($seen[$i])) continue;
            $seen[$i] = true;
            foreach ([$i-5,$i+5,$i-1,$i+1] as $n) {
                if ($n >= 0 && $n < 25 && abs($i % 5 - $n % 5) <= 1 && $land[$n] === (string)$k) $open[] = $n;
            }
        }
        if (count($seen) < 2 || count($seen) !== substr_count($land, (string)$k)) throw new RuntimeException('Disconnected city resource.');
    }
    for ($i = 0; $i < 25; ++$i) {
        $camp = ['node_type'=>'PLOT', 'plot_kind'=>'campsite', 'parent_id'=>$id, 'root_id'=>1,
            'position_x'=>$i % 5 - 2, 'position_y'=>intdiv($i, 5) - 2];
        $grid = WorldTerrain::grid($camp);
        if (substr_count($grid, $land[$i]) < 15 || $grid !== WorldTerrain::grid($camp + ['name'=>'new']))
            throw new RuntimeException('Unexpected camp resource distribution.');
        if ($grid !== WorldTerrain::grid(['terrain_v1'=>$grid, 'parent_id'=>11] + $camp)) throw new RuntimeException('Saved terrain changed.');
        for ($j=0; $j<25; ++$j) {
            $x = $j % 5 - 2; $y = intdiv($j,5) - 2;
            if ($grid[$j] !== $land[$i]) {
                $n = $i + ($x === -2 ? -1 : ($x === 2 ? 1 : ($y === -2 ? -5 : ($y === 2 ? 5 : 0))));
                if ($n < 0 || $n > 24 || abs($i % 5 - $n % 5) > 1 || $grid[$j] !== $land[$n]) throw new RuntimeException('Wrong fringe.');
            }
            if ($i !== 12) continue;
            $child = ['node_type'=>'BUILDING','position_x'=>$x,'position_y'=>$y];
            $room = ['node_type'=>'CHEST','position_x'=>2,'position_y'=>-2];
            if (WorldTerrain::focus([$city,$camp,$child,$room]) !== str_repeat($grid[$j],25)) throw new RuntimeException('Interior changed ground.');
        }
    }
}
