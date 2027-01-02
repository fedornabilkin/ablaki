<?php
use common\modules\world\models\domain\{CampPlacement,PlacementMap};
use common\modules\world\models\domain\{CampSpace,SpaceTerrain,WorldWalk,WalkGeometry,WorldLayout,WorldMapGeometry};
foreach (['CampPlacement','PlacementMap','CampSpace','SpaceTerrain','WorldWalk','WalkGeometry','WorldLayout','WorldMapGeometry'] as $name) {
    require_once dirname(__DIR__,2).'/common/modules/world/models/domain/'.$name.'.php';
}
$check = static function (bool $ok, string $why) {
    if (!$ok) throw new RuntimeException($why);
};
foreach ([0,50000,-50000,-50050000] as $z) {
    $a = SpaceTerrain::chunk(1,0,$z)['heights_mm'];
    $b = SpaceTerrain::chunk(1,50000,$z)['heights_mm'];
    $c = SpaceTerrain::chunk(1,0,$z+50000)['heights_mm'];
    for ($i=0;$i<11;$i++) {
        $check($a[11*$i+10]===$b[11*$i] && $a[110+$i]===$c[$i],'Shared terrain vertices');
    }
}
$path = $coords = [];
foreach (['WORLD','COUNTRY','REGION','SETTLEMENT','PLOT','BUILDING'] as $i=>$type) {
    $n = ['id'=>$i+1,'root_id'=>1,'parent_id'=>$i ?: null,'node_type'=>$type,'position_x'=>0,'position_y'=>$i===1||$i===4?-1:0,
        'status'=>'active','map_origin_x'=>-2,'map_origin_y'=>-2,'map_width'=>5,'map_height'=>5,'footprint_json'=>null];
    $path[] = $n;
    $at = WorldWalk::project($path);
    $coords[$i+1] = ['levels'=>$i+1,'x_mm'=>$at['x_mm'],'z_mm'=>$at['y_mm']];
}
$yard = array_pop($path);
$page = ['items'=>[['id'=>6,'map_kind'=>'mine'],['id'=>7,'map_kind'=>'mine']],'terrain'=>str_repeat('4',25)];
$frame = CampSpace::project($path,[$yard],$coords,[],$page);
$check($frame['mode']==='mapped' && $frame['objects'][0]['z_mm']===-50050000 && $frame['resource_sites'][0]['kind']==='mine','nested origins, distinct resource and biome');
$front = CampSpace::project($path,[['settings_json'=>'{"camp_front_v1":3}']+$yard],$coords,[],$page);
$check($front['objects'][0]['front_mdeg']===270000 && !isset($frame['objects'][0]['front_mdeg']), 'Facade is optional and distinct from parcel axes');
$cells = array_map(fn($y)=>['x'=>0,'y'=>$y,'state'=>'open'],[-2,-1,0]);
$map = new PlacementMap([],[],[],$cells,false);
$check(CampPlacement::approach($map,0,-2,0,1) && !CampPlacement::approach($map,0,-2,1,0), 'Connected side only');
$check(!CampPlacement::approach($map,0,-2,0,1,['0:-1'=>true]), 'Keep existing approach open');
$check(!CampPlacement::approach($map,0,-2,0,-1), 'Outside plot');
$coords[7]=$coords[6];
$check(CampSpace::project($path,[$yard,['id'=>7]+$yard],$coords,[],$page)['reason']==='overlap','sibling overlap');
$coords[6]['x_mm']++;
$check(CampSpace::project($path,[$yard],$coords,[],$page)['reason']==='projection','projection mismatch');

require_once dirname(__DIR__,2).'/common/modules/world/support/GameError.php';
$input = ['turn'=>0,'size_mm'=>10000,'x_mm'=>-10000,'z_mm'=>20000,'elevation_mm'=>359,'revision'=>str_repeat('e',64)];
foreach ([0,1,2,3] as $turn) $check(CampPlacement::input(['turn'=>$turn]+$input)['turn']===$turn,'Quarter turn');
foreach ([['turn'=>-1],['turn'=>'1'],['turn'=>4],['x_mm'=>0.5],['size_mm'=>9999],['revision'=>'old'],['extra'=>1]] as $bad) {
    try { CampPlacement::input($bad+$input); throw new RuntimeException('Malformed placement accepted'); }
    catch (common\modules\world\support\GameError $e) { $check($e->reason==='INVALID_PLACEMENT','Placement error'); }
}
