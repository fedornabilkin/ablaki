<?php
use common\modules\world\models\domain\{WalkGeometry,WorldMapGeometry};
$data=json_decode(fgets(STDIN),true,512,JSON_THROW_ON_ERROR);
if ($data['pg16']!==1 || $data['read_only']!==1 || $data['primary_server']!==1) exit(2);
foreach (['multi','active_multi','valid','absent','empty','invalid','bad_shape','single_invalid','active_blocked'] as $key) $data[$key]=0;
while (($line=fgets(STDIN))!==false) {
    $node=json_decode($line,true,512,JSON_THROW_ON_ERROR);
    $x=$node['position_x']; $y=$node['position_y'];
    try {
        $polygon=WorldMapGeometry::normalize($node['footprint_json'],$x,$y);
        $multi=count(WorldMapGeometry::cells($polygon,$x,$y))>1;
    } catch (Throwable $e) { ++$data['bad_shape']; continue; }
    $cfg=json_decode($node['settings_json'],true);
    try {
        $pairs=WalkGeometry::doors($node);
        $status=!is_array($cfg) ? 'invalid' : ($pairs ? 'valid' : (array_key_exists('walk_entrances',$cfg) ? 'empty' : 'absent'));
    } catch (Throwable $e) { $status='invalid'; }
    if (!$multi) { if ($status==='invalid') ++$data['single_invalid']; continue; }
    ++$data['multi']; ++$data[$status];
    if ($node['active']) { ++$data['active_multi']; if ($status!=='valid') ++$data['active_blocked']; }
}
if (!feof(STDIN)) exit(2);
foreach ($data as $key=>$v) if (!preg_match('/^[a-z][a-z0-9_]+$/D',$key) || !is_int($v) || $v<0) exit(3);
echo json_encode($data,JSON_THROW_ON_ERROR);
