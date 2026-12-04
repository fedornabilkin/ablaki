<?php
// Shares only the disposable full-world fixture bootstrapped by world-telegram-reward.php.
use common\services\referral\{ContestPrizes, Invitations, ReferralDashboard, ReferralRewards};
use yii\db\Query;

require_once $yiiRoot.'/console/world-migrations/m261204_090000_referral_program.php';
ob_start();
try { for ($i=0;$i<2;$i++) (new m261204_090000_referral_program(['db'=>$db]))->up(); }
finally { ob_end_clean(); }
foreach ([['persone','refovod'],['user','created_at'],['user','blocked_at']] as [$table,$column]) {
    if (!$db->getTableSchema($table,true)->getColumn($column)) $db->createCommand()->addColumn($table,$column,'integer')->execute();
}
$db->schema->refresh();
$invites = new Invitations($db);
$payout = new ReferralRewards($db);
$boxes = new ContestPrizes($db);
$dashboard = new ReferralDashboard($db);
$now = time();
$membership = (new Query())->from('world_membership')->one($db);
$activity = static function(int $id,string $type,int $at) use ($db) {
    $db->createCommand()->insert('game_operation',['id'=>bin2hex(random_bytes(16)),'user_id'=>$id,'type'=>$type,'created_at'=>$at])->execute();
};
foreach ([48101,48102,48103,48104] as $id) {
    $newUser($id,false);
    $db->createCommand()->update('user',['created_at'=>$now-10*86400],['id'=>$id])->execute();
    $mail = 'player'.$id.'@example.org';
    $db->createCommand()->insert('referral_member',['user_id'=>$id,'challenge_hash'=>hash('sha256','fixture'),'challenge_email'=>$mail,'sent_at'=>$now])->execute();
    $invites->verify($id,'fixture');
    $db->createCommand()->insert('game_actor',['kind'=>'player','user_id'=>$id])->execute();
    $db->createCommand()->insert('world_membership',['user_id'=>$id,'joined_at'=>$now,'grace_until'=>$now,'world_id'=>$membership['world_id'],'starter_site_id'=>$membership['starter_site_id']])->execute();
    $activity($id,'world.join',$now-5);
}
$wall = new \common\services\referral\PublicWall($db);
$wall->rename(48101,'Camp_One',$now);
$wall->rename(48101,'Camp_Two',$now+30*86400);
economyCheck((int)$wall->profile('Camp_One')['id']===48101 && $wall->path(48101,'Reward48101')==='/u/Camp_Two','old and current short wall addresses remain valid');
foreach (['system','Camp_One','Reward48103'] as $bad) {
    try { $wall->rename(48102,$bad,$now); throw new RuntimeException('Invalid alias accepted'); } catch (\yii\web\HttpException $expected) {}
}
$visit = $invites->visit('Reward48101',null,false);
economyCheck($invites->visit('Reward48102',$visit['token'],false)['token']===$visit['token'],'first wall retained');
$choice = $invites->visit('Reward48102',$visit['token'],true);
economyCheck($choice['username']==='Reward48102','explicit invitation overrides first wall');
$db->transaction(fn()=>$invites->attach(48102,$visit['token']));
$db->transaction(fn()=>$invites->attach(48103,$visit['token']));
economyCheck(!(new Query())->from('referral_link')->where(['user_id'=>48103])->exists($db),'consumed visit cannot enroll another user');
$db->transaction(fn()=>$invites->attach(48103,$choice['token']));
$visit = $invites->visit('Reward48103',null,false);
$db->createCommand()->update('referral_visit',['expires_at'=>$now-1],['token_hash'=>hash('sha256',$visit['token'])])->execute();
$db->transaction(fn()=>$invites->attach(48104,$visit['token']));
economyCheck(!(new Query())->from('referral_link')->where(['user_id'=>48104])->exists($db),'expired visitor token is ignored');
$visit = $invites->visit('Reward48103',null,false);
$db->transaction(fn()=>$invites->attach(48104,$visit['token']));
$t = time()+1;
$payout->process(48104,$t);
economyCheck(!(new Query())->from('referral_reward')->exists($db),'signup, verification and old actions do not pay');
foreach (['world.crop.dig','world.crop.sow','world.crop.water'] as $action) $activity(48104,$action,$t);
$payout->process(48104,$t);
$payout->process(48104,$t+172799);
$personal = static fn(int $id,string $view) => $dashboard->read($id,$view,1);
economyCheck($personal(48103,'rewards')['totals']['pending']===100 && $personal(48104,'rewards')['totals']['pending']===50
    && $personal(48102,'rewards')['totals']['pending']===25 && !$personal(48101,'rewards')['items'],'only the newcomer and two eligible levels accrue pending rewards');
