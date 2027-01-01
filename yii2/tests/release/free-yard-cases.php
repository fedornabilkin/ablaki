<?php
use common\modules\world\models\Node;
use common\modules\world\models\domain\{WorldPresence,PublicAtlas};
use WorldInteractionFixture\Clock;
use yii\db\Query;

(static function ($db,int $user) {
    $old=Clock::$at;
    $tx=$db->beginTransaction();
    try {
        Clock::$at=time();
        $mine=(int)Node::requireOne(['code'=>'npc-bot-mine'])->id;
        $room=(int)Node::requireOne(['code'=>'npc-bot-drilling'])->id;
        $camp=(int)Node::requireOne(['code'=>'npc-bot-north-site'])->id;
        $db->createCommand()->delete('world_presence')->execute();
        $db->createCommand()->insert('world_presence',['user_id'=>$user,'node_id'=>$mine,'revision'=>50,'seen_at'=>Clock::$at])->execute();
        $db->createCommand()->update('world_node',['position_x'=>-1,'position_y'=>0],['id'=>$room])->execute();
        $open=static function ($x,$y,$state='open') use ($db,$mine) {
            $db->createCommand()->upsert('world_map_cell',['parent_id'=>$mine,'x'=>$x,'y'=>$y,'state'=>$state,
                'created_at'=>time(),'updated_at'=>time()],['state'=>$state])->execute();
        };
        $atlas=new PublicAtlas($db);
        $p=new WorldPresence($db);
        $cell=['yard'=>$mine,'x'=>-2,'y'=>0];
        $go=static fn($c)=>$p->visit($user,$mine,50,false,cell:$c);
        $open(-2,0,'discovered');
        $open(-1,0);
        $open(0,1); $open(-1,1,'discovered'); $open(-2,1);
        $clock=Clock::$at;
        $crossing=$db->beginTransaction();
        try {
            $open(1,0); $open(2,0); $open(2,1);
            $preview=$p->state($user,$mine,$cell)['destination'];
            economyCheck($preview['distance_mm']===4000,'an accessible one-cell room permits outdoor transit');
            economyReject(fn()=>$go(['yard'=>$mine,'x'=>-1,'y'=>0]),'WALK_UNEXPLORED');
            Clock::$at-=$preview['duration_seconds'];
            Clock::$at=$go($cell)['current']['journey']['arrives_at'];
            $other=['yard'=>$mine,'x'=>2,'y'=>1];
            $preview=$p->state($user,$mine,$other)['destination'];
            economyCheck($preview['distance_mm']===10000,'the shortest walk crosses the mine and turns on open ground');
            $walk=$p->visit($user,$mine,$p->current($user)['revision'],false,cell:$other)['current']['journey'];
            $path=$atlas->figures($camp)['figures'][0]['legs'] ?? [];
            economyCheck(count($path)===2 && $path[0][3]==-2 && $path[0][5]==2,'one continuous public segment across both buildings');
            Clock::$at+=3;
            economyCheck(!$p->current($user)['node_id'],'passing a building never enters it');
            economyReject(fn()=>$p->requireAt($user,$mine),'TRAVEL_REQUIRED');
            Clock::$at=$walk['arrives_at'];
            $here=$p->current($user);
            economyCheck($here['cell']===$other && !$here['node_id'],'free target reached');
            economyCheck($p->state($user,$room)['destination']['distance_mm']===8000,'reverse route to the room crosses the mine');
            $step=$p->step($user,$room,$here);
            Clock::$at=$step['journey']['arrives_at'];
            $p->requireAt($user,$room);
            Clock::$at=$p->step($user,$mine,$p->current($user))['journey']['arrives_at'];
            $p->requireAt($user,$mine);
        } finally {
            $crossing->rollBack();
            Clock::$at=$clock;
        }
        $db->createCommand()->update('world_node',['visibility'=>'private','owner_user_id'=>null],['id'=>$room])->execute();
        $preview=$p->state($user,$mine,$cell)['destination'];
        economyCheck($preview['distance_mm']===8000 && empty($preview['blocked']),'detour around an inaccessible room, surveyed but unpaid tile allowed');
        foreach ([[-1,0],[0,0],[0,-1],[3,0],[1,2]] as [$x,$y])
            economyReject(fn()=>$go(['yard'=>$mine,'x'=>$x,'y'=>$y]),'WALK_UNEXPLORED');
        $open(-1,1,'closed');
        economyReject(fn()=>$go($cell),'WALK_UNEXPLORED');
        $open(0,2); $open(-1,2); $open(-2,2);
        $visit=$go($cell)['current'];
        $trip=$visit['journey'];
        economyCheck($trip['cell']===$cell && $trip['arrives_at']-Clock::$at===(int)ceil(12000/$visit['speed_mm_s']),
            'changed geometry rechecked at commit, longer route gets a new ETA');
        $frame=$atlas->figures($camp)['figures'];
        economyCheck(count($frame)===1 && $frame[0]['at']===[$mine,-2,0] && count($frame[0]['legs'])===3,
            'public bends are the real detour without a character identifier');
        economyReject(fn()=>$go($cell),'PRESENCE_CHANGED');
        Clock::$at++;
        $live=(new WorldPresence($db))->current($user);
        economyCheck($live['position']['y_mm']>$trip['from']['y_mm'] && !$live['node_id'],'restart follows the first leg');
        Clock::$at=$trip['arrives_at'];
        $here=$p->current($user);
        economyCheck(!$here['journey'] && !$here['node_id'] && $here['cell']===$cell,'a yard cell never impersonates entry to the mine');
        economyReject(fn()=>$p->requireAt($user,$mine),'TRAVEL_REQUIRED');
        $back=$p->state($user,$mine)['destination'];
        economyCheck($back['distance_mm']===12000,'return route starts at the tile');
        $moved=$p->step($user,$mine,$here);
        economyCheck($moved['journey']['from']===$trip['to'],'autonomous return uses the same physical position');
        Clock::$at=$moved['journey']['arrives_at'];
        $p->requireAt($user,$mine);
        $db->createCommand()->update('world_node',['visibility'=>'public'],['id'=>$room])->execute();
        $open(-1,0,'closed');
        economyReject(fn()=>$p->visit($user,$room,52,false),'WALK_UNEXPLORED');
    } finally {
        $tx->rollBack();
        Clock::$at=$old;
    }
})($db,$freshUser);
