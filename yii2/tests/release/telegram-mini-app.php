<?php
use common\services\auth\TelegramMiniApp;
use yii\db\Query;

// Only this disposable API application trusts our temporary signer.
$keys=sodium_crypto_sign_keypair();
$makeLaunch=static function(int $subject,int $when,string $bot='12345')use($keys){
    $data=['auth_date'=>(string)$when,'query_id'=>bin2hex(random_bytes(12)),
        'user'=>json_encode(['id'=>$subject,'first_name'=>'А & Б','username'=>'different_name'],JSON_UNESCAPED_UNICODE)];
    $message=$bot.':WebAppData';
    foreach ($data as $k=>$v) $message.="\n$k=$v";
    $data['signature']=rtrim(strtr(base64_encode(sodium_crypto_sign_detached($message,sodium_crypto_sign_secretkey($keys))),'+/','-_'),'=');
    $data['hash']=str_repeat('0',64);
    return http_build_query(array_reverse($data),'','&',PHP_QUERY_RFC3986);
};
$launch=static fn(string $data)=>fixtureApiRequest('POST','auth/telegram/mini-app',null,[],['init_data'=>$data]);
$valid=$makeLaunch(1234567890123,time());
$tx=$db->beginTransaction();
try {
    tgCheck($launch($valid)[0]===401,'fixture cannot authenticate with production key');
    tgCheck(fixtureApiRequest('POST','auth/telegram/mini-app',null,[],['telegram_user_id'=>444])[0]===400,'reject unsigned subject');
    Yii::$container->setSingleton(TelegramMiniApp::class,new TelegramMiniApp(bin2hex(sodium_crypto_sign_publickey($keys))));
    tgCheck($launch($makeLaunch(1234567890123,time()-301))[0]===410,'expired launch');
    tgCheck($launch($makeLaunch(1234567890123,time()+90))[0]===401,'future launch');
    tgCheck($launch($makeLaunch(1234567890123,time(),'8888'))[0]===401,'different bot');
    tgCheck($launch($valid.'&user=1')[0]===401,'duplicate field');
    tgCheck($launch(str_replace('1234567890123','1234567890124',$valid))[0]===401,'tampered subject');
    $tx->rollBack();
    $tx=$db->beginTransaction();
    $before=(new Query())->from('user')->count();
    tgCheck($launch($makeLaunch(1000009001,time()))[0]===403,'unbound subject cannot register');
    tgCheck($launch($makeLaunch(555,time()))[0]===403,'blocked subject denied');
    tgCheck(fixtureApiRequest('POST','auth/telegram/mini-app',$first['token'],[],['init_data'=>$valid])[0]===409,'no implicit switch');
    [$status, , $miniSession]=$launch($valid);
    tgCheck($status===200&&(int)$miniSession->user->id===(int)$first['user']->id&&$miniSession->token===$first['token'],'signed launch returns existing session despite name change');
    tgCheck($launch($valid)[0]===409&&$launch(implode('&',array_reverse(explode('&',$valid))))[0]===409,'reject replay and reordering');
    tgCheck($launch(str_replace(str_repeat('0',64),str_repeat('1',64),$valid))[0]===409,'excluded hash cannot defeat replay');
    tgCheck((new Query())->from('user')->count()===$before&&(int)(new Query())->from('auth_audit')->where(['event'=>'telegram.mini.login'])->count()===1,'one receipt and no registrations');
    $db->createCommand()->update('user',['auth_key'=>'rotated'],['id'=>$first['user']->id])->execute();
    tgCheck($launch($valid)[0]===409,'logout prevents launch reuse');
} finally {
    if ($tx->isActive) $tx->rollBack();
    Yii::$container->clear(TelegramMiniApp::class);
}