$paid = $t+172800;
$payout->process(48104,$paid); $payout->process(48104,$paid);
$credits = static fn(int $id)=>(int)(new Query())->select('credit')->from('persone')->where(['user_id'=>$id])->scalar($db);
economyCheck($credits(48103)===350 && $credits(48104)===300 && $credits(48102)===275,'48-hour release updates each wallet exactly once');
$activity(48104,'world.crop.harvest',$t+7*86400);
$payout->process(48104,$t+7*86400);
economyCheck($personal(48103,'rewards')['totals']['pending']===25,'day-seven activity creates a distinct installment');
// A temporary manual review freezes pending money. Published rating caps apply to actual payments.
$checkLimits=$db->beginTransaction();
try {
    $db->createCommand()->update('referral_link',['review'=>'hold'],['user_id'=>48104])->execute();
    $payout->process(48104,$t+9*86400);
    economyCheck($personal(48103,'rewards')['totals']['pending']===25,'hold suspends release');
    $db->createCommand()->update('referral_link',['review'=>'active'],['user_id'=>48104])->execute();
    $period=$t+9*86400;
    $db->createCommand()->insert('referral_reward',['invitee_id'=>48104,'recipient_id'=>48103,'event'=>'fixture','role'=>'cap','credits'=>0,
        'rating'=>99,'paid_rating'=>99,'status'=>'released','released_at'=>$period,'due_at'=>$period])->execute();
    $actor=(new Query())->select('id')->from('game_actor')->where(['user_id'=>48104])->scalar($db);
    $revision=(new Query())->from('profession_revision')->one($db);
    if (!$revision) {
        $profession=(new Query())->select('id')->from('profession')->scalar($db);
        $db->createCommand()->insert('profession_revision',['profession_id'=>$profession,'author_user_id'=>48101,'version'=>1,'status'=>'draft',
            'max_level'=>3,'config_json'=>'{}'])->execute();
        $revision=(new Query())->from('profession_revision')->one($db);
    }
    $db->createCommand()->insert('actor_profession',['actor_id'=>$actor,'profession_id'=>$revision['profession_id'],'rules_revision_id'=>$revision['id'],'level'=>3,'updated_at'=>$period])->execute();
    $payout->process(48104,$period);
    $weekReward=(new Query())->from('referral_reward')->where(['invitee_id'=>48104,'role'=>'direct','event'=>'week'])->one($db);
    economyCheck((int)$weekReward['paid_rating']===1 && $credits(48103)===375,'daily rating cap allows only the remaining point without reducing credits');
    $levelTime = $period+172800;
    if ((new DateTimeImmutable('@'.$levelTime))->setTimezone(new DateTimeZone('Europe/Moscow'))->format('j')==='1') $levelTime+=86400;
    $db->createCommand()->update('referral_reward',['paid_rating'=>999,'released_at'=>$levelTime-86400],['event'=>'fixture'])->execute();
    $payout->process(48104,$levelTime);
    $levelAward=(new Query())->from('referral_reward')->where(['invitee_id'=>48104,'role'=>'direct','event'=>'level3'])->one($db);
    economyCheck($levelAward['status']==='released' && (int)$levelAward['paid_rating']<=1,'level-three award observes monthly and daily rating limits');
} finally { $checkLimits->rollBack(); }
$week = (new DateTimeImmutable('@'.$paid))->setTimezone(new DateTimeZone('Europe/Moscow'))->modify('monday this week')->format('Y-m-d');
$round = $boxes->close($week,$paid+8*86400);
economyCheck($boxes->close($week,$paid+8*86400)===$round && count($personal(48103,'prizes')['items'])===1,'repeated contest settlement creates a single prize');
$prize = (int)$personal(48103,'prizes')['items'][0]['id'];
economyCheck($personal(48103,'prizes')['items'][0]['items']===null && !$personal(48104,'prizes')['items'],'sealed contents and other players’ awards stay private');
try { $boxes->claim(48104,$prize); throw new RuntimeException('Other player claimed prize'); } catch (yii\web\NotFoundHttpException $expected) {}
$before = $store->quantities(48103);
if ($db->driverName!=='sqlite') {
    $children = [];
    for ($i=0;$i<3;$i++) {
        $command = [PHP_BINARY,__DIR__.'/world-telegram-reward.php','reward-worker','48103',(string)$prize,'contest'];
        $process = proc_open($command,[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('Cannot start prize worker');
        $children[] = [$process,$pipes];
    }
    releaseWorkers($children);
    $receipts=[];
    foreach ($children as [$process,$pipes]) {
        $receipts[]=trim(stream_get_contents($pipes[1])); $error=stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process)!==0) throw new RuntimeException('Prize worker: '.$error);
    }
    economyCheck(count(array_unique($receipts))===1 && strlen($receipts[0])===32,'concurrent devices receive the same prize receipt');
}
$receipt = $boxes->claim(48103,$prize);
economyCheck($receipt===$boxes->claim(48103,$prize) && $personal(48103,'prizes')['items'][0]['operation_id']===$receipt['operation_id'],'history and repeated opening return one inventory operation');
foreach ($receipt['items'] as $code=>$qty) {
    $itemId=(int)(new Query())->select('id')->from('craft_item')->where(['code'=>$code])->scalar($db);
    economyCheck($store->quantities(48103)[$itemId]===($before[$itemId]??0)+$qty,'exact box quantity: '.$code);
}
// A two-item box must survive a partial grant attempt and keep its awarded contents.
$db->createCommand()->insert('referral_prize',['contest_id'=>$round,'user_id'=>48101,'place'=>2,'score'=>1,'awarded_at'=>$now,'contents'=>'{"classic-log":1,"classic-water":1}'])->execute();
$fullId = (int)$personal(48101,'prizes')['items'][0]['id'];
$db->transaction(fn()=>$store->move(48101,$stone,19*(int)$stone['stack_size']));
$fullBefore = $store->quantities(48101);
try { $boxes->claim(48101,$fullId); throw new RuntimeException('Full backpack accepted prize'); } catch (\yii\web\ConflictHttpException $expected) {}
economyCheck($fullBefore===$store->quantities(48101) && !$personal(48101,'prizes')['items'][0]['claimed_at'],'full backpack rolls back partial contents and keeps the sealed prize');
$db->transaction(fn()=>$store->move(48101,$stone,-(int)$stone['stack_size']));
economyCheck($boxes->claim(48101,$fullId)['items']===['classic-log'=>1,'classic-water'=>1],'free space permits retry of the original box');
$payout->reject(48104,'fixture review',$paid+9*86400); $payout->reject(48104,'fixture review',$paid+9*86400);
economyCheck($credits(48103)===250 && $personal(48103,'rewards')['totals']['revoked']===100,'one linked reversal preserves wallet and reward history');
