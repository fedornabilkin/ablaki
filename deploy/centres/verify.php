<?php
$r+=json_decode($db->createCommand($sql)->queryScalar(),true,64,JSON_THROW_ON_ERROR);
$sites=(new Query())->from('world_node')->where(['node_type'=>'PLOT','plot_kind'=>'campsite','status'=>'active'])->indexBy('id')->all($db);
$maps=(new Query())->from('world_node')->where(['parent_id'=>array_keys($sites)])->andWhere(['<>','status','archived'])->indexBy('id')->all($db);
if(count($maps)!==$r['objects'] || count($sites)!==$r['camps'] || count($maps)>250) throw new LogicException('centres.scope');
$service=new TerritoryCentre($db);
$places=new PlacementProvisioner($db);
$r+=array_fill_keys(explode(' ','bound clear node_match item_match storage_links grants_match prior_owned_match prior_owned l5_open l5_paid l5_discovered l6_open l6_discovered l6_paid l7_open l7_paid'),0);
foreach ($maps as $id=>$row) {
    $cells=(new Query())->from('world_map_cell')->where(['parent_id'=>$id])->all($db);
    $camp=$sites[$row['parent_id']];
    $r['bound']+=(int)($service->binding($row,$camp,$cells,$places->equipmentCells($id))===$id);
    $r['clear']+=(int)($service->plan($id)['status']==='clear');
}
$inside=(new Query())->from('world_node')->where(['parent_id'=>array_keys($maps)])->andWhere(['<>','status','archived'])->indexBy('id')->all($db);
foreach (['l5'=>$sites,'l6'=>$maps,'l7'=>$inside] as $k=>$rows) {
    foreach ((new Query())->select(['id','state','price'])->from('world_map_cell')->where(['parent_id'=>array_keys($rows)])->all($db) as $cell) {
        if (!in_array($cell['state'],['open','discovered'],true)) throw new LogicException('centres.state');
        ++$r[$k.'_'.$cell['state']];
        if ((float)$cell['price']>0) ++$r[$k.'_paid'];
    }
}
$dir=common\services\user\FinancialMaintenance::directory().'/yard-c97d43e10b822c9091c2fc4d51bb9e8cfa1fedec';
foreach (['before','forward'] as $name) {
    $path=$dir.'/'.$name.'.json';
    if (!is_file($path) || is_link($path) || fileperms($path)&077) throw new LogicException('centres.journal');
}
$base=json_decode(file_get_contents($dir.'/before.json'),true,128,JSON_THROW_ON_ERROR);
$applied=json_decode(file_get_contents($dir.'/forward.json'),true,128,JSON_THROW_ON_ERROR);
if ($applied['seal']!==hash_file('sha256',$dir.'/before.json')) throw new LogicException('centres.seal');
foreach ($base['plans'] as $p) {
    if ($p['kind']==='node') {
        $r['node_match']+=(int)(new Query())->from('world_node')->where(['id'=>$p['node'],'parent_id'=>$p['parent'],
            'position_x'=>$p['x'],'position_y'=>$p['y'],'owner_user_id'=>$p['owner']])->exists($db);
    } else {
        $r['item_match']+=(int)(new Query())->from('craft_inventory')->where(['id'=>$p['inventory'],'storage_id'=>$p['store'],
            'slot'=>$p['slot'],'user_id'=>$p['owner'],'item_id'=>$p['item']])->exists($db);
        $r['storage_links']+=(int)(new Query())->from('craft_storage')->where(['container_inventory_id'=>$p['inventory'],
            'owner_user_id'=>$p['owner'],'status'=>'active'])->exists($db);
    }
    foreach ($p['grants'] as $g) $r['grants_match']+=(int)(new Query())->from('world_map_cell')->where([
        'parent_id'=>$p['parent'],'x'=>$g['x'],'y'=>$g['y'],'price'=>'0.0000','state'=>'open'])->exists($db);
}
foreach ($base['before']['cells'] as $c) if ($c['state']==='open') {
    ++$r['prior_owned'];
    $r['prior_owned_match']+=(int)(new Query())->from('world_map_cell')->where(array_intersect_key($c,array_flip([
        'id','parent_id','x','y','price','operation_id','created_at','state'])))->exists($db);
}
$tx->rollBack();
ksort($r);
echo json_encode(array_map('intval',$r),JSON_THROW_ON_ERROR),"\n";
