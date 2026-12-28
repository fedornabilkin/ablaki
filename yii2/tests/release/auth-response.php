<?php
require_once __DIR__ . '/fixtures/database.php';

// Real login actions and serializer, using an isolated database.
defined('YII_ENABLE_ERROR_HANDLER') || define('YII_ENABLE_ERROR_HANDLER', false);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
Yii::setAlias('@common', dirname(__DIR__, 2) . '/common');
Yii::setAlias('@api', dirname(__DIR__, 2) . '/api');
error_reporting(E_ALL & ~E_DEPRECATED);
// Load real policies before test output (API config removes an HTTP header).
$authApiConfig = require dirname(__DIR__, 2) . '/api/config/main.php';
$authCommonConfig = require dirname(__DIR__, 2) . '/common/config/main.php';

require_once __DIR__ . '/api-dispatch.php';

use api\modules\v1\models\User;
use yii\web\Application;

function authResponseCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo 'PASS ' . $message . PHP_EOL;
}

function authWithoutPasswordWrites(Application $app, string $action, array $params = [])
{
    $before = $app->db->createCommand('SELECT * FROM {{user}} ORDER BY id')->queryAll();
    $protected = array_diff(array_keys($before[0]), ['last_login_at', 'latest_activity', 'auth_key']);
    fixtureTrigger($app->db, 'reject_login_writes', 'UPDATE OF ' . implode(', ', $protected), 'user', 'login must not write passwords');
    try {
        $result = $app->runAction('site/' . $action, $params);
        $after = $app->db->createCommand('SELECT * FROM {{user}} ORDER BY id')->queryAll();
        foreach ($before as &$row) unset($row['last_login_at'], $row['latest_activity'], $row['auth_key']);
        unset($row);
        foreach ($after as &$row) unset($row['last_login_at'], $row['latest_activity'], $row['auth_key']);
        unset($row);
        authResponseCheck($before === $after, 'login preserves passwords and profile data while retaining the existing token flow');
        return $result;
    } finally {
        dropFixtureTrigger($app->db, 'reject_login_writes', 'user');
    }
}

