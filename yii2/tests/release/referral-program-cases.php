<?php
// Shares only the disposable full-world fixture bootstrapped by world-telegram-reward.php.
use common\services\referral\{ContestPrizes, Invitations, ReferralDashboard, ReferralRewards, WeeklyContestSchedule};
use yii\db\Query;

require_once $yiiRoot.'/console/world-migrations/m261204_090000_referral_program.php';
ob_start();
try { for ($i=0;$i<2;$i++) (new m261204_090000_referral_program(['db'=>$db]))->up(); }
finally { ob_end_clean(); }
foreach ([['persone','refovod'],['user','created_at'],['user','blocked_at']] as [$table,$column]) {
    if (!$db->getTableSchema($table,true)->getColumn($column)) $db->createCommand()->addColumn($table,$column,'integer')->execute();
}
require_once $yiiRoot.'/console/migrations/m261106_140000_telegram_unlink.php';
require_once $yiiRoot.'/console/migrations/m261204_110000_telegram_binding_history.php';
require_once $yiiRoot.'/console/world-migrations/m261204_120000_referral_contest_period.php';
require_once $yiiRoot.'/console/world-migrations/m261204_180000_referral_weekly_schedule.php';
ob_start();
try {
    (new m261106_140000_telegram_unlink(['db'=>$db]))->up();
    (new m261204_110000_telegram_binding_history(['db'=>$db]))->up();
    (new m261204_120000_referral_contest_period(['db'=>$db]))->up();
    (new m261204_180000_referral_weekly_schedule(['db'=>$db]))->up();
} finally { ob_end_clean(); }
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
    $db->createCommand()->insert('auth_identity',['provider'=>'telegram','subject'=>(string)$id,'user_id'=>$id,'created_at'=>$now])->execute();
    $identity = (new Query())->from('auth_identity')->where(['provider'=>'telegram','user_id'=>$id])->one($db);
    (new \common\services\auth\TelegramBindings($db))->bind($identity,$id);
    $db->createCommand()->insert('game_actor',['kind'=>'player','user_id'=>$id])->execute();
    $db->createCommand()->insert('world_membership',['user_id'=>$id,'joined_at'=>$now,'grace_until'=>$now,'world_id'=>$membership['world_id'],'starter_site_id'=>$membership['starter_site_id']])->execute();
    $activity($id,'world.join',$now-5);
}
// Real receipts from world-economy-runtime.php, including the legacy craft endpoint and mining resumes.
$proof = $db->beginTransaction();
try {
    $count = static fn(string $type) => (int)$invites->actions(9004)->andWhere(['type'=>$type])->count('*',$db);
    $cityId = (int)(new Query())->select('parent_id')->from('world_node')->where(['id'=>
        (new Query())->select('starter_site_id')->from('world_membership')->where(['user_id'=>9004])])->scalar($db);
    $again = \common\modules\world\models\Command::run(9004, bin2hex(random_bytes(16)), 'world.start', ['city_id'=>$cityId],
        static fn($op)=>\common\modules\world\models\StarterPack::enter(9004,$cityId,$op));
    economyCheck(!isset($again['build']) && $count('world.start')===1, 'real Atlas activation counts once across replay and new-key reopening');
    $activity(9004,'craft.craft',time());
    $activity(9004,'world.automation.step',time());
    economyCheck($count('craft.craft')===4 && $count('world.automation.step')===0,
        'only actual craft outputs count, not an empty operation or automatic step');
    economyCheck($count('world.source.complete')===4,'four deliveries, regardless of resume receipts');
    $work = (new Query())->from('world_source_work')->where(['user_id'=>9004,'status'=>'completed'])->one($db);
    $db->createCommand()->update('world_source_work',['definition_json'=>'{"automatic_progress":true}'],['id'=>$work['id']])->execute();
    economyCheck($count('world.source.complete')===3,'automated finish of a manually started batch does not count');
    $db->createCommand()->delete('game_command',['user_id'=>9004,'command_type'=>'world.mining.start'])->execute();
    economyCheck($count('world.source.complete')===0,'automatic deliveries without a player receipt do not qualify');
} finally { $proof->rollBack(); }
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
$db->transaction(fn()=>$invites->attach(48101,$visit['token']));
economyCheck(!(new Query())->from('referral_link')->exists($db),'self invitation is rejected');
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
$chain = $db->beginTransaction();
try {
    $secondWall = $invites->visit('Reward48102',null,true);
    $db->transaction(fn()=>$invites->attach(48104,$secondWall['token']));
    $parents = (new Query())->from('referral_link')->where(['user_id'=>48104])->one($db);
    economyCheck((int)$parents['owner_id']===48103 && (int)$parents['ancestor_id']===48102
        && (int)(new Query())->select('refovod')->from('persone')->where(['user_id'=>48104])->scalar($db)===48103,
        'another wall cannot move the registered account or its second level');
    $db->createCommand()->update('persone',['refovod'=>48103],['user_id'=>48101])->execute();
    $db->transaction(fn()=>$invites->attach(9004,$secondWall['token']));
    economyCheck(!(new Query())->from('referral_link')->where(['user_id'=>9004])->exists($db),
        'cyclic ancestor chain rejected');
} finally { $chain->rollBack(); }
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
$unlinked = $db->beginTransaction();
try {
    $db->createCommand()->update('auth_identity',['user_id'=>null],['user_id'=>48104,'provider'=>'telegram'])->execute();
    $payout->process(48104,$paid);
    economyCheck(!$personal(48104,'rewards')['verified'] && $personal(48103,'rewards')['totals']['released']===0,
        'unlinked Telegram suspends pending qualification and payout');
    $bindings = new \common\services\auth\TelegramBindings($db);
    $identity = (new Query())->from('auth_identity')->where(['subject'=>'48104','provider'=>'telegram'])->one($db);
    $bindings->record($identity,48104,'unlinked');
    try {
        $bindings->bind($identity,48103);
        throw new RuntimeException('Identity moved to another account');
    } catch (\yii\web\ConflictHttpException $expected) {}
    $bindings->bind($identity,48104);
    $db->createCommand()->update('auth_identity',['user_id'=>48104],['id'=>$identity['id']])->execute();
    $payout->process(48104,$paid);
    economyCheck($bindings->verified(48104) && $personal(48103,'rewards')['totals']['released']===100,
        'only the original Telegram owner can resume the same awards');
} finally { $unlinked->rollBack(); }
$history = static fn(string $table) => (int)(new Query())->from($table)->where(['type'=>'referral','user_id'=>[48102,48103,48104]])->count('*',$db);
fixtureTrigger($db,'referral_abort','INSERT','history_rating','fixture rollback');
try {
    try { $payout->process(48104,$paid); throw new RuntimeException('Failure not injected'); }
    catch (\yii\db\Exception $e) { if (!str_contains($e->getMessage(),'fixture rollback')) throw $e; }
    economyCheck(!$history('history_balance') && !$history('history_rating') && $personal(48103,'rewards')['totals']['pending']===100,
        'failed rating journal rolls back wallets, histories and release');
} finally { dropFixtureTrigger($db,'referral_abort','history_rating'); }
if ($db->driverName==='pgsql') {
    $workers = [];
    for ($i=0; $i<3; $i++) {
        $process = proc_open([PHP_BINARY,__DIR__.'/world-telegram-reward.php','reward-worker','48104',(string)$paid,'referral'],
            [['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('Cannot start referral worker');
        $workers[] = [$process,$pipes];
    }
    releaseWorkers($workers);
    foreach ($workers as [$process,$pipes]) {
        $error=stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process)!==0) throw new RuntimeException('Referral worker: '.$error);
    }
}

$payout->process(48104,$paid); $payout->process(48104,$paid);
$credits = static fn(int $id)=>(int)(new Query())->select('credit')->from('persone')->where(['user_id'=>$id])->scalar($db);
economyCheck($credits(48103)===350 && $credits(48104)===300 && $credits(48102)===275,'48-hour release updates each wallet exactly once');
economyCheck($history('history_balance')===3 && $history('history_rating')===3,
    'concurrent release and retries post one wallet and rating entry per recipient');
$week = (int)(new Query())->select('registered_at')->from('referral_link')->where(['user_id'=>48104])->scalar($db) + 7*86400;
$activity(48104,'world.crop.harvest',$week-1);
$payout->process(48104,$week);
economyCheck($personal(48103,'rewards')['totals']['pending']===0,'elapsed week without new activity is insufficient');
$activity(48104,'world.crop.harvest',$week);
$payout->process(48104,$week-1);
economyCheck($personal(48103,'rewards')['totals']['pending']===0,'a concurrent future action cannot qualify the previous cutoff');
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
$contestRoute = 'referral-contest/index';
$app->getBehavior('access')->allowActions[] = $contestRoute;
adminReject(403,fn()=>adminPage($contestRoute),'contest builder requires p-admin');
adminReject(403,fn()=>adminPage($contestRoute, [], [], ['action'=>'weekly-schedule','enabled'=>'1']), 'only an administrator can enable the weekly schedule');
$app->authManager->assign($adminPermission,9001); $app->user->switchIdentity(new CraftIdentity());
$schedule = new WeeklyContestSchedule($db);
$switch = ['action'=>'weekly-schedule','enabled'=>'1'];
adminReject(400, fn()=>adminPage($contestRoute, [], [], $switch, false), 'weekly switch requires CSRF');
adminReject(400, fn()=>adminPage($contestRoute, [], [], ['action'=>'weekly-schedule','enabled'=>'yes']), 'weekly switch rejects invalid input');
$settingsTest = $db->beginTransaction();
try {
    adminPage($contestRoute, [], [], $switch);
    economyCheck($schedule->isEnabled(), 'admin can enable the weekly schedule through the contest builder');
    adminPage($contestRoute, [], [], ['action'=>'weekly-schedule','enabled'=>'0']);
    economyCheck(!$schedule->isEnabled(), 'clearing the switch persists across reads');
} finally { $settingsTest->rollBack(); }
$next = new DateTimeImmutable('+10 days',new DateTimeZone('Europe/Moscow'));
$draft = ['title'=>'Пробный конкурс','start'=>$next->format('Y-m-d').'T12:15','end'=>$next->modify('+3 days')->format('Y-m-d').'T13:45',
    'item'=>[1=>['classic-bed'],2=>['classic-water','classic-stick'],3=>['classic-herb']],
    'qty'=>[1=>[1],2=>[1,1],3=>[1]]];
adminReject(400,fn()=>adminPage($contestRoute,[],[],$draft,false),'contest builder checks CSRF');
$html = adminPage($contestRoute,[],[],$draft);
economyCheck(str_contains($html,'100.0000') && preg_match('/name="digest" value="([a-f0-9]{64})"/',$html,$match),'admin previews the calculated fund before publication');
$stale = $draft; $stale['qty'][1][0] = 2;
$html = adminPage($contestRoute,[],[],$stale+['digest'=>$match[1],'action'=>'publish']);
economyCheck(str_contains($html,'Расчёт изменился') && !(new Query())->from('referral_contest')->exists($db),'changed prize quantities require a fresh preview');
adminPage($contestRoute,[],[],$draft+['digest'=>$match[1],'action'=>'publish']);
economyCheck((new Query())->from('referral_contest')->where(['title'=>$draft['title'],'closed_at'=>0])->exists($db),'admin publishes the previewed period');
$app->authManager->revoke($adminPermission,9001); $app->user->switchIdentity(new CraftIdentity());
$fundCatalog = \common\services\referral\ContestFund::catalog($db);
economyCheck(!isset($fundCatalog[\common\modules\world\models\domain\ShelterCatalog::CODE]),'reserved starter shelter is not offered as a prize');
$fund = \common\services\referral\ContestFund::calculate($fundCatalog,[
    1=>['classic-bed'=>1], 2=>['classic-water'=>1,'classic-stick'=>1], 3=>['classic-herb'=>1],
]);
economyCheck($fund['total']==='100.0000' && $fund['values']===[1=>'80.0000',2=>'15.0000',3=>'5.0000']
    && $fund['contents'][2]===['classic-water'=>5,'classic-stick'=>5],'object, resource and mixed whole-item baskets split 80/15/5');
$custom = $db->beginTransaction();
try {
    $boxes->schedule('Городские приглашения',$paid,$paid+600,$fund,$paid);
    try { $boxes->schedule('Дубликат',$paid,$paid+600,$fund,$paid); throw new RuntimeException('Duplicate period'); } catch (InvalidArgumentException $expected) {}
    foreach ([[48102,48101,$paid+599],[48103,48102,$paid+600]] as [$child,$parent,$at]) {
        $db->createCommand()->insert('referral_reward',['invitee_id'=>$child,'recipient_id'=>$parent,'event'=>'qualified','role'=>'direct','credits'=>100,
            'rating'=>10,'status'=>'released','released_at'=>$at,'due_at'=>$at])->execute();
    }
    $boxes->schedule('Полный пьедестал',$paid,$paid+601,$fund,$paid);
    $boxes->closeDue($paid+599);
    economyCheck(!$personal(48103,'prizes')['items'],'contest stays open until exact end');
    $schedule->settle($paid+600); $schedule->settle($paid+600);
    $rows=(new Query())->from('referral_prize')->orderBy('place')->all($db);
    economyCheck(count($rows)===2 && (int)$rows[0]['user_id']===48103 && (int)$rows[1]['user_id']===48101
        && json_decode($rows[0]['contents'],true)===$fund['contents'][1] && json_decode($rows[1]['contents'],true)===$fund['contents'][2],
        'custom contest includes start, excludes end and awards published shares once');
    $boxes->closeDue($paid+601);
    $podium = (new Query())->select('id')->from('referral_contest')->where(['title'=>'Полный пьедестал'])->scalar($db);
    $all = (new Query())->from('referral_prize')->where(['contest_id'=>$podium])->orderBy('place')->all($db);
    economyCheck(count($all)===3 && array_map('intval',array_column($all,'user_id'))===[48103,48101,48102]
        && array_map(static fn($row)=>json_decode($row['contents'],true),$all)===array_values($fund['contents']),
        'all three winners get their configured 80/15/5 baskets');
} finally { $custom->rollBack(); }
$calendarTest = $db->beginTransaction();
$oldStart = getenv('REFERRAL_CONTEST_START');
try {
    $db->createCommand()->delete('referral_weekly_schedule')->execute();
    putenv('REFERRAL_CONTEST_START');
    $at = static fn(string $date) => (new DateTimeImmutable($date, new DateTimeZone('Europe/Moscow')))->getTimestamp();
    $weeks = static fn() => (new Query())->select('week')->from('referral_contest')
        ->where(['>', 'closed_at', 0])->orderBy('week')->column($db);
    $schedule->settle($at('2026-03-06'));
    economyCheck($weeks() === [], 'auto contests are initially off');
    $schedule->setEnabled(true, $at('2026-03-08 23:59:59'));
    $schedule->setEnabled(true, $at('2026-03-08 23:59:59'));
    $schedule->setEnabled(false, $at('2026-03-09 00:00:01'));
    $schedule->settle($at('2026-03-15 23:59:59'));
    economyCheck($weeks() === [], 'a started Moscow week stays open until Monday');
    $schedule->settle($at('2026-03-16 00:00:00'));
    economyCheck($weeks() === ['2026-03-09'], 'switching off preserves the started week');
    $schedule->setEnabled(true, $at('2026-03-29 12:00'));
    $schedule->setEnabled(false, $at('2026-04-02'));
    $schedule->settle($at('2026-04-20'));
    $schedule->settle($at('2026-04-20'));
    economyCheck($weeks() === ['2026-03-09','2026-03-30'], 'catch-up after a pause skips disabled weeks and repeats safely');
    putenv('REFERRAL_CONTEST_START=2025-11-03');
    $schedule->settle($at('2026-04-20'));
    economyCheck(count($weeks()) === 2, 'changing the environment after import cannot alter the saved calendar');
    // Simulate a deployment and admin changes before a first cron tick with the old date.
    $db->createCommand()->delete('referral_weekly_schedule', ['effective_from'=>0])->execute();
    $schedule->settle($at('2026-04-20'));
    economyCheck(count($weeks()) === 14 && !$schedule->isEnabled(), 'late legacy import respects the switch and twelve-round limit');
    $schedule->settle($at('2026-04-20'));
    economyCheck(count($weeks()) === 20 && !in_array('2026-03-16', $weeks(), true), 'the next tick finishes the older eligible weeks');
} finally {
    $calendarTest->rollBack();
    putenv($oldStart === false ? 'REFERRAL_CONTEST_START' : 'REFERRAL_CONTEST_START='.$oldStart);
}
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
