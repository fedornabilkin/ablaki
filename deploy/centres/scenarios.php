<?php
// The harness provides an isolated application, the slot projection and disposable PostgreSQL.
$tx=$db->beginTransaction(yii\db\Transaction::SERIALIZABLE);
try {
    $db->createCommand("SET LOCAL lock_timeout='500ms'")->execute();
    $db->createCommand("LOCK TABLE world_node,world_map_cell,world_slot,craft_storage,craft_inventory,
        inventory_reservation,equipment_reservation,craft_equipment_instance,world_node_closure
        IN SHARE ROW EXCLUSIVE MODE NOWAIT")->execute();
    $tree=new WorldTree($db);
    $node=$tree->get(51);
    $camp=$tree->get((int)$node['parent_id']);
    $map=51; $storage=31; $user=9001;
    $one=static fn($table,$criteria)=>(new Query())->from($table)->where($criteria)->one($db);
    $slot=static fn($position)=>$one('world_slot',['storage_id'=>$storage,'position'=>$position]);
    $rows=static fn($table)=>(new Query())->from($table)->orderBy($table==='world_presence'?'user_id':'id')->all($db);
    $storageRow=static fn()=>$one('craft_storage',['id'=>$storage]);
    $policy=new EquipmentPlacementPolicy($db);
    $plan=static fn()=>(new SlotProjection($db))->inspect($camp,$node);
    $read=static fn()=>(new Query())->from('world_map_cell')->where(['parent_id'=>$map])->orderBy('id')->all($db);
    $binding=static fn()=>(new TerritoryCentre($db))->binding($node,$camp,$read(),(new PlacementProvisioner($db))->equipmentCells($map));
    checkSlot($node['owner_user_id']==$user && $storageRow()['node_id']==$map && $storageRow()['kind']==='placement'
        && $db->createCommand("UPDATE world_node SET position_x=2,position_y=2 WHERE id=52 AND parent_id=51 AND position_x=0 AND position_y=0")->execute()===1,'fixture shape and occupancy');
    $add=static function ($table,$fields) use ($db) {
        $db->createCommand()->insert($table,$fields)->execute();
        return (int)$db->getLastInsertID();
    };
    foreach (['classic-chest','classic-bench','classic-bed','classic-campfire'] as $code) {
        $case=$db->beginTransaction();
        try {
            $item=$one('craft_item',['code'=>$code]);
            $id=$add('craft_inventory',['user_id'=>$user,'storage_id'=>$storage,'item_id'=>$item['id'],'item_quantity'=>1,'slot'=>13]);
            $inv=static fn()=>$one('craft_inventory',['id'=>$id]);
            checkSlot(($plan()['why']??'')==='quantity_or_owner',"$code foreign storage refused");
            $db->createCommand()->update('craft_storage',['owner_user_id'=>$user],['id'=>$storage])->execute();
            if ($code==='classic-bed') $db->createCommand()->update('world_slot',['exposure_class'=>'indoor'],['storage_id'=>$storage])->execute();
            if ($code==='classic-chest') {
                $db->createCommand()->insert('craft_container',['id'=>$id,'user_id'=>$user,'capacity'=>5,'durability'=>67,'max_durability'=>100])->execute();
                $box=$add('craft_storage',['kind'=>'chest','identity_key'=>'chest:'.$id,'owner_user_id'=>$user,'container_inventory_id'=>$id,'capacity'=>5]);
                $add('craft_inventory',['user_id'=>$user,'storage_id'=>$box,'item_id'=>1,'item_quantity'=>1,'slot'=>1,'container_id'=>$id]);
            } else {
                $add('craft_equipment_instance',['inventory_id'=>$id,'origin_inventory_id'=>$id,'unit_ordinal'=>1,'item_id'=>$item['id']]);
            }
            $p=$plan();
            checkSlot($p===$plan() && ($p['score'][0]??null)===1 && $binding()===null,"$code stable nearest destination");
            if (in_array($code,['classic-bed','classic-campfire'],true)) {
                $known=['parent_id'=>$map,'x'=>$p['score'][3],'y'=>$p['score'][2]];
                $db->createCommand()->insert('world_map_cell',$known+['state'=>'discovered','price'=>'0.0000','created_at'=>time(),'updated_at'=>time()])->execute();
                $p=$plan();
                checkSlot($p['prior']==='discovered',"$code keep previous survey");
            }
            $conflict=$db->beginTransaction();
            $db->createCommand()->update('world_slot',['status'=>'inactive'],['storage_id'=>$storage,'position'=>$p['slot']])->execute();
            checkSlot($p!==$plan(),"$code stale proposal discarded");
            $db->createCommand()->update('world_slot',['status'=>'inactive'],['storage_id'=>$storage])->execute();
            $db->createCommand()->update('world_slot',['status'=>'active'],['storage_id'=>$storage,'position'=>13])->execute();
            checkSlot(($plan()['why']??null)==='no_slot',"$code full storage refused");
            $conflict->rollBack();
            $before=$inv(); $oldCells=$read();
            $keep=static function () use ($rows,$id) {
                $state=[];
                foreach (['craft_equipment_instance','craft_container','economy_account','economy_transfer','world_slot_entitlement','inventory_movement','world_presence'] as $table)
                    $state[$table]=$rows($table);
                $state['inventory']=array_filter($rows('craft_inventory'),fn($i)=>$i['id']!=$id);
                $state['contents']=array_filter($rows('craft_storage'),fn($s)=>$s['container_inventory_id']==$id);
                return $state;
            };
            $protected=$keep();
            $loc=['parent_id'=>$map,'x'=>$p['score'][3],'y'=>$p['score'][2]];
            $grant=static function () use ($one,$loc,$db) {
                $cell=$one('world_map_cell',$loc);
                if (!$cell) $db->createCommand()->insert('world_map_cell',$loc+['state'=>'open','price'=>'0.0000','created_at'=>time(),'updated_at'=>time()])->execute();
                elseif ($cell['state']==='discovered' && $cell['price']==0)
                    $db->createCommand()->update('world_map_cell',['state'=>'open','updated_at'=>time()],$loc+['id'=>$cell['id'],'state'=>'discovered'])->execute();
            };
            $fail=$db->beginTransaction();
            $grant();
            $fail->rollBack();
            checkSlot($before===$inv() && $oldCells===$read() && $plan()===$p,"$code abort after grant");
            $grant();
            $granted=$one('world_map_cell',$loc);
            $previous=array_values(array_filter($oldCells,fn($c)=>$c['x']==$loc['x'] && $c['y']==$loc['y']));
            checkSlot($granted['state']==='open' && (!$previous || ($previous[0]['id']===$granted['id'] && $previous[0]['operation_id']===$granted['operation_id'])),"$code open exact target without replacing history");
            $policy->assertAllowed($item,$storageRow(),$slot($p['slot']));
            $tree->assertFreePosition($map,$loc['x'],$loc['y']);
            $next=new yii\db\Expression('revision+1');
            $moved=$db->createCommand()->update('craft_inventory',['slot'=>$p['slot'],'revision'=>$next],
                ['id'=>$id,'storage_id'=>$storage,'user_id'=>$user,'slot'=>13,'revision'=>$before['revision']])->execute();
            $db->createCommand()->update('craft_storage',['revision'=>$next],['id'=>$storage])->execute();
            $db->createCommand()->update('world_node',['revision'=>$next],['id'=>[$map,$camp['id']]])->execute();
            $expected=$before; ++$expected['revision']; $expected['slot']=$p['slot'];
            checkSlot($moved===1 && $inv()===$expected && $protected===$keep() && $binding()===$map &&
                (float)$one('world_map_cell',$loc)['price']===0.0 && (new TerritoryCentre($db))->plan($map)['status']==='clear',
                "$code identity, dependencies, zero fee and empty repeat");
        } finally { $case->rollBack(); }
    }
} finally { $tx->rollBack(); }