Yii::$container->set(\dektrium\user\models\User::class, User::class);
Yii::$container->set(\yii\rest\Serializer::class, \api\components\ListSerializer::class);
$app = new Application([
    'id' => 'auth-response-test',
    'basePath' => dirname(__DIR__, 2),
    'runtimePath' => sys_get_temp_dir() . '/ablakin-auth-presence-' . uniqid(),
    // CI installs without Composer plugins: bootstrap dependencies explicitly.
    'extensions' => [],
    'bootstrap' => [\dektrium\user\Bootstrap::class],
    'controllerNamespace' => 'api\controllers',
    'modules' => ['user' => [
        'class' => \dektrium\user\Module::class,
        'modelMap' => ['User' => User::class],
        'debug' => false,
    ]],
    'components' => [
        'mailer' => $authCommonConfig['components']['mailer'],
        'db' => fixtureDatabase(),
        'request' => ['cookieValidationKey' => 'fixture-only', 'scriptFile' => __FILE__, 'scriptUrl' => '/index.php', 'hostInfo' => 'http://test.invalid'],
        'user' => ['identityClass' => User::class, 'enableSession' => false, 'enableAutoLogin' => false],
        'response' => ['class' => FixtureJsonResponse::class, 'format' => \yii\web\Response::FORMAT_JSON],
        'urlManager' => $authApiConfig['components']['urlManager'],
        'cache' => ['class' => \yii\caching\ArrayCache::class],
        'i18n' => ['translations' => ['user*' => [
            'class' => \yii\i18n\PhpMessageSource::class,
            'basePath' => '@vendor/dektrium/yii2-user/messages',
        ]]],
    ],
]);
$app->request->getHeaders()->set('Accept', 'application/json');
$db = $app->db;
try {
    $mailer = $app->mailer;
    authResponseCheck($mailer instanceof \yii\symfonymailer\Mailer && $mailer->useFileTransport, 'mail uses Symfony and local delivery');
    $message = $mailer->compose()->setFrom('sender@example.org')->setTo('player@example.org')
        ->setSubject('Проверка')->setTextBody('Test message')->setHtmlBody('<p>Test message</p>');
    authResponseCheck($message->send() && count(glob($app->runtimePath . '/mail/*.eml')) === 1, 'Yii text and HTML mail is saved locally');
    foreach (["player@example.org\r\nInvalid", 'player@[127.0.0.1]invalid'] as $invalidAddress) {
        try {
            $mailer->compose()->setTo($invalidAddress);
            throw new RuntimeException('Invalid recipient accepted');
        } catch (\Symfony\Component\Mime\Exception\ExceptionInterface $expected) {
            authResponseCheck(true, 'invalid mail recipient rejected before delivery');
        }
    }
    $primaryKey = $db->getQueryBuilder()->getColumnType('pk');
    $db->createCommand('CREATE TABLE {{user}} (id ' . $primaryKey . ', username TEXT, email TEXT,
        password_hash TEXT, auth_key TEXT, created_at INTEGER, updated_at INTEGER,
        last_login_at INTEGER, latest_activity TIMESTAMP, confirmed_at INTEGER, blocked_at INTEGER)')->execute();
    $db->createCommand('CREATE TABLE persone (id ' . $primaryKey . ', user_id INTEGER UNIQUE,
        bonus_count INTEGER DEFAULT 0, refovod INTEGER DEFAULT 0, rating NUMERIC DEFAULT 0,
        balance NUMERIC DEFAULT 0, credit NUMERIC DEFAULT 0)')->execute();
    $db->createCommand('CREATE TABLE forum_comment_gift (id ' . $primaryKey . ', amount INTEGER NOT NULL DEFAULT 1, comment_id INTEGER, user_id INTEGER, recipient_id INTEGER, created_at INTEGER)')->execute();
    $db->createCommand("INSERT INTO forum_comment_gift (id,comment_id,user_id,recipient_id,created_at) VALUES (1,1,1,2,1),(2,2,1,2,2),(3,3,2,1,3)")->execute();
    $db->createCommand()->insert('user', [
        'id' => 1, 'username' => 'FixtureUser', 'email' => 'fixture@example.invalid',
        'password_hash' => password_hash('fixture-password', PASSWORD_BCRYPT),
        'auth_key' => 'fixture-initial-key', 'created_at' => 1, 'updated_at' => 1,
        'last_login_at' => 0, 'confirmed_at' => 1, 'blocked_at' => null,
    ])->execute();
    $db->createCommand()->insert('persone', [
        'id' => 1, 'user_id' => 1, 'bonus_count' => 2, 'refovod' => 0,
        'rating' => 1.25, 'balance' => 123.5, 'credit' => 7,
    ])->execute();

    $db->createCommand()->resetSequence('user')->execute();
    $db->createCommand()->resetSequence('persone')->execute();
    foreach ([false, true] as $hasDescription) {
        $expectedDescription = $hasDescription ? 'Existing profile text' : null;
        if ($hasDescription) {
            $db->createCommand('ALTER TABLE persone ADD COLUMN description TEXT')->execute();
            $db->createCommand()->update('persone', ['description' => $expectedDescription], ['id' => 1])->execute();
            $db->schema->refreshTableSchema('persone');
        }
        $schema = $hasDescription ? 'current schema' : 'legacy schema without description';
        foreach (['login-key', 'login'] as $action) {
            $app->user->setIdentity(null);
            $app->response->setStatusCode(200);
            $key = $db->createCommand('SELECT auth_key FROM {{user}} WHERE id=1')->queryScalar();
            $_SERVER['REQUEST_METHOD'] = $action === 'login' ? 'POST' : 'GET';
            $app->request->setBodyParams(['login' => 'FixtureUser', 'password' => 'fixture-password', 'rememberMe' => 0]);
            $response = authWithoutPasswordWrites($app, $action, $action === 'login-key' ? ['key' => $key] : []);
            authResponseCheck($app->response->statusCode === 200 && $response['user']['id'] === 1
                && $app->user->id === 1, $action . ' returns a serialized authenticated user on ' . $schema);
            authResponseCheck(array_key_exists('description', $response['user']['person'])
                && $response['user']['person']['description'] === $expectedDescription, 'optional description is preserved on ' . $schema);
            authResponseCheck($response['user']['email'] === 'fixture@example.invalid'
                && (float)$response['user']['person']['balance'] === 123.5
                && (float)$response['user']['person']['credit'] === 7.0, 'owner receives email and account values');
            authResponseCheck($response['user']['person']['forum_credits_sent'] === 2,
                'profile statistics counts sent gifts and excludes received gifts');
            authResponseCheck($response['token'] === $db->createCommand('SELECT auth_key FROM {{user}} WHERE id=1')->queryScalar(), 'returned token matches persisted credentials');
            authResponseCheck(\common\services\user\UserActivity::timestamp($db->createCommand('SELECT latest_activity FROM {{user}} WHERE id=1')->queryScalar()) >= time() - 5, 'successful login updates persistent activity');
            if ($action === 'login-key') authResponseCheck($response['token'] !== $key, 'existing key rotation is preserved');
            else authResponseCheck($response['token'] === $key, 'password login preserves an existing key');
        }
        $app->user->setIdentity(null);
        $public = User::findOne(1)->toArray();
        authResponseCheck(!array_key_exists('email', $public) && !array_key_exists('credit', $public['person'])
            && !array_key_exists('balance', $public['person']), 'public serialization retains private-field restrictions on ' . $schema);
    }
    require __DIR__ . '/site-api-cases.php';
    $db->createCommand()->update('persone', ['description' => null], ['id' => 1])->execute();
    authResponseCheck(User::findOne(1)->toArray()['person']['description'] === null, 'nullable description stays null on current schema');
    $db->createCommand()->update('persone', ['description' => ''], ['id' => 1])->execute();
    authResponseCheck(User::findOne(1)->toArray()['person']['description'] === '', 'empty description stays empty');
    $app->user->setIdentity(null);
    $invalid = $app->runAction('site/login-key', ['key' => 'invalid-fixture-key']);
    authResponseCheck($app->user->isGuest && isset($invalid['errors'])
        && !array_key_exists('user', $invalid) && !array_key_exists('token', $invalid), 'invalid key still rejects login');
    authResponseCheck($app->response->statusCode === 401, 'invalid credentials return HTTP 401');
    foreach ([null, '', '   '] as $emptyKey) {
        $app->user->setIdentity(null);
        $db->createCommand()->update('user', ['auth_key' => $emptyKey], ['id' => 1])->execute();
        $app->request->setBodyParams(['login' => 'FixtureUser', 'password' => 'fixture-password']);
        $response = authWithoutPasswordWrites($app, 'login');
        authResponseCheck(is_string($response['token']) && strlen($response['token']) >= 32
            && $response['token'] === $db->createCommand('SELECT auth_key FROM {{user}} WHERE id=1')->queryScalar(),
            'password login repairs an empty token and persists it before returning');
        authResponseCheck(User::findIdentityByAccessToken($response['token'])->id === 1,
            'issued token authenticates subsequent API requests');
    }
    $db->createCommand()->update('user', ['auth_key' => 'fixture-initial-key'], ['id' => 1])->execute();
    foreach ([['FixtureUser', 'incorrect'], ['MissingUser', 'fixture-password']] as $credentials) {
        $app->user->setIdentity(null);
        $app->request->setBodyParams(['login' => $credentials[0], 'password' => $credentials[1]]);
        $response = $app->runAction('site/login');
        authResponseCheck($app->response->statusCode === 401 && $app->user->isGuest
            && isset($response['errors']) && !isset($response['token']), 'bad password or unknown user never issues a token');
    }
    authResponseCheck(in_array(1, \common\services\user\PresenceService::todayIds(), true),
        'successful login records activity without a presence table');
    fixtureTrigger($db, 'reject_token', 'UPDATE OF auth_key', 'user', null);
    $key = $db->createCommand('SELECT auth_key FROM {{user}} WHERE id=1')->queryScalar();
    try {
        $app->runAction('site/login-key', ['key' => $key]);
        throw new RuntimeException('An unpersisted token must not be returned');
    } catch (\yii\base\Exception $expected) {
        authResponseCheck($db->createCommand('SELECT auth_key FROM {{user}} WHERE id=1')->queryScalar() === $key,
            'failed credential write never returns a new unusable token');
    }
    dropFixtureTrigger($db, 'reject_token', 'user');
    require __DIR__ . '/legacy-auth-cases.php';
    require __DIR__ . '/auth-algorithm-cases.php';
    require __DIR__ . '/admin-auth-cases.php';
    echo "Authentication response regression passed without any live API or database.\n";
} finally {
    $db->close();
}
