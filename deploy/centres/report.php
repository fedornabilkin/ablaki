<?php
$r+=json_decode($db->createCommand($sql)->queryScalar(),true,64,JSON_THROW_ON_ERROR);
$sites=(new Query())->from('world_node')->where(['node_type'=>'PLOT','plot_kind'=>'campsite','status'=>'active'])->indexBy('id')->all($db);
$maps=(new Query())->from('world_node')->where(['parent_id'=>array_keys($sites)])->andWhere(['<>','status','archived'])->orderBy('id')->indexBy('id')->all($db);
if(count($maps)!==$r['objects'] || count($sites)!==$r['camps'] || count($maps)>250) throw new LogicException('centres.scope');
$service=new TerritoryCentre($db);
$upgrade=new TerritoryUpgrade($db);
$places=new PlacementProvisioner($db);
$r+=array_fill_keys(explode(' ','standard_sites clear move incamps exceptions orthogonal diagonal farther gifts discovered unexplored paid_destination owned_destination same_owner bound invalid_origin invalid_plan repeated_plan l5_open l5_paid l5_discovered l5_promote l6_open l6_discovered l6_paid l7_nodes l7_geometry l7_owner l7_paid l7_open l7_discovered'),0);
$changes=$itemCamps=[];
$slotCheck=new SlotProjection($db);
$r+=array_fill_keys(explode(' ','slot_ready slot_orthogonal slot_diagonal slot_farther slot_discovered slot_unexplored slot_open slot_contents slot_chest slot_station slot_furniture slot_exceptions slot_repeat'),0);
foreach ($sites as $camp) {
    $r['standard_sites']+=(int)($camp['map_width']==5 && $camp['map_height']==5 && $camp['map_origin_x']==-2 && $camp['map_origin_y']==-2 && $camp['owner_user_id']);
}
foreach ($maps as $id=>$row) {
    $cellRows=(new Query())->from('world_map_cell')->where(['parent_id'=>$id])->all($db);
    $camp=$sites[$row['parent_id']];
    $bound=$service->binding($row,$camp,$cellRows,$places->equipmentCells($id));
    $r['bound']+=(int)($bound===$id);
    try { $p=$service->plan($id); }
    catch (\RuntimeException|\JsonException $error) { ++$r['exceptions']; ++$r['invalid_origin']; continue; }
    if ($p['status']==='clear') { ++$r['clear']; continue; }
    if ($p['status']==='equipment') {
        $itemCamps[$camp['id']]=true;
        $q=$slotCheck->inspect($camp,$row);
        if (isset($q['why'])) {
            ++$r['slot_exceptions'];
            $key='review_'.$q['why'];
            $r[$key]=($r[$key]??0)+1;
        } else {
            ++$r['slot_ready'];
            if ($q===$slotCheck->inspect($camp,$row)) ++$r['slot_repeat'];
            ++$r['slot_'.$q['kind']];
            ++$r['slot_'.$q['prior']];
            $r['slot_contents']+=$q['contents'];
            ++$r[$q['score'][0]===1?'slot_orthogonal':($q['score'][0]===2?'slot_diagonal':'slot_farther')];
        }
    }
    if ($p['status']!=='move') {
        ++$r['exceptions'];
        $key='skip_'.$p['status'];
        $r[$key]=($r[$key]??0)+1;
        continue;
    }
    ++$r['move'];
    $changes[$p['camp']]=true;
    $node=(new Query())->from('world_node')->where(['id'=>$p['node']])->one($db);
    $d=($p['x']-$node['position_x'])**2+($p['y']-$node['position_y'])**2;
    ++$r[$d===1?'orthogonal':($d===2?'diagonal':'farther')];
    $r['same_owner']+=(int)($camp['owner_user_id']==$row['owner_user_id'] && $row['owner_user_id']==$node['owner_user_id']);
    if ($p===$service->plan($id)) ++$r['repeated_plan'];
    $shape=WorldMapGeometry::cells($p['polygon'],$p['x'],$p['y']);
    foreach ($shape as $position) {
        $x=$position['x']; $y=$position['y'];
        if ((!$x&&!$y) || !WorldLayout::contains($row,$x,$y)) ++$r['invalid_plan'];
        $cell=(new Query())->from('world_map_cell')->where(['parent_id'=>$id,'x'=>$x,'y'=>$y])->one($db);
        if ($cell && $cell['state']==='open') {
            ++$r['owned_destination'];
            if ((float)$cell['price']>0) ++$r['paid_destination'];
        }
    }
    foreach ($p['grants'] as $g) {
        ++$r['gifts'];
        ++$r[$g['previous']?'discovered':'unexplored'];
    }
}
$r['incamps']=count($changes);
$r['slot_camps']=count($itemCamps);
$r['total_camps_affected']=count($itemCamps+$changes);
$inside=(new Query())->from('world_node')->where(['parent_id'=>array_keys($maps)])->andWhere(['<>','status','archived'])->indexBy('id')->all($db);
foreach ($inside as $obj) {
    ++$r['l7_nodes'];
    if ($obj['map_width']!=5 || $obj['map_height']!=5 || $obj['map_origin_x']!=-2 || $obj['map_origin_y']!=-2) ++$r['l7_geometry'];
    if ($obj['owner_user_id']!=$maps[$obj['parent_id']]['owner_user_id']) ++$r['l7_owner'];
}
foreach (['l5'=>$sites,'l6'=>$maps,'l7'=>$inside] as $k=>$rows) {
    foreach ((new Query())->select(['id','state','price'])->from('world_map_cell')->where(['parent_id'=>array_keys($rows)])->all($db) as $cell) {
        if (!in_array($cell['state'],['open','discovered'],true)) throw new LogicException('centres.state');
        ++$r[$k.'_'.$cell['state']];
        if ((float)$cell['price']>0) ++$r[$k.'_paid'];
        if ($k==='l5' && $cell['state']==='discovered') {
            $s=$upgrade->preview((int)$cell['id'])['status'];
            $r['l5_'.$s]=($r['l5_'.$s]??0)+1;
        }
    }
}
$tx->rollBack();
ksort($r);
echo json_encode(array_map('intval',$r),JSON_THROW_ON_ERROR),"\n";
