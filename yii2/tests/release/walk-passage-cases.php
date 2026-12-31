<?php
use common\modules\world\models\Node;
use common\modules\world\models\domain\{WorldPresence,WorldWalk,WorldMapGeometry,WalkGeometry};
use WorldInteractionFixture\Clock;
use yii\db\Query;

(static function ($db,int $user) {
    $tx=$db->beginTransaction();
    $previous=Clock::$at;
    try {
        Clock::$at=time();
        $find=static fn($code)=>(int)Node::requireOne(['code'=>'npc-bot-'.$code])->id;
        $mine=$find('mine'); $water=$find('water'); $camp=$find('north-site');
        $room=$find('drilling'); $storage=$find('mini-'.$water);
        $service=new WorldPresence($db);
        $set=static fn($id,$fields)=>$db->createCommand()->update('world_node',$fields,['id'=>$id])->execute();
        $cell=static function ($id,$x,$y,$state='open') use ($db) {
            $db->createCommand()->upsert('world_map_cell', ['parent_id'=>$id,'x'=>$x,'y'=>$y,'state'=>$state,
                'created_at'=>time(),'updated_at'=>time()],['state'=>$state])->execute();
        };
        $start=static function ($node,$revision) use ($db,$user) {
            $db->createCommand()->delete('world_presence',['user_id'=>$user])->execute();
            $db->createCommand()->insert('world_presence',['user_id'=>$user,'node_id'=>$node,'revision'=>$revision,'seen_at'=>Clock::$at])->execute();
        };
        $move=static function ($target) use ($service,$user) {
            $current=$service->current($user);
            $preview=$service->state($user,$target)['destination'];
            $result=$service->visit($user,$target,$current['revision'],false)['current'];
            $trip=$result['journey'];
            economyCheck(empty($preview['blocked']) && $trip && $trip['arrives_at']-Clock::$at===$preview['duration_seconds']
                && $trip['from']===$current['position'],'authorised crossing has the promised ETA and the same start');
            Clock::$at=$trip['arrives_at'];
            $service->requireAt($user,$target,true);
            return $preview;
        };
        $indoors=$db->beginTransaction();
        try {
            // An owned L6 confers use of its L7 map without synthesizing ownership rows.
            $set($storage,['parent_id'=>$room,'depth'=>(int)Node::requireOne($room)->depth+1,'position_x'=>1,'position_y'=>0]);
            $db->createCommand()->delete('world_node_closure',['descendant_id'=>$storage])->execute();
            $db->createCommand()->insert('world_node_closure',['ancestor_id'=>$storage,'descendant_id'=>$storage,'distance'=>0])->execute();
            $db->createCommand('INSERT INTO world_node_closure (ancestor_id,descendant_id,distance) SELECT ancestor_id,:storage,distance+1 FROM world_node_closure WHERE descendant_id=:room',
                [':storage'=>$storage,':room'=>$room])->execute();
            $db->createCommand()->delete('world_map_cell',['parent_id'=>$room])->execute();
            $start($room,25);
            $cell($mine,1,0,'discovered');
            economyReject(fn()=>$service->visit($user,$storage,25,false),'WALK_UNEXPLORED');
            $cell($mine,1,0);
            $inside=$move($storage);
            economyCheck($inside['distance_mm']===1000 && $move($room)['distance_mm']===1000
                && !(new Query())->from('world_map_cell')->where(['parent_id'=>$room])->exists($db),'L7 inherits owned L6 without grants or writes');
        } finally { $indoors->rollBack(); }
        $start($room,31);
        $set($water,['map_width'=>7,'map_height'=>7,'map_origin_x'=>-3,'map_origin_y'=>-3]);
        $set($storage,['position_x'=>-3,'position_y'=>1]);
        $db->createCommand()->delete('world_map_cell',['parent_id'=>$water])->execute();
        $cell($water,-3,1);
        $cell($mine,2,0,'discovered');
        $to=$service->state($user,$storage)['destination'];
        economyCheck(!isset($to['blocked']) && $to['distance_mm']>0, '5:7 non-centred overlap reaches a different row');
        $db->createCommand()->delete('world_map_cell',['parent_id'=>$mine,'x'=>2,'y'=>0])->execute();
        economyReject(fn()=>$service->visit($user,$storage,31,false),'WALK_UNEXPLORED');
        $cell($mine,2,0,'discovered');
        $set($water,['visibility'=>'private']);
        economyReject(fn()=>$service->visit($user,$storage,31,false),'NODE_NOT_FOUND');
        $set($water,['visibility'=>'public']);
        economyCheck($service->current($user)['revision']===31,'no walk after revocation or loss of survey');
        $out=$move($storage);
        $back=$move($room);
        economyCheck($out['distance_mm']===$back['distance_mm'],'symmetric unequal edges, single valid pair');
        $set($storage,['position_y'=>2]);
        $cell($water,-3,2);
        $db->createCommand()->delete('world_map_cell',['parent_id'=>$water,'y'=>1])->execute();
        economyReject(fn()=>$service->visit($user,$storage,33,false),'WALK_UNEXPLORED');
        // Two distinct local addresses whose old planar coordinates coincide exactly.
        foreach ([$mine,$water] as $node) {
            $set($node,['map_width'=>9,'map_height'=>1,'map_origin_x'=>3,'map_origin_y'=>-4]);
            for ($x=3;$x<=11;++$x) $cell($node,$x,-4);
        }
        $set($room,['position_x'=>8,'position_y'=>-4]);
        $set($storage,['position_x'=>3,'position_y'=>-4]);
        $start($room,40);
        $walk=new WorldWalk($db);
        economyCheck($walk->anchor($room)===$walk->anchor($storage), 'overlapping projection fixture');
        $out=$move($storage);
        economyCheck($out['distance_mm']>0 && $move($room)['distance_mm']===$out['distance_mm'],'local addresses never collapse to a zero-length route');
        $set($mine,['map_width'=>2,'map_height'=>3,'map_origin_x'=>-1,'map_origin_y'=>-1,
            'footprint_json'=>WorldMapGeometry::normalize('[{"x":0,"y":0},{"x":1,"y":0},{"x":1,"y":1},{"x":2,"y":1},{"x":2,"y":2},{"x":0,"y":2}]',0,0)]);
        $set($room,['position_x'=>0,'position_y'=>0]);
        $cell($mine,-1,0); $cell($mine,0,0);
        $start($camp,50);
        economyReject(fn()=>$service->visit($user,$room,50,false),'WALK_UNEXPLORED');
        $doors=static fn($entries)=>$set($mine,['settings_json'=>json_encode(['walk_entrances'=>$entries])]);
        foreach ([[1,0,'E',0,0],[0,0,'S',0,1],[0,0,'W',0,0]] as $bad) {
            $doors([$bad]);
            economyReject(fn()=>WalkGeometry::doors(Node::requireOne($mine)->getAttributes()),'INVALID_ENTRANCE');
            economyReject(fn()=>$service->visit($user,$room,50,false),'WALK_UNEXPLORED');
        }
        $doors([[0,0,'W',-1,0]]);
        $trip=$service->step($user,$room,$service->current($user))['journey'];
        economyCheck($trip && $trip['arrives_at']>Clock::$at,'autonomous worker uses real entrance despite overlapping centre');
        Clock::$at++;
        $half=(new WorldPresence($db))->current($user);
        economyCheck($half['position']!==$trip['from'] && $half['journey']===$trip && !$half['node_id'],'reload keeps the path, not a straight teleport');
        economyReject(fn()=>$service->visit($user,$water,$half['revision'],false),'WALK_UNEXPLORED');
        $turn=$db->beginTransaction();
        try {
            $reverse=$service->visit($user,$camp,$half['revision'],false)['current'];
            economyCheck($reverse['journey']['from']===$half['position'] && $reverse['journey']['arrives_at']>Clock::$at,
                'a return walks the authorised prefix instead of cutting through a wall');
        } finally { $turn->rollBack(); }
        Clock::$at=$trip['arrives_at'];
        $service->requireAt($user,$room,true);
        $back=$move($camp);
        economyCheck($back['duration_seconds']===$trip['arrives_at']-$trip['started_at'],'same entrance on the reverse walk');
        $db->createCommand()->delete('world_map_cell',['parent_id'=>$mine,'x'=>-1,'y'=>0])->execute();
        economyReject(fn()=>$service->step($user,$room,$service->current($user)),'WALK_UNEXPLORED');
    } finally { Clock::$at=$previous; $tx->rollBack(); }
})($db,$freshUser);
