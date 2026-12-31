<?php
use common\services\auth\{TelegramChannelClient, TelegramCampaign, TelegramSettings, TelegramBindings};
use common\modules\world\models\domain\ChannelReward;
use common\modules\world\models\Command;
use common\modules\world\modules\craft\models\domain\CraftStorage;
use yii\db\Query;

$channel = new TelegramCampaign($db);
economyCheck(!$channel->active(), 'unmigrated channel is disabled');
foreach (['m261106_120000_telegram_settings', 'm261231_080000_telegram_channel', 'm261231_080000_telegram_channel'] as $migration) {
    require_once $yiiRoot . '/console/migrations/' . $migration . '.php';
    ob_start(); try { (new $migration(['db'=>$db]))->up(); } finally { ob_end_clean(); }
    $db->schema->refresh();
}
(new TelegramSettings($db))->registerBot('12345','fixture_bot');
economyCheck(!$channel->active(), 'channel reward is opt-in even after rerun');
require __DIR__.'/channel-fake.php';
$settings = ['version'=>'1','revision'=>'0','enabled'=>'1','channel_id'=>'-1001234567890',
    'url'=>'https://t.me/fixtures_only','items'=>['classic-log'=>'2','classic-water'=>'3']];
foreach (['url'=>'https://t.me/fixtures_only?start=bad','channel_id'=>'@fixtures_only','items'=>['classic-log'=>'-1']] as $field=>$bad) {
    economyReject(fn()=>$channel->save(9001,[$field=>$bad]+$settings),'CHANNEL_INVALID');
}
$fixtureBot->type = 'group';
economyReject(fn()=>$channel->save(9001,$settings),'CHANNEL_MISMATCH');
$fixtureBot->type = 'channel';
$fixtureBot->bot = 'member';
economyReject(fn()=>$channel->save(9001,$settings),'CHANNEL_BOT');
$fixtureBot->bot = 'administrator';
$channel->save(9001,$settings);
economyReject(fn()=>$channel->save(9001,$settings),'CHANNEL_STALE');
$settings['revision']='1';
economyReject(fn()=>$channel->save(9001,['channel_id'=>'-1001111111111']+$settings),'CHANNEL_IMMUTABLE');
economyReject(fn()=>$channel->save(9001,['items'=>['classic-water'=>'4']]+$settings),'CHANNEL_IMMUTABLE');
$channelUser = static function (int $id) use ($newUser,$db) {
    $newUser($id);
    $identity = (new Query())->from('auth_identity')->where(['user_id'=>$id])->one($db);
    (new TelegramBindings($db))->bind($identity,$id);
    return $id;
};
$reward = new ChannelReward($db);
$terms = ['version'=>1,'revision'=>1];
$check = static function (int $id) use ($reward,$terms,$fixtureBot) {
    $checked = $reward->check($id,$terms);
    economyCheck($fixtureBot->last === ['chat_id'=>'-1001234567890','user_id'=>(string)(100000000+$id)],'server channel and current linked subject');
    return $terms + ['code'=>'telegram-channel','proof'=>$checked['proof']];
};
$give = static fn(int $id,array $body,string $key) => Command::run($id,$key,'world.goal.claim',$body,$reward->prepare($id,$body));
$key = static fn()=>bin2hex(random_bytes(16));
economyReject(fn()=>$check(9001),'CHANNEL_LINK');
foreach (['left','kicked','restricted','future',''] as $index=>$status) {
    $fixtureBot->member=$status;
    economyReject(fn()=>$check($channelUser(49100+$index)),'CHANNEL_MEMBERSHIP');
}
$store = new CraftStorage($db);
foreach (['creator','administrator','member'] as $index=>$status) {
    $fixtureBot->member=$status;
    $who = $channelUser(49200+$index);
    $proof = $check($who);
    $op=$key();
    $once=$give($who,$proof,$op);
    $calls=$fixtureBot->calls;
    economyCheck($once['channel_reward']['claimed'] && $once === $give($who,$proof,$op) && $fixtureBot->calls === $calls, $status.' receipt replays offline');
    economyReject(fn()=>$give($who,$proof,$key()),'CHANNEL_USED');
    economyCheck(array_sum($store->quantities($who))===5 && (float)(new Query())->from('persone')->where(['user_id'=>$who])->select('credit')->scalar($db)===250.0,'exact inventory, no credit change');
}
economyCheck((new \common\modules\world\models\domain\TelegramReward($db))->state($who)['can_claim'], 'link gift untouched');
// One half of the two-item pack fits. No half receipt and the same proof is retryable.
$full = $channelUser(49300);
$stone = (new Query())->from('craft_item')->where(['code'=>'classic-stone'])->one($db);
$db->transaction(fn()=>$store->move($full,$stone,19*(int)$stone['stack_size']));
$before = $store->quantities($full);
$proof = $check($full);
$op = $key();
try { $give($full,$proof,$op); throw new RuntimeException('unexpected space'); }
catch (yii\web\ConflictHttpException) {
    economyCheck($store->quantities($full)===$before && !$reward->state($full)['claimed'],'partial grant rolls back');
}
$db->transaction(fn()=>$store->move($full,$stone,-(int)$stone['stack_size']));
economyCheck($give($full,$proof,$op)['channel_reward']['claimed'],'full bag retry succeeds');

