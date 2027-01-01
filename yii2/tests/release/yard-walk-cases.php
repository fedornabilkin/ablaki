<?php
/** Real timed commands in the rollback-only NPC fixture. No worker or browser advances this clock. */
use common\modules\world\models\Node;
use common\modules\world\models\domain\{WorldPresence,WorldWalk};
use WorldInteractionFixture\Clock;
use yii\db\Query;

(static function ($db, int $user) {
    $tx = $db->beginTransaction();
    $previous = Clock::$at;
    try {
        Clock::$at = time();
        $find = static fn(string $code) => (int)Node::requireOne(['code'=>$code])->id;
        $mine = $find('npc-bot-mine');
        $room = $find('npc-bot-drilling');
        $water = $find('npc-bot-water');
        $walk = new WorldWalk($db);
        $service = new WorldPresence($db);
        $current = static fn() => $service->current($user);
        $db->createCommand()->delete('world_presence',['user_id'=>$user])->execute();
        $db->createCommand()->insert('world_presence',['user_id'=>$user,'node_id'=>$mine,'revision'=>10,'seen_at'=>Clock::$at])->execute();
        $db->createCommand()->update('world_node',['position_x'=>-2],['id'=>$room])->execute();
        $middle = ['parent_id'=>$mine,'x'=>-1,'y'=>0];
        $gap = (new Query())->from('world_map_cell')->where($middle)->one($db);
        $db->createCommand()->delete('world_map_cell',$middle)->execute();
        $before = $current();
        $irregular = $db->beginTransaction();
        try {
            $db->createCommand()->update('world_node',['map_width'=>7,'map_origin_x'=>-3],['id'=>$mine])->execute();
            $legacy = $service->state($user,$room)['destination'];
            economyCheck(isset($legacy['blocked']) && $legacy['distance_mm']===4000, 'nonstandard yard keeps the physical scale and now checks the gap');
        } finally { $irregular->rollBack(); }
        $pending = static fn() => (new Query())->from('game_job')->where(['owner_user_id'=>$user])->count('*',$db);
        $jobs = $pending();
        economyReject(fn() => $service->visit($user,$room,10,false), 'WALK_UNEXPLORED');
        economyCheck(!empty($service->state($user,$room)['destination']['blocked']) && $current()===$before && $jobs===$pending(),
            'unknown intermediate square blocks preview and command without moving, scheduling or rerolling');
        $gap['state']='discovered';
        $db->createCommand()->insert('world_map_cell',$gap)->execute();
        $preview = $service->state($user,$room)['destination'];
        $first = $service->visit($user,$room,10,false)['current'];
        $eta = $first['journey']['arrives_at'];
        economyCheck(empty($preview['blocked']) && $preview['distance_mm']===4000 && $eta-Clock::$at===(int)ceil(4000/WorldWalk::speed())
            && $preview['duration_seconds']===$eta-Clock::$at && !$first['node_id'], 'survey without buying permits travel, same ETA, no instant arrival');
        economyReject(fn() => $service->requireAt($user,$room,true),'TRAVEL_REQUIRED');
        Clock::$at++;
        $half = (new WorldPresence($db))->current($user);
        economyCheck(!$half['node_id'] && $half['position']['x_mm'] < $before['position']['x_mm'] &&
            $half['position']['x_mm'] > $preview['position']['x_mm'] && $service->visit($user,$room,11,true)['current']===$half,
            'reopening midway and heartbeat preserve position, ETA and revision');
        economyReject(fn() => $service->visit($user,$water,10,false),'PRESENCE_CHANGED');
        $return = $service->visit($user,$mine,11,false)['current'];
        economyCheck($return['journey']['from']===$half['position'] && $return['revision']===12, 'redirect from interpolated position');
        Clock::$at=$return['journey']['arrives_at'];
        economyCheck($current()['node_id']===$mine && !(new Query())->from('game_job')->where(['type'=>WorldPresence::ARRIVAL_JOB,
            'owner_user_id'=>$user,'status'=>'pending','available_at'=>$eta])->exists($db), 'redirect cancels the superseded arrival');
        $db->createCommand()->update('world_node',['visibility'=>'private'],['id'=>$mine])->execute();
        economyReject(fn() => $service->state($user,$room),'NODE_NOT_FOUND');
        economyReject(fn() => $service->visit($user,$room,12,false),'NODE_NOT_FOUND');
        economyCheck(!$service->state($user,$water)['current']['map_path'], 'revoked ancestor clears the live visible branch');
        $db->createCommand()->update('world_node',['visibility'=>'public'],['id'=>$mine])->execute();
        $journey=$service->visit($user,$room,12,false)['current']['journey'];
        Clock::$at=$journey['arrives_at'];
        $service->requireAt($user,$room,true);
        $turn = $db->beginTransaction();
        try {
            $db->createCommand()->delete('world_map_cell',$middle)->execute();
            economyReject(fn() => $service->visit($user,$mine,13,false), 'WALK_UNEXPLORED');
            economyReject(fn() => $service->step($user,$mine,$current()), 'WALK_UNEXPLORED');
        } finally { $turn->rollBack(); }
        $back=$service->visit($user,$mine,13,false)['current']['journey'];
        Clock::$at=$back['arrives_at'];
        // A L5 purchase does not by itself open the last L6 square facing the water.
        $db->createCommand()->upsert('world_map_cell',['parent_id'=>$mine,'x'=>2,'y'=>0,'state'=>'discovered',
            'created_at'=>time(),'updated_at'=>time()],['state'=>'discovered'])->execute();
        $out=$service->visit($user,$water,14,false)['current']['journey'];
        Clock::$at=$out['arrives_at'];
        $service->requireAt($user,$water,true);
        economyCheck($back['from']===$journey['to'] && $back['to']===$out['from'] && $out['to']===$walk->anchor($water)
            && $out['arrives_at']-$out['started_at']===(int)ceil(10000/WorldWalk::speed()), 'physical return through shared mine before travelling 10 m to the water source');
        $bed = $find('npc-bot-garden-bed');
        $garden = $find('npc-bot-garden');
        $camp = $find('npc-bot-north-site');
        $home = $service->visit($user,$camp,15,false)['current']['journey'];
        Clock::$at = $home['arrives_at'];
        $detour = $service->state($user,$bed)['destination'];
        economyCheck(($detour['via']['node_id'] ?? null)===$garden && $detour['via']['distance_mm']===22361
            && $detour['via']['duration_seconds']===(int)ceil(hypot(10000,20000)/WorldWalk::speed()),
            'only the bound garden centre is offered before the bed, with its own ETA');
        economyReject(fn() => $service->visit($user,$bed,16,false), 'WALK_UNEXPLORED');
        $leg = $service->step($user,$bed,$current())['journey'];
        economyCheck($leg['target_node_id']===$garden && $leg['arrives_at']-Clock::$at===$detour['via']['duration_seconds'],
            'one offline decision commits just the authorised first segment');
        $db->createCommand()->update('world_node',['visibility'=>'private'],['id'=>$garden])->execute();
        $redacted = $service->state($user,$camp)['current'];
        economyCheck(empty($redacted['journey']['target_node_name']), 'loss of access during travel redacts the target name');
        Clock::$at=$leg['arrives_at'];
        economyReject(fn() => $service->step($user,$bed,$current()),'NODE_NOT_FOUND');
        economyCheck(!$service->state($user,$camp)['current']['map_path'] && $current()['revision']===17, 'no automatic continuation after revocation');
    } finally { Clock::$at=$previous; $tx->rollBack(); }
})($db, $freshUser);
