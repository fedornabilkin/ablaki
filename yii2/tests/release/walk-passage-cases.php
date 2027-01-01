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
        $display=$db->beginTransaction();
        try {
            $workshop=$find('workshop');
            $atlas=new \common\modules\world\models\domain\PublicAtlas($db);
            $db->createCommand()->delete('world_presence')->execute();
            $view=static fn()=>$atlas->figures($camp)['figures'];
            foreach ([$mine,$workshop] as $yard) $cell($yard,0,0);
            foreach ([1,2] as $i) { $cell($mine,-$i,0); $cell($workshop,$i,0); }
            $stone=$find('stone');
            $start($stone,14);
            economyReject(fn()=>$service->step($user,$mine,$service->current($user)),'WALK_UNEXPLORED');
            // A diagonal across the corner is no longer a route. Join the two yards through the forge.
            $forge=$find('forge');
            foreach ([[$stone,-2,1],[$stone,-2,2],[$forge,2,2],[$forge,1,2],[$forge,1,1],
                [$forge,0,1],[$forge,-1,1],[$forge,-1,2],[$mine,-1,-2],[$mine,-1,-1]] as [$map,$x,$y]) $cell($map,$x,$y);
            $service->step($user,$mine,$service->current($user));
            $legs=$view()[0]['legs'] ?? [];
            economyCheck(array_values(array_unique(array_column($legs,0)))===[$stone,$forge,$mine]
                && !array_filter($legs,static fn($l)=>$l[3]!==$l[5] && $l[4]!==$l[6]),
                'an offline step turns through surveyed yards without cutting a corner');
            $start($mine,16);
            economyCheck($view()===[['at'=>[$mine,0,0]]], 'anonymous stationary public figure');
            $service->visit($user,$workshop,16,false);
            $frame=$view();
            $legs=$frame[0]['legs'] ?? [];
            economyCheck(count($frame)===1 && array_keys($frame[0])===['at','legs'] && array_column($legs,0)===[$mine,$workshop]
                && $legs[0][2]===$legs[1][1] && $legs[0][5]===-2.5 && $legs[1][3]===2.5
                && $legs[1][2]-$legs[0][1]===7000, 'one 10m walk, contiguous server time across both maps');
            $privacy=$db->beginTransaction();
            try {
                $set($workshop,['visibility'=>'private','owner_user_id'=>$user]);
                economyCheck($view()[0]['at']===[$workshop,0,0] && $atlas->changedCamps([$workshop])===[$camp],
                    'changing ownership or visibility does not hide the walk');
                $extras=$atlas->visualChildren((int)Node::requireOne(['id'=>$camp])->root_id,$camp,0);
                $visual=array_column($extras,null,'id')[$workshop] ?? [];
                economyCheck(($visual['id'] ?? 0)===$workshop && !array_intersect(['owner','owner_user_id','budget','permissions','actions','storage'],array_keys($visual))
                    && !in_array($workshop,array_column($atlas->visualChildren((int)Node::requireOne(['id'=>$camp])->root_id,$camp,$user),'id'),true),
                    'only the observer gets an additional anonymous map card');
                $start($mine,411);
                $entered=$service->visit($user,$workshop,411,false)['current'];
                economyCheck($entered['journey'] && count($view()[0]['legs'])===2, 'the owner walks while everyone can watch');
                $db->createCommand()->update('world_presence',['walk_started_at'=>time()-9,'walk_arrives_at'=>time()-2],['user_id'=>$user])->execute();
                economyCheck($view()===[['at'=>[$workshop,0,0]]],'arrival shows just the cell even in private property');
            } finally { $privacy->rollBack(); }
            $turn=$db->beginTransaction();
            try {
                $db->createCommand()->update('world_presence',['walk_started_at'=>Clock::$at-4,'walk_arrives_at'=>Clock::$at+3],['user_id'=>$user])->execute();
                $reverse=$service->visit($user,$mine,17,false)['current'];
                $return=$view();
                economyCheck(count($return)===1 && $return[0]['at']===[$mine,0,0]
                    && array_column($return[0]['legs'] ?? [],0)===[$workshop,$mine]
                    && $return[0]['legs'][0][3]===($reverse['journey']['from']['x_mm']-$reverse['journey']['to']['x_mm']+10000)/2000,
                    'reroute replaces the old walk at its actual intermediate position');
                $set($workshop,['visibility'=>'private']);
                economyCheck(isset($view()[0]['legs']),'turn remains visible across a private yard');
            } finally { $turn->rollBack(); }
            $set($mine,['visibility'=>'private']);
            economyCheck(isset($view()[0]['legs']) && $atlas->changedCamps([$mine])===[$camp],'private source triggers a map hint');
            $set($mine,['visibility'=>'public']);
            $cell($mine,-1,0,'discovered');
            economyCheck(isset($view()[0]['legs']),'an existing walk stays visible across a discovered cell');
            $cell($mine,-1,0,'closed');
            economyCheck(isset($view()[0]['legs']),'a visibility change cannot erase the recorded walk');
            $cell($mine,-1,0);
            $db->createCommand()->update('world_presence',['walk_path_json'=>null],['user_id'=>$user])->execute();
            economyCheck(!$view(),'never infer the origin of an older walk from a coordinate');
            $db->createCommand()->update('world_presence',['walk_started_at'=>time()-9,'walk_arrives_at'=>time()-2],['user_id'=>$user])->execute();
            economyCheck($view()===[['at'=>[$workshop,0,0]]] && $atlas->changedCamps([$mine,$workshop])===[$camp],'arrival, scoped wakeup');
            $set($camp,['visibility'=>'private']);
            economyCheck($view()===[['at'=>[$workshop,0,0]]],'private campsite remains on the map');
            $set($camp,['visibility'=>'public']);
            $set($water,['map_width'=>7,'map_height'=>7,'map_origin_x'=>-3,'map_origin_y'=>-3]);
            $set($storage,['position_x'=>-3,'position_y'=>1,'node_type'=>'ROOM']);
            $cell($water,-3,0); $cell($water,-3,1);
            $cell($mine,1,0);
            $cell($mine,2,0);
            $start($room,19);
            $service->visit($user,$storage,19,false);
            $unequal=$view()[0] ?? [];
            economyCheck(($unequal['at'] ?? [])===[$water,-3,1] && count($unequal['legs'] ?? [])>=3,'5:7 crossing retains its real edge and destination');
            $set($storage,['node_type'=>'CHEST']);
            economyCheck(($view()[0]['at'] ?? [])===[$water,-3,1], 'storage has a position but no inventory or storage ID on the wire');
        } finally { $display->rollBack(); }
        $hub=$db->beginTransaction();
        try {
            $canteen=$find('canteen');
            $start($canteen,24);
            $offer=$service->state($user,$water)['destination'];
            economyCheck(($offer['via']['node_id'] ?? null)===$camp && $offer['via']['duration_seconds']>0,
                'unconnected surveyed entrances offer a separate trip to their shared L5 campsite');
            economyReject(fn()=>$service->visit($user,$water,24,false),'WALK_UNEXPLORED');
            $cell($water,-1,0,'closed');
            economyCheck(empty($service->state($user,$water)['destination']['via']),'no alternative through a closed entrance');
            economyReject(fn()=>$service->step($user,$water,$service->current($user)),'WALK_UNEXPLORED');
            $cell($water,-1,0);
            $leg=$service->step($user,$water,$service->current($user))['journey'];
            economyCheck($leg['target_node_id']===$camp && $leg['arrives_at']===Clock::$at+$offer['via']['duration_seconds'],
                'autonomy stops at the offered campsite and has to check the second leg separately');
        } finally { $hub->rollBack(); }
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
