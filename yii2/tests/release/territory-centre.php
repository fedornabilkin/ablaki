<?php
use common\modules\world\models\domain\{TerritoryCentre,WorldMapGeometry};
use yii\db\Query;

(static function ($db,$child,$room) {
    $move = new TerritoryCentre($db);
    $map = (int)$child->id;
    $node = (int)$room->id;
    $where = ['parent_id'=>$map];
    $cells = static fn() => (new Query())->from('world_map_cell')->where($where)->indexBy('id')->orderBy('id')->all($db);
    $read = static fn() => (new Query())->from('world_node')->where(['id'=>$node])->one($db);
    $assets = static fn() => array_map(static fn($table)=>(new Query())->from($table)->orderBy('id')->all($db),['craft_inventory','economy_account']);
    $full = $db->beginTransaction();
    try {
        $shape = json_encode([['x'=>-2,'y'=>-2],['x'=>3,'y'=>-2],['x'=>3,'y'=>3],['x'=>-2,'y'=>3]]);
        $db->createCommand()->update('world_node',['position_x'=>-2,'position_y'=>-2,'footprint_json'=>$shape],['id'=>$node])->execute();
        $old = $read(); $before = $cells();
        $plan = $move->plan($map);
        $move->apply($plan);
        economyCheck($plan['status']==='full' && $read()===$old && $cells()===$before,'no space leaves the centre and rights untouched');
    } finally { $full->rollBack(); }
    foreach ([false,true] as $multi) {
        $tx = $db->beginTransaction();
        try {
            if ($multi) {
                $shape = json_encode([['x'=>0,'y'=>0],['x'=>1,'y'=>0],['x'=>1,'y'=>2],['x'=>0,'y'=>2]]);
                $db->createCommand()->update('world_node',['footprint_json'=>$shape],['id'=>$node])->execute();
            }
            $before = $cells(); $old = $read(); $stock = $assets();
            $plan = $move->plan($map);
            economyCheck($plan['status']==='move' && $cells()===$before && $read()===$old, 'centre preview is read only '.json_encode($plan['status']));
            $conflict = $db->beginTransaction();
            $db->createCommand()->update('world_node',['owner_user_id'=>9001],['id'=>$node])->execute();
            economyCheck($move->plan($map)['status']==='owner','foreign occupant excluded');
            try { $move->apply($plan); throw new LogicException('Stale plan accepted'); }
            catch (RuntimeException $e) { economyCheck(str_contains($e->getMessage(),'changed'),'stale plan refused'); }
            $conflict->rollBack();
            fixtureTrigger($db,'centre_move_failure','UPDATE','world_node','centre move failure');
            try { $move->apply($plan); throw new LogicException('Expected rollback'); }
            catch (\yii\db\Exception $e) { economyCheck($cells()===$before && $read()===$old,'failed translation rolls back the destination grant'); }
            finally { dropFixtureTrigger($db,'centre_move_failure','world_node'); }
            $move->apply($plan);
            $after = $read();
            economyCheck($after['id']===$old['id'] && $after['owner_user_id']===$old['owner_user_id']
                && count(WorldMapGeometry::cells($after['footprint_json'],$after['position_x'],$after['position_y']))===($multi?2:1)
                && $assets()===$stock && $move->plan($map)['status']==='clear','translate the entire footprint once without touching assets');
            $rows = $cells();
            foreach ($before as $id=>$p) if ($p['state']==='open') economyCheck($rows[$id]===$p,'old entitlements unchanged');
            foreach ($plan['grants'] as $grant) {
                $new = (new Query())->from('world_map_cell')->where($where+['x'=>$grant['x'],'y'=>$grant['y']])->one($db);
                economyCheck($new['state']==='open' && (float)$new['price']===0.0, 'exact destination granted');
            }
            $move->apply($move->plan($map));
            economyCheck($cells()===$rows,'no second grant');
        } finally { $tx->rollBack(); }
    }
})($db,$child,$room);
