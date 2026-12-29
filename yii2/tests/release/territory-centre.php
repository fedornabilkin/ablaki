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
    $tree = new \common\modules\world\models\domain\WorldTree($db);
    $bind = static fn() => $move->binding($tree->get($map),$tree->get($child->parent_id),$cells(),[]);
    economyCheck($bind()===null,'legacy collision suppresses the physical centre binding');
    $case = $db->beginTransaction();
    try {
        $p = $where + ['x'=>0,'y'=>-1];
        $db->createCommand()->delete('world_map_cell',$p)->execute();
        $new = $move->plan($map);
        economyCheck(($new['x']??null)===0 && $new['y']===-1 && count($new['grants'])===1 && !$new['grants'][0]['previous'],
            'nearest orthogonal tie uses y then x on unexplored destination');
        $db->createCommand()->insert('world_map_cell',$p+['state'=>'discovered','price'=>'0.0000','created_at'=>time(),'updated_at'=>time()])->execute();
        $known = $move->plan($map);
        economyCheck($known['grants'][0]['previous']['state']==='discovered','grant a surveyed destination without a charge');
        $db->createCommand()->update('world_map_cell',['state'=>'open','price'=>'2.0000'],$p)->execute();
        $paid = $move->plan($map);
        economyCheck(!$paid['grants'] && $paid['x']===0 && $paid['y']===-1,'prefer a paid destination on an equal distance');
        $move->apply($paid);
        economyCheck($bind()===$map && (float)(new Query())->from('world_map_cell')->select('price')->where($p)->scalar($db)===2.0,
            'keep the purchase and return the real parent ID');
        $template = \common\modules\world\models\NodeTemplate::requireOne(['id'=>$room->template_id]);
        try {
            \common\modules\world\models\NodeFactory::create($template,$child,9004,'','collision-retry',['x'=>0,'y'=>0]);
            throw new LogicException('Centre was reused.');
        } catch (\common\modules\world\support\GameError $e) { economyCheck($e->reason==='TERRITORY_CENTRE','no new centre collision'); }
    } finally { $case->rollBack(); }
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
            fixtureTrigger($db,'centre_abort','UPDATE','world_node',null,"OLD.id=$node");
            try { $move->apply($plan); throw new LogicException('Unexpected translation'); }
            catch (RuntimeException $e) { economyCheck($cells()===$before && $read()===$old,'lost update rolls grants back'); }
            dropFixtureTrigger($db,'centre_abort','world_node');
            $conflict = $db->beginTransaction();
            $db->createCommand()->update('world_node',['owner_user_id'=>9001],['id'=>$node])->execute();
            economyCheck($move->plan($map)['status']==='owner','foreign occupant excluded');
            try { $move->apply($plan); throw new LogicException('Stale plan accepted'); }
            catch (RuntimeException $e) { economyCheck(str_contains($e->getMessage(),'changed'),'stale plan refused'); }
            $conflict->rollBack();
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
            $move->apply($plan);
            $move->apply($move->plan($map));
            economyCheck($cells()===$rows,'no second grant');
        } finally { $tx->rollBack(); }
    }
})($db,$child,$room);
