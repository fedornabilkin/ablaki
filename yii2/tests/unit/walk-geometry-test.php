<?php
use common\modules\world\models\domain\{WalkGeometry,WorldWalk};

foreach (['WalkGeometry','WorldWalk'] as $name) require_once dirname(__DIR__,2)."/common/modules/world/models/domain/$name.php";

foreach ([[5,7],[7,5],[2,3],[2,4],[1,9],[5,5],[1000,997]] as [$w,$h]) {
    $edges=[];
    foreach (WalkGeometry::overlaps($w,$h) as [$i,$j,$p]) {
        if ($p<=max($i/$w,$j/$h) || $p>=min(($i+1)/$w,($j+1)/$h)) throw new RuntimeException('Corner only');
        $edges["$i:$j"]=true;
    }
    for ($i=0;$i<$w;$i++) for ($j=0;$j<$h;$j++) {
        $touch = min(($i+1)*$h,($j+1)*$w) > max($i*$h,$j*$w);
        if (isset($edges["$i:$j"]) !== $touch) throw new RuntimeException('Unequal partitions');
    }
}
foreach (WalkGeometry::SIDES as [$dx,$dy]) {
    $a=['map_width'=>5,'map_height'=>5,'map_origin_x'=>-2,'map_origin_y'=>-2];
    $b=['map_width'=>7,'map_height'=>7,'map_origin_x'=>3,'map_origin_y'=>-4];
    $count=0;
    foreach (WalkGeometry::overlaps(5,7) as [$i,$j,$mid]) {
        [$x,$y]=WalkGeometry::edge($a,$dx,$dy,$i);
        [$u,$v]=WalkGeometry::edge($b,-$dx,-$dy,$j);
        if ($x*$dx+$y*$dy!==2 || ($u-6)*$dx+($v+1)*$dy!==-3) throw new RuntimeException('Offset side');
        $count++;
    }
    if ($count!==11) throw new RuntimeException('5:7 cardinality');
}
$node = static fn($type,$x=0)=>['node_type'=>$type,'id'=>1,'position_x'=>$x,'position_y'=>0];
foreach ([[],[$node('COUNTRY')]] as $country) {
    $city=[$node('WORLD'),...$country,$node('REGION',1),$node('SETTLEMENT',1)];
    foreach ([[],[$node('PLOT')]] as $camp) {
        $p=WorldWalk::project([...$city,...$camp,$node('BUILDING'),$node('ROOM',1)]);
        if ($p['x_mm']!==11002000) throw new RuntimeException('Depth-dependent room');
    }
}
if (WorldWalk::interpolate([[0,0],[0,3000],[5000,3000]],0.5)!==[1000,3000]) throw new RuntimeException('Cut a corner');
echo "Walk geometry checks passed.\n";
