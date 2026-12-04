<?php
// The existing disposable authentication fixture exercises the actual registration adapters.
use common\services\referral\Invitations;
use yii\db\Query;

$db->createCommand()->createTable('game_operation',['id'=>'varchar(32) PRIMARY KEY','user_id'=>'integer','type'=>'varchar(80)','created_at'=>'integer'],
    $db->driverName === 'mysql' ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : null)->execute();
$db->createCommand()->createTable('world_membership',['user_id'=>'integer'])->execute();
$db->createCommand()->createTable('game_actor',['user_id'=>'integer','kind'=>'varchar(16)'])->execute();
require_once dirname(__DIR__,2).'/console/world-migrations/m261204_090000_referral_program.php';
ob_start(); try { (new m261204_090000_referral_program(['db'=>$db]))->up(); } finally { ob_end_clean(); }
$db->schema->refresh();
$host = (int)$first['user']->id;
$db->createCommand()->update('user',['created_at'=>time()-4*86400,'blocked_at'=>null,'email'=>'inviter@example.org'],['id'=>$host])->execute();
if (!$service->identity($host)) {
    $hostUser = \api\modules\v1\models\User::findOne($host);
    $bind = $service->start('link',false,$host,$hostUser->auth_key)['request']; $approve($bind,'1234567890123');
    $service->complete($bind['id'],$bind['browser_secret'],$host,$hostUser->auth_key);
}
$db->createCommand()->insert('world_membership',['user_id'=>$host])->execute();
$db->createCommand()->insert('game_actor',['user_id'=>$host,'kind'=>'player'])->execute();
$db->createCommand()->insert('game_operation',['id'=>bin2hex(random_bytes(16)),'user_id'=>$host,'type'=>'world.join','created_at'=>time()])->execute();
$invites = new Invitations($db);
$offer = static fn()=>$invites->visit($first['user']->username,null,true)['token'];
$parent = static fn($user)=>(int)(new Query())->select('refovod')->from('persone')->where(['user_id'=>$user])->scalar($db);
$app->user->setIdentity(null);
$app->request->headers->remove('Authorization');
$app->set('session',new class extends \yii\web\Session { public function setFlash($key,$value=true,$removeAfterAccess=true) {} });
$app->request->setBodyParams(['username'=>'NewGardener','email'=>'new-gardener@example.org','password'=>'fixture-long-password','wall_visit_token'=>$offer()]);
tgCheck($app->runAction('site/registration')['result']===true,'password signup via invitation succeeds');
$gardener=(new Query())->select('id')->from('user')->where(['username'=>'NewGardener'])->scalar($db);
tgCheck($parent($gardener)===$host,'password signup and old referral list agree');
tgCheck(!$app->runAction('site/registration')['result'],'duplicate registration cannot create a second link');
$bindings = new \common\services\auth\TelegramBindings($db);
tgCheck(!$bindings->verified((int)$gardener),'password signup alone does not confirm referral');
$gardenerKey = \api\modules\v1\models\User::findOne($gardener)->auth_key;
$link = $service->start('link',false,(int)$gardener,$gardenerKey)['request']; $approve($link,'678766');
$service->complete($link['id'],$link['browser_secret'],(int)$gardener,$gardenerKey);
tgCheck($bindings->verified((int)$gardener),'unique Telegram confirms password signup without mail');
$r=$start(); $approve($r,'678765');
$registered=$service->complete($r['id'],$r['browser_secret'],null,null,$offer());
tgCheck($parent($registered['user']->id)===$host,'new Telegram account receives its invitation');
$r=$start(); $approve($r,'678765');
$service->complete($r['id'],$r['browser_secret'],null,null,$offer());
tgCheck((int)(new Query())->from('referral_link')->count('*',$db)===2,'subsequent Telegram login cannot create or change referral');