$who=$channelUser(49301);
$proof=$check($who);
$fixtureBot->bot='member';
economyReject(fn()=>$give($who,$proof,$key()),'CHANNEL_BOT');
$fixtureBot->bot='administrator';
$fixtureBot->member='left';
economyReject(fn()=>$give($who,$proof,$key()),'CHANNEL_MEMBERSHIP');
$fixtureBot->member='member';
$db->createCommand()->update('telegram_channel_check',['expires_at'=>time()-1],['user_id'=>$who])->execute();
economyReject(fn()=>$give($who,$proof,$key()),'CHANNEL_EXPIRED');
$new=$check($who);
$grant=$reward->prepare($who,$new);
$db->createCommand()->update('auth_identity',['revision'=>2],['user_id'=>$who])->execute();
economyReject(fn()=>Command::run($who,$key(),'world.goal.claim',$new,$grant),'CHANNEL_STALE');
economyReject(fn()=>$give($who,$new,$key()),'CHANNEL_EXPIRED');
economyCheck(!$reward->state($who)['claimed'],'relink fences verified claim');
$who=$channelUser(49302);
$fixtureBot->error=1;
economyReject(fn()=>$check($who),'CHANNEL_UNAVAILABLE');
$fixtureBot->error=429;
economyReject(fn()=>$check($who),'CHANNEL_LIMIT');
$calls=$fixtureBot->calls;
$fixtureBot->error=0;
economyReject(fn()=>$check($who),'CHANNEL_LIMIT');
economyCheck($fixtureBot->calls===$calls,'429 shared cooldown without hitting Telegram again');
$db->createCommand()->update('telegram_campaign',['retry_at'=>0],['id'=>1])->execute();
$who=$channelUser(49303);
for ($n=0;$n<6;$n++) $check($who);
try { for ($n=0;$n<7;$n++) $check($who); throw new RuntimeException('limit missing'); }
catch (yii\web\TooManyRequestsHttpException) { economyCheck(true,'membership rate limit'); }

if ($db->driverName !== 'sqlite') {
    foreach ([false,true] as $same) {
        $who=$channelUser($same ? 49401 : 49400);
        $proof=$check($who);
        $children=[]; $op=$key();
        for ($i=0;$i<2;$i++) {
            $args=[PHP_BINARY];
            if (php_ini_loaded_file()) array_push($args,'-c',php_ini_loaded_file());
            array_push($args,__DIR__.'/world-telegram-reward.php','reward-worker',(string)$who,$same ? $op : $key(),'channel',json_encode($proof));
            $process=proc_open($args,[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);
            $children[]=[$process,$pipes];
        }
        releaseWorkers($children);
        $results=[];
        foreach ($children as [$process,$pipes]) {
            $results[]=trim(stream_get_contents($pipes[1]));
            $err=stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            if (proc_close($process)!==0) throw new RuntimeException($err);
        }
        sort($results);
        economyCheck($results===($same ? ['ok','ok'] : ['CHANNEL_USED','ok']) && array_sum($store->quantities($who))===5
            && (int)(new Query())->from('craft_event')->where(['user_id'=>$who,'action'=>'channel_reward'])->count('*',$db)===1,
            $same ? 'concurrent replay' : 'different concurrent keys pay once');
    }
}
$swap=$channelUser(49410);
$owner=49200;
$other=$newUser(49500,false);
$original=(new Query())->from('auth_identity')->where(['user_id'=>$owner])->one($db);
// Simulate a legacy identity transfer even though normal linking also rejects the second owner.
$db->transaction(function ($db) use ($original,$other,$owner,$reward,$check) {
    $db->createCommand()->update('auth_identity',['user_id'=>$other],['id'=>$original['id']])->execute();
    $db->createCommand()->update(TelegramBindings::OWNERS,['owner_id'=>$other],['identity_id'=>$original['id']])->execute();
    economyReject(fn()=>$check($other),'CHANNEL_USED');
    $db->createCommand()->insert('auth_identity',['provider'=>'telegram','subject'=>'800000000','user_id'=>$owner,'created_at'=>time()])->execute();
    (new TelegramBindings($db))->bind((new Query())->from('auth_identity')->where(['user_id'=>$owner])->one($db),$owner);
    economyReject(fn()=>$check($owner),'CHANNEL_USED');
});
$late=$channelUser(49501);
$fixtureBot->hook=static function () use ($fixtureBot,$db,$late) {
    $fixtureBot->hook=null;
    $db->createCommand()->update('auth_identity',['revision'=>2],['user_id'=>$late])->execute();
};
economyReject(fn()=>$check($late),'CHANNEL_STALE');
$proof=$check($swap);
$fixtureBot->name='renamed_channel';
$settings['url']='https://t.me/renamed_channel';
$channel->save(9001,$settings);
economyReject(fn()=>$give($swap,$proof,$key()),'CHANNEL_STALE');
economyCheck($reward->state(49200)['claimed'],'renaming never unlocks a second prize');
$settings['revision']='2';
$grant=$reward->prepare($swap,$new=['code'=>ChannelReward::CODE,'version'=>1,'revision'=>2]+$reward->check($swap,['version'=>1,'revision'=>2]));
$channel->save(9001,['version'=>'2','channel_id'=>'-1002222222222']+$settings);
economyReject(fn()=>Command::run($swap,$key(),'world.goal.claim',$new,$grant),'CHANNEL_STALE');
$fixtureBot->error=1;
$channel->save(9001,['version'=>'2','revision'=>'3','enabled'=>'0','channel_id'=>'-1002222222222']+$settings);
economyCheck(!$reward->state($swap) && (int)(new Query())->from('telegram_campaign_log')->count('*',$db)===4,
    'disabled during outage, exact audit count');
