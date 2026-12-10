<?php
require_once __DIR__ . '/fixtures/database.php';
use api\filters\Auth;
use yii\base\ActionEvent;
use yii\web\HttpException;
use yii\web\IdentityInterface;

final class ApiContractIdentity implements IdentityInterface
{
    public static function findIdentity($id) { return null; }
    public static function findIdentityByAccessToken($token, $type = null) {
        return $token === 'fixture-member' ? new self() : null;
    }
    public function getId() { return 1; }
    public function getAuthKey() { return ''; }
    public function validateAuthKey($key) { return false; }
}

function contractCheck(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function sampleApiPath(string $pattern): string
{
    $values = ['id' => '1', 'login' => 'Donor', 'key' => 'fixture-key', 'path' => 'fixture-path'];
    return preg_replace_callback('/<(\w+):[^>]+>/', static function ($match) use ($values) {
        return $values[$match[1]] ?? throw new RuntimeException('Missing path fixture: ' . $match[1]);
    }, $pattern);
}

/** Test the configured action filter independently of wallet, ownership and world admission rules. */
function checkBearerFilter($controller, $action, string $mode): void
{
    $app = Yii::$app;
    $filter = $controller->getBehavior(Auth::class);
    foreach ([null, 'invalid-fixture', 'fixture-member'] as $token) {
        $app->user->setIdentity(null);
        $app->request->headers->remove('Authorization');
        if ($token !== null) $app->request->headers->set('Authorization', 'Bearer ' . $token);
        $status = 200;
        try {
            if ($filter) $filter->beforeFilter(new ActionEvent($action));
        } catch (HttpException $error) {
            $status = $error->statusCode;
        }
        $reject = $mode === 'bearer' && $token !== 'fixture-member';
        contractCheck($status === ($reject ? 401 : 200), 'Bearer access: ' . $action->uniqueId);
        $member = $token === 'fixture-member' && in_array($mode, ['bearer', 'optional'], true);
        contractCheck(($app->user->id === 1) === $member, 'Bearer identity: ' . $action->uniqueId);
    }
}

function checkApiOperations($app, array $rows): void
{
    require_once __DIR__ . '/api-dispatch.php';
    $app->set('user', ['class' => yii\web\User::class, 'identityClass' => ApiContractIdentity::class, 'enableSession' => false]);
    $app->set('response', ['class' => FixtureJsonResponse::class]);
    $app->set('db', fixtureDatabase());
    $app->setRuntimePath(sys_get_temp_dir() . '/ablakin-api-contracts-' . bin2hex(random_bytes(6)));
    $app->request->setHostInfo('http://fixture.invalid');
    $app->db->createCommand('CREATE TABLE {{user}} (id ' . $app->db->getQueryBuilder()->getColumnType('pk') . ')')->execute();

    $inventory = [];
    foreach ($rows as $row) {
        $inventory[implode(',', $row['methods']) . ' ' . $row['pattern']] = $row['route'];
    }
    $byPath = [];
    $controllerVerbs = [];
    $access = [];
    $denials = 0;
    $knownRejections = ['GET v1/orel/remove', 'GET v1/saper/remove'];
    foreach (file(__DIR__ . '/fixtures/api-operations.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line[0] === '#') continue;
        [$declared, $pattern, $target, $verbs, $mode] = explode("\t", $line);
        $key = "$declared $pattern";
        contractCheck(($inventory[$key] ?? null) === $target, "Missing or reassigned route: $key");
        unset($inventory[$key]);
        [$controller, $id] = $app->createController($target);
        $action = $controller->createAction($id);
        $filter = $controller->getBehavior('verbFilter');
        $actualVerbs = $filter->actions[$id] ?? $filter->actions['*'] ?? [];
        contractCheck((implode(',', $actualVerbs) ?: '*') === $verbs, "Changed action verbs: $target");
        $path = sampleApiPath($pattern);
        $methods = $declared === '*' && $verbs !== '*' ? $verbs : $declared;
        if ($methods === '*' && $id === 'options') $methods = 'OPTIONS';
        if ($declared === '*' && $verbs !== '*' && $id !== 'options') $controllerVerbs[$path] = $target;
        foreach (explode(',', $methods) as $method) {
            $byPath[$path][$method] = $target;
            if ($method === 'OPTIONS') {
                [$status, , $body] = fixtureApiRequest('OPTIONS', $path, $mode === 'bearer' ? 'fixture-member' : null);
                $expected = $action instanceof yii\rest\OptionsAction ? 200 : 204;
                contractCheck($status === $expected && $body === null, "Invalid OPTIONS response: $path ($status)");
                if ($action instanceof yii\rest\OptionsAction) {
                    contractCheck(in_array('OPTIONS', explode(', ', $app->response->headers->get('Allow', '')), true),
                        "OPTIONS missing from Allow: $path");
                }
            }
            if ($mode === 'bearer' && $method !== '*') {
                $expected = in_array("$method $path", $knownRejections, true) ? 405 : 401;
                foreach ([null, 'invalid-fixture'] as $token) {
                    [$status, , $body] = fixtureApiRequest($method, $path, $token);
                    contractCheck($status === $expected, "$method $path: expected $expected, got $status");
                    contractCheck(is_object($body) && is_string($body->message ?? null), "Missing rejection message: $key");
                    $denials++;
                }
            }
        }
        if ($mode !== 'telegram' && !isset($access[$target])) {
            checkBearerFilter($controller, $action, $mode);
            $access[$target] = true;
        }
    }
    contractCheck(!$inventory, 'Routes without contract: ' . implode(', ', array_keys($inventory)));
    $matrix = 0;
    foreach ($byPath as $path => $methods) {
        foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $verb) {
            $_SERVER['REQUEST_METHOD'] = $verb;
            $app->request->setPathInfo($path);
            $parsed = $app->urlManager->parseRequest($app->request);
            $target = $parsed === false ? null : $parsed[0];
            $expected = $methods[$verb] ?? $methods['*'] ?? null;
            if ($expected !== null) {
                contractCheck($target === $expected, "Wrong action: $verb $path");
            } elseif (isset($controllerVerbs[$path])) {
                contractCheck($target === $controllerVerbs[$path], "Wrong verb filter route: $verb $path");
                [$status] = fixtureApiRequest($verb, $path, null);
                contractCheck($status === 405, "$verb $path must be rejected by the controller, got $status");
            } elseif ($target !== null) {
                contractCheck(str_ends_with($target, '/options'), "Unexpected method: $verb $path -> $target");
                [$status] = fixtureApiRequest($verb, $path, 'fixture-member');
                $fallbackStatus = $verb === 'OPTIONS' && $target === 'world/api-node/options' ? 204 : 405;
                contractCheck($status === $fallbackStatus, "Unexpected fallback: $verb $path -> $status");
            } else {
                [$status] = fixtureApiRequest($verb, $path, null);
                contractCheck($status === 404, "$verb $path must return 404, got $status");
            }
            $matrix++;
        }
    }
    echo "$matrix method/path cases, $denials authenticated-route denial cases, " . count($access) . " action access policies passed.\n";
}
