<?php
use common\services\auth\TelegramChannelClient;

$fixtureBot = (object)['type'=>'channel','name'=>'fixtures_only','bot'=>'administrator','member'=>'member','calls'=>0,'error'=>0,'hook'=>null];
Yii::$container->setSingleton(TelegramChannelClient::class, new TelegramChannelClient(
    static function (string $method, array $fields) use ($fixtureBot,$db) {
        if ($db->getTransaction()) throw new RuntimeException('external call under lock');
        ++$fixtureBot->calls;
        if ($fixtureBot->hook) ($fixtureBot->hook)();
        if ($fixtureBot->error === 1) throw new RuntimeException('simulated timeout');
        if ($fixtureBot->error) return [$fixtureBot->error,['ok'=>false,'parameters'=>['retry_after'=>8]]];
        if ($method === 'getChat') {
            $result = ['id'=>(int)$fields['chat_id'],'type'=>$fixtureBot->type,'username'=>$fixtureBot->name];
        } elseif ($method === 'getChatMember') {
            $isBot = $fields['user_id'] === '12345';
            $fixtureBot->last = $fields;
            $result = ['user'=>['id'=>(int)$fields['user_id'],'is_bot'=>$isBot], 'status'=>$isBot ? $fixtureBot->bot : $fixtureBot->member];
        } else throw new RuntimeException('unexpected method');
        return [200,['ok'=>true,'result'=>$result]];
    }
));
