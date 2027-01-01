<?php
use common\modules\world\models\domain\{CharacterAutomation,WorkSlot,WorldPresence};
use common\modules\world\support\JobQueue;
use common\services\user\UserActivity;
use WorldInteractionFixture\Clock;
use yii\db\Query;

(static function () use ($db,$world,$key,$freshUser,$siteId,$forestId,$engine,$tick,$rules) {
    $before=Clock::$at;
    $case=$db->beginTransaction();
    try {
        $now=Clock::$at=time();
        $db->createCommand()->delete('game_job',['type'=>WorkSlot::VACANCY])->execute();
        $db->createCommand()->delete('world_automation',$key)->execute();
        $db->createCommand()->insert('world_automation',$key+['phase'=>'blocked','tick_at'=>$now-10,'due_at'=>$now+120])->execute();
        $absent=$now-$rules['absence_seconds']-20;
        $db->createCommand()->update('world_membership',['joined_at'=>$absent],$key)->execute();
        $db->createCommand()->update('user',['latest_activity'=>UserActivity::date($absent)],['id'=>$freshUser])->execute();
        $queue=new JobQueue($db);
        $count=static fn()=>(int)(new Query())->from('game_job')->where(['type'=>WorkSlot::VACANCY])->count('*',$db);
        $due=static fn()=>(int)(new Query())->from('world_automation')->where($key)->select('due_at')->scalar($db);
        $rollback=$db->beginTransaction();
        WorkSlot::vacancy($forestId,'abandoned:one');
        $rollback->rollBack();
        economyCheck(!$count(),'rolling back an opening also removes its wakeup');
        WorkSlot::vacancy($forestId,'abandoned:one');
        WorkSlot::vacancy($forestId,'abandoned:one');
        economyCheck($count()===1 && $due()===$now+120,'one vacancy per event and target, no work on enqueue');
        $job=$queue->claim([WorkSlot::VACANCY]);
        $run=static fn($j)=>$queue->perform($j,[WorkSlot::class,'reconsider']);
        economyCheck($job && $run($job) && !$run($job) && $due()===$now+5,'the worker advances an eligible local review once without a hire');
        $db->createCommand()->update('world_automation',['due_at'=>$now+120],$key)->execute();
        foreach (['manual','travel','active','blocked_account','newer'] as $mode) {
            $branch=$db->beginTransaction();
            try {
                WorkSlot::vacancy($forestId,$mode);
                if ($mode==='active') UserActivity::touch($db,$freshUser,$now);
                elseif ($mode==='blocked_account') $db->createCommand()->update('user',['blocked_at'=>$now],['id'=>$freshUser])->execute();
                elseif ($mode==='newer') $db->createCommand()->update('world_automation',['tick_at'=>$now+30],$key)->execute();
                else $db->createCommand()->update('world_automation',['phase'=>$mode],$key)->execute();
                economyCheck($run($queue->claim([WorkSlot::VACANCY])) && $due()===$now+120,"no stale vacancy activation: $mode");
            } finally { $branch->rollBack(); }
        }
    } finally { $case->rollBack(); Clock::$at=$before; }

    // The preferred damaged child is unreachable after cooking. Its parent
    // is a real alternative; opening the child mid-trip must not cause a U-turn.
    $case=$db->beginTransaction();
    try {
        $p=new WorldPresence($db);
        $sibling=(int)(new Query())->select('id')->from('world_node')->where(['parent_id'=>$siteId,
            'status'=>'active','node_type'=>['PLOT','BUILDING']])->andWhere(['<>','id',$forestId])->orderBy('id')->scalar($db);
        economyCheck($sibling>0,'independent yard of departure');
        $db->createCommand()->delete('world_presence',['user_id'=>$freshUser])->execute();
        $db->createCommand()->insert('world_presence',['user_id'=>$freshUser,'node_id'=>$sibling,'revision'=>2,'seen_at'=>0])->execute();
        $db->createCommand()->delete('world_automation',$key)->execute();
        $db->createCommand()->insert('world_automation',$key+['phase'=>'cook','target_id'=>$sibling,'tick_at'=>$before-31])->execute();
        $db->createCommand()->upsert('world_map_cell',['parent_id'=>$forestId,'x'=>0,'y'=>0,'state'=>'closed',
            'created_at'=>$before,'updated_at'=>$before],['state'=>'closed'])->execute();
        $projects=static fn()=>(int)(new Query())->from('world_build')->where(['active_node_id'=>[$siteId,$forestId]])->count('*',$db);
        $first=$tick();
        $trip=$p->current($freshUser)['journey'];
        economyCheck(!isset($engine->view($freshUser)['diary'][0]['facts']['work']),'internal journey key is absent in the private diary response');
        economyCheck($first['phase']==='travel' && $trip['target_node_id']===$siteId && !$projects(),
            'an inaccessible first choice after cook does not strand the actor or spend repair materials');
        $db->createCommand()->update('world_map_cell',['state'=>'open'],['parent_id'=>$forestId,'x'=>0,'y'=>0])->execute();
        Clock::$at=$trip['arrives_at'];
        $restarted=new CharacterAutomation($db);
        $restarted->perform(['world'=>$world,'user'=>$freshUser],['owner_user_id'=>$freshUser]);
        $at=(new Query())->from('world_automation')->where($key)->one($db);
        economyCheck($at['phase']==='repair' && (int)$at['target_id']===$siteId && $projects()===1,
            'arrival after restart revalidates the intended repair before considering a newly available child');
        $tick();
        economyCheck($projects()===1,'duplicate arrival cannot open another site');
    } finally { $case->rollBack(); Clock::$at=$before; }
})();
