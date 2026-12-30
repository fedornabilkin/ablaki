<?php
// The existing fixture has enabled the provider, registered a bot and uses disposable identities.
$app->set('urlManager', $dispatchConfig['components']['urlManager'] + ['class' => yii\web\UrlManager::class]);
$app->set('response', ['class' => FixtureJsonResponse::class]);
$tx = $db->beginTransaction();
try {
    [$status, , $json] = fixtureApiRequest('GET', 'auth/telegram/config', null);
    tgCheck($status === 200 && $json->telegram->enabled === true, 'public Telegram configuration is boolean');
    [$status, , $json] = fixtureApiRequest('POST', 'auth/telegram/start', null, [], ['purpose' => 'login']);
    tgCheck($status === 200 && $json->request->status === 'pending' && is_int($json->request->expires_at)
        && is_string($json->request->id) && is_string($json->request->browser_secret), 'login request JSON contract');
    $proof = ['request_id' => $json->request->id, 'browser_secret' => $json->request->browser_secret];
    [$status, , $json] = fixtureApiRequest('POST', 'auth/telegram/status', null, [], $proof);
    tgCheck($status === 200 && $json->request->status === 'pending' && !isset($json->request->browser_secret), 'poll by browser proof');
    tgCheck(fixtureApiRequest('POST', 'auth/telegram/complete', null, [], $proof)[0] === 409, 'pending request cannot complete');
    $subject = ['request_id' => $proof['request_id'], 'telegram_user_id' => '100000005'];
    foreach (['register','prepare','confirm'] as $name) {
        tgCheck(fixtureApiRequest('POST', 'auth/telegram/bot/'.$name, 'fixture-not-a-bot', [], $subject)[0] === 401, 'service credential required: '.$name);
    }
    [$status, , $json] = fixtureApiRequest('POST', 'auth/telegram/bot/register', $config->apiKey, [], ['bot_id'=>'12345', 'bot_username'=>'AblakinTestBot']);
    tgCheck($status === 200 && $json->bot->registered === true, 'registered service identity');
    [$status, , $json] = fixtureApiRequest('POST', 'auth/telegram/bot/prepare', $config->apiKey, [], $subject);
    tgCheck($status === 200 && $json->request->id === $proof['request_id'], 'bot can prepare only with its credential');
    [$status, , $json] = fixtureApiRequest('POST', 'auth/telegram/bot/confirm', $config->apiKey, [], $subject + ['approve'=>false]);
    tgCheck($status === 200 && is_string($json->request->status), 'authorized bot decision document');
    [$status, , $json] = fixtureApiRequest('POST', 'auth/telegram/cancel', null, [], $proof);
    tgCheck($status === 200 && is_string($json->request->status), 'browser cancel document');
    [$status, , $started] = fixtureApiRequest('POST', 'auth/telegram/start', null, [], ['purpose' => 'login']);
    tgCheck($status === 200, 'a returning member can start a login');
    $memberProof = ['request_id' => $started->request->id, 'browser_secret' => $started->request->browser_secret];
    $subject = ['request_id' => $memberProof['request_id'], 'telegram_user_id' => '444'];
    tgCheck(fixtureApiRequest('POST', 'auth/telegram/bot/prepare', $config->apiKey, [], $subject)[0] === 200,
        'the service prepares the linked account');
    tgCheck(fixtureApiRequest('POST', 'auth/telegram/bot/confirm', $config->apiKey, [], $subject + ['approve' => true])[0] === 200,
        'the service approves the linked account');
    [$status, , $session] = fixtureApiRequest('POST', 'auth/telegram/complete', null, [], $memberProof);
    tgCheck($status === 200 && is_string($session->token) && (int)$session->user->id === (int)$second['user']->id,
        'browser proof completes login for the linked member');
    foreach ([null, 'invalid-member'] as $credential) {
        tgCheck(fixtureApiRequest('GET','auth/telegram/identity',$credential)[0] === 401, 'identity requires a current member');
        tgCheck(fixtureApiRequest('POST','auth/telegram/channel-check',$credential)[0] === 401, 'guest cannot check membership');
        tgCheck(fixtureApiRequest('POST','auth/telegram/unlink',$credential)[0] === 401, 'unlink requires a current member');
    }
    [$status, , $json] = fixtureApiRequest('GET', 'auth/telegram/identity', $session->token);
    tgCheck($status === 200 && property_exists($json, 'telegram') && property_exists($json, 'world_reward'), 'member identity JSON');
    tgCheck(fixtureApiRequest('POST','auth/telegram/channel-check',$session->token,[],['user_id'=>123])[0] === 400, 'no client-supplied Telegram subject');
    tgCheck(fixtureApiRequest('POST','auth/telegram/unlink',$session->token)[0] === 400, 'authorized unlink validates the submitted password');
    $db->createCommand()->update('user', ['password_hash' => \dektrium\user\helpers\Password::hash($password)], ['id' => $second['user']->id])->execute();
    [$status, , $unlinked] = fixtureApiRequest('POST', 'auth/telegram/unlink', $session->token, [], ['password' => $password]);
    tgCheck($status === 200 && property_exists($unlinked, 'telegram') && $unlinked->telegram === null, 'member can unlink with the correct password');
} finally {
    $tx->rollBack();
}
