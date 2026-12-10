<?php
// Enumerate real URL rules. The default CLI run also exercises their contracts on a disposable database.
defined('YII_ENABLE_ERROR_HANDLER') || define('YII_ENABLE_ERROR_HANDLER', false);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
Yii::setAlias('@common', dirname(__DIR__, 2) . '/common');
Yii::setAlias('@api', dirname(__DIR__, 2) . '/api');
$api = require dirname(__DIR__, 2) . '/api/config/main.php';
$app = new yii\web\Application([
    'id' => 'api-route-catalog', 'basePath' => dirname(__DIR__, 2), 'controllerNamespace' => 'api\\controllers',
    'bootstrap' => ['v1', 'exchange', 'games', 'forum', 'world'],
    'modules' => [
        'v1' => ['class' => api\modules\v1\Module::class],
        'exchange' => ['class' => common\modules\exchange\Module::class],
        'games' => ['class' => common\modules\games\Module::class],
        'forum' => ['class' => common\modules\forum\Module::class],
        'world' => ['class' => common\modules\world\Module::class],
    ],
    'components' => [
        'request' => ['cookieValidationKey' => 'route-test', 'scriptFile' => __FILE__, 'scriptUrl' => '/index.php'],
        'urlManager' => $api['components']['urlManager'],
        'cache' => ['class' => yii\caching\ArrayCache::class],
    ],
]);
function routeLeaves($rules): array {
    $leaves = [];
    foreach ($rules as $rule) {
        if (is_array($rule)) { $leaves = array_merge($leaves, routeLeaves($rule)); continue; }
        if ($rule instanceof yii\web\CompositeUrlRule) {
            $property = new ReflectionProperty(yii\web\CompositeUrlRule::class, 'rules');
            $property->setAccessible(true);
            $leaves = array_merge($leaves, routeLeaves($property->getValue($rule)));
        } else { $leaves[] = $rule; }
    }
    return $leaves;
}
function apiVariants(string $name, string $route): array {
    if (preg_match('~<(\w+):([a-z-]+(?:\|[a-z-]+)+)>~', $name, $match)) {
        $variants = [];
        foreach (explode('|', $match[2]) as $value) {
            $variants = array_merge($variants, apiVariants(str_replace($match[0], $value, $name),
                str_replace('<' . $match[1] . '>', $value, $route)));
        }
        return $variants;
    }
    return [[$name, $route]];
}

$rows = []; $missing = []; $duplicates = []; $seen = [];
foreach (routeLeaves($app->urlManager->rules) as $rule) {
    // These two rules serve server-rendered craft pages.
    if (str_starts_with($rule->route, 'world/craft/<controller>')) continue;
    foreach (apiVariants($rule->name, $rule->route) as [$pattern, $route]) {
        $resolved = $app->createController($route);
        $action = $resolved ? $resolved[0]->createAction($resolved[1]) : null;
        $row = ['methods' => $rule->verb ?: ['*'], 'pattern' => $pattern, 'route' => $route,
            'handler' => $action ? get_class($action->controller) . '::' . ($action instanceof yii\base\InlineAction ? $action->actionMethod : get_class($action)) : null];
        $rows[] = $row;
        if (!$action) $missing[] = $row;
        foreach ($row['methods'] as $method) {
            $key = $method . ' ' . $pattern;
            if (isset($seen[$key])) $duplicates[] = [$seen[$key], $row];
            $seen[$key] = $row;
        }
    }
}
$result = ['routes' => $rows, 'missing_actions' => $missing, 'duplicate_patterns' => $duplicates];
if (in_array('--json', $argv, true)) echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), PHP_EOL;
else {
    echo count($rows) . ' route rules; ' . count($missing) . ' missing actions; ' . count($duplicates) . " duplicate patterns\n";
    foreach ($missing as $row) echo 'MISSING ' . implode(',', $row['methods']) . ' ' . $row['pattern'] . ' -> ' . $row['route'] . PHP_EOL;
    foreach ($duplicates as $pair) echo 'DUPLICATE ' . $pair[1]['pattern'] . ' -> ' . $pair[1]['route'] . PHP_EOL;
}
if (!$missing && !$duplicates && !in_array('--json', $argv, true)) {
    require __DIR__ . '/api-operation-contracts.php';
    checkApiOperations($app, $rows);
}
exit($missing || $duplicates ? 1 : 0);
