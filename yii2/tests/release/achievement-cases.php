<?php
use common\modules\world\models\Build;
use common\modules\world\models\domain\{WorldAccessPolicy,WorldFlags,WorldNotifications,NotificationCenter,RequirementEvaluator,ConstructionFinished};
use common\modules\world\modules\progression\models\domain\{WorldAchievements,FirstConstruction};
use common\modules\world\support\Outbox;
use common\services\referral\PublicWall;
use yii\db\Query;

(static function ($db) {
    $tx = $db->beginTransaction();
    try {
        $flags = new WorldFlags($db, Yii::$app->getModule('world'));
        $admin = new WorldAchievements($db, $flags, new WorldAccessPolicy(9001, true));
        $publish = static function (string $name) use ($admin) {
            $input = ['code'=>FirstConstruction::CODE, 'name'=>$name, 'reason'=>'Fixture'];
            $quote = $admin->preview(9001, $input);
            return $admin->publish(9001, $input, bin2hex(random_bytes(16)), $quote['quote_id'], (array)$quote['expected_revisions'])['achievement_id'];
        };
        $keys = ['WORLD_TEST_SETUP'=>'confirmed-test-checkout','WORLD_TEST_MODE'=>'1','WORLD_INSTALL'=>'confirmed-world-install'];
        $saved = [];
        foreach ($keys as $key=>$value) { $saved[$key] = getenv($key); putenv("$key=$value"); }
        try {
            WorldAchievements::installTestDefault($db);
            $initial = FirstConstruction::definition($db);
            WorldAchievements::installTestDefault($db);
        } finally {
            foreach ($saved as $key=>$value) putenv($value===false ? $key : "$key=$value");
        }
        $badge = $publish('Первая постройка');
        economyCheck($badge===$initial,'test default and authorised publication share a single definition');
        $q = static fn($table)=>(new Query())->from($table);
        $inbox = new WorldNotifications($db, $flags);
        $old = $q('game_outbox')->where(['event_type'=>ConstructionFinished::TYPE])->one($db);
        $inbox->consume(json_decode($old['payload_json'],true), $old);
        $awards = static fn()=>$q('actor_achievement')->where(['achievement_id'=>$badge]);
        economyCheck(!$awards()->exists($db), 'pending historical completion does not earn an achievement');

        $project = Build::find()->where(['owner_user_id'=>9010,'status'=>'building','job_kind'=>'construction'])->one();
        $operation = bin2hex(random_bytes(16));
        $db->createCommand()->insert('game_operation',['id'=>$operation,'user_id'=>null,'type'=>'fixture.finish','created_at'=>time()])->execute();
        // Keep the existing zero-second sessions. The owner did not build this project.
        foreach ([9004,9001,9004] as $user) {
            $now = time();
            $db->createCommand()->insert('world_build_work', ['user_id'=>$user,'build_id'=>$project->id,
                'seconds'=>intdiv((int)$project->required_seconds,3),'started_at'=>$now-1200, 'last_seen_at'=>$now,
                'accounted_at'=>$now,'ended_at'=>$now,'paid_amount'=>'0.0000'])->execute();
        }
        $project->worked_seconds = $project->required_seconds;
        $project->finish($operation);
        $event = $q('game_outbox')->where(['operation_id'=>$operation,'event_type'=>ConstructionFinished::TYPE])->one($db);
        $data = json_decode($event['payload_json'],true);
        $args = ['event_id'=>$event['id'], 'consumer'=>'world.notifications.v1'];
        $deliver = static fn()=>(new Outbox($db))->deliver($args,['world.notifications.v1'=>[$inbox,'consume']]);
        $notices = static fn()=>$q('game_notification')->where(['source_event_id'=>$event['id'],'notification_type'=>'progression']);
        $inner = $db->beginTransaction();
        $deliver();
        economyCheck((int)$awards()->count('*',$db)===2 && (int)$notices()->count('*',$db)===2, 'joint construction awards each actual builder once');
        $inner->rollBack();
        economyCheck(!$awards()->exists($db) && !$notices()->exists($db), 'rollback leaves neither marks nor notifications');
        $deliver(); $deliver(); $inbox->consume($data,$event);
        economyCheck((int)$awards()->where(['source_event_id'=>$event['id'],'operation_id'=>$operation])->count('*',$db)===2
            && (int)$notices()->count('*',$db)===2, 'replay preserves the original operation and source event');
        $tx->commit(); // Private reads must own their repeatable-read transaction.
        foreach ([9001,9004,9010,9011,9012] as $user) {
            $worked = in_array($user,[9001,9004],true);
            $mine = new WorldAchievements($db,$flags,new WorldAccessPolicy($user));
            $earned = $mine->listing($user,1,'first_construction','earned')['items'];
            economyCheck($worked ? count($earned)===1 && $earned[0]['earned_at']===(int)$event['created_at'] : !$earned,
                'private catalogue respects credited work for user '.$user);
            $rule = (new RequirementEvaluator($db))->evaluate($user,['type'=>'achievement','achievement_id'=>$badge]);
            economyCheck($rule['allowed']===$worked, 'profession requirement follows the earned mark');
        }
        economyCheck(count((new WorldAchievements($db,$flags,new WorldAccessPolicy(9004)))->listing(9004,1,'FIRST_CONSTRUCTION','earned')['items'])===1, 'catalogue matches a case-insensitive code');
        $center = new NotificationCenter($db);
        $notice = $center->page(9004,1,'Первая постройка','unread','progression')['items'][0];
        economyCheck($notice['target']===null && $notice['event_code']==='ACHIEVEMENT_UNLOCKED' && $notice['achievement_code']===FirstConstruction::CODE, 'new inbox hint remains compatible with old clients');
        $tx = $db->beginTransaction();
        $wrong = (int)$q('game_actor')->select('id')->where(['user_id'=>9010])->scalar($db);
        try {
            $admin->award($wrong,$badge,$event['id'],$operation);
            throw new RuntimeException('owner without work must not qualify');
        } catch (LogicException $expected) { economyCheck(true,'owner alone is not proof'); }
        foreach (['repair','cancelled'] as $test) {
            $nested = $db->beginTransaction();
            $db->createCommand()->update('world_build',$test==='repair'?['job_kind'=>'repair']:['status'=>'cancelled'],['id'=>$project->id])->execute();
            economyCheck(!FirstConstruction::builders($db,$event,$badge),'ineligible evidence: '.$test);
            $nested->rollBack();
        }
        $second = $db->beginTransaction();
        // Another eligible completion for an existing helper and for the owner as a new worker.
        $db->createCommand()->update('world_build_work',['user_id'=>9010],['build_id'=>$project->id,'user_id'=>9001])->execute();
        $next = $event;
        $next['id'] = bin2hex(random_bytes(16));
        $db->createCommand()->insert('game_outbox',$next)->execute();
        $inbox->consume($data,$next);
        $inbox->consume($data,$next);
        $notified = $q('game_notification')->where(['source_event_id'=>$next['id']])->all($db);
        economyCheck(count($notified)===1 && (int)$notified[0]['user_id']===9010 && $notified[0]['notification_type']==='progression'
            && (int)$awards()->count('*',$db)===3, 'a working owner has one combined notice, an earlier winner earns nothing twice');
        $second->rollBack();
        $wall = new PublicWall($db);
        economyCheck($publish('Постройка')===$badge && $wall->achievements('EconomyFresh',true,1)['items']===[
            ['name'=>'Постройка','earned_at'=>(int)$event['created_at']]],'rename preserves date and exposes only the public fields');
        $db->createCommand()->update('user',['blocked_at'=>time()],['id'=>9004])->execute();
        try { $wall->achievements('EconomyFresh',true,2); throw new RuntimeException('private wall leaked'); }
        catch (yii\web\NotFoundHttpException $expected) { economyCheck(true,'blocked profile rejected before pagination'); }
    } finally { if ($tx->isActive) $tx->rollBack(); }
})($db);
