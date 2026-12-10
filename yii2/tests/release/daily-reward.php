<?php
require_once __DIR__ . '/fixtures/database.php';

// Standalone regression checks using a disposable test database, never application .env.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
Yii::setAlias('@common', dirname(__DIR__, 2) . '/common');

use common\services\user\DailyRewardService;
use common\services\user\PresenceService;
use yii\db\Connection;

function connection(string $file): Connection
{
    $db = \Yii::createObject(fixtureDatabase('sqlite:' . $file));
    $db->open();
    if ($db->driverName === 'sqlite') $db->createCommand('PRAGMA busy_timeout = 15000')->execute();
    return $db;
}

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo 'PASS ' . $message . PHP_EOL;
}

if (($argv[1] ?? '') === 'worker') {
    while (microtime(true) < (float)$argv[3]) usleep(1000);
    $service = new DailyRewardService(connection($argv[2]));
    echo $service->claimCredit(2, 1) ? 'granted' : 'already';
    exit;
}

$file = tempnam(sys_get_temp_dir(), 'ablakin-rewards-');
$processes = [];
try {
    $db = connection($file);
    $primaryKey = $db->getQueryBuilder()->getColumnType('pk');
    $db->createCommand('CREATE TABLE persone (id ' . $primaryKey . ', user_id INTEGER UNIQUE,
        credit NUMERIC NOT NULL, balance NUMERIC NOT NULL, rating NUMERIC NOT NULL)')->execute();
    $db->createCommand('CREATE TABLE history_balance (id ' . $primaryKey . ', user_id INTEGER,
        credit NUMERIC, balance NUMERIC, credit_up NUMERIC, balance_up NUMERIC,
        type TEXT, comment TEXT, created_at INTEGER)')->execute();
    $db->createCommand('CREATE TABLE history_rating (id ' . $primaryKey . ', user_id INTEGER,
        rating NUMERIC, rating_up NUMERIC, type TEXT, comment TEXT, created_at INTEGER)')->execute();
    $db->createCommand("INSERT INTO persone VALUES (1, 1, 10, 5, 2), (2, 2, 10, 5, 2), (3, 3, 10, 5, 2)")->execute();
    $service = new DailyRewardService($db);

    check($service->claimCredit(1, 1), 'first bonus is granted');
    check(!$service->claimCredit(1, 1), 'repeated bonus is rejected');
    check((float)$db->createCommand('SELECT credit FROM persone WHERE id=1')->queryScalar() === 11.0,
        'bonus changes credit only once');
    check($service->claimRating(1, 0.01) && !$service->claimRating(1, 0.01), 'rating is independently granted once');
    check(abs((float)$db->createCommand('SELECT rating FROM persone WHERE id=1')->queryScalar() - 2.01) < 0.000001,
        'rating changes by the configured amount');
    check((float)$db->createCommand('SELECT credit FROM history_balance WHERE user_id=1')->queryScalar() === 11.0,
        'bonus history stores the resulting balance');
    $ratingHistory = $db->createCommand('SELECT rating, rating_up FROM history_rating WHERE user_id=1')->queryOne();
    check(abs((float)$ratingHistory['rating'] - 2.01) < .000001 && abs((float)$ratingHistory['rating_up'] - .01) < .000001,
        'daily rating history stores the resulting rating and exact increment');
    $moscowMidnight = (new DateTimeImmutable('2026-09-22 00:00:00', new DateTimeZone('Europe/Moscow')))->getTimestamp();
    check(PresenceService::dayBounds($moscowMidnight) === [$moscowMidnight, $moscowMidnight + 86400]
        && PresenceService::dayBounds($moscowMidnight - 1) === [$moscowMidnight - 86400, $moscowMidnight], 'reward day switches at Moscow midnight');
    check($service->available(1)['items'] === [] && $service->available(1)['refresh_at'] === PresenceService::dayBounds()[1],
        'availability uses the same calendar boundaries as claims');

    $db->createCommand("INSERT INTO history_balance (user_id, type, created_at) VALUES (3, 'everyday', :today)",
        [':today' => time()])->execute();
    check(!$service->claimCredit(3, 1), 'existing history from the old controller prevents another bonus');

    $db->createCommand("UPDATE history_balance SET created_at=:yesterday WHERE user_id=1",
        [':yesterday' => PresenceService::dayBounds()[0] - 1])->execute();
    check($service->claimCredit(1, 1), 'previous day does not block the next reward');

    $db->createCommand("DELETE FROM history_balance WHERE user_id=3")->execute();
    fixtureTrigger($db, 'fail_history', 'INSERT', 'history_balance', 'injected history failure', 'NEW.user_id = 3');
    try { $service->claimCredit(3, 1); throw new RuntimeException('Expected history failure'); }
    catch (\yii\db\Exception $expected) { /* The failure must escape the transaction. */ }
    check((float)$db->createCommand('SELECT credit FROM persone WHERE id=3')->queryScalar() === 10.0,
        'history failure leaves credit unchanged');
    dropFixtureTrigger($db, 'fail_history', 'history_balance');

    fixtureTrigger($db, 'fail_credit', 'UPDATE OF credit', 'persone', 'injected credit failure', 'NEW.user_id = 3 AND NEW.credit > OLD.credit');
    try { $service->claimCredit(3, 1); throw new RuntimeException('Expected credit failure'); }
    catch (\yii\db\Exception $expected) { /* History must be rolled back as well. */ }
    check((int)$db->createCommand('SELECT COUNT(*) FROM history_balance WHERE user_id=3')->queryScalar() === 0,
        'credit failure rolls back the inserted history');
    dropFixtureTrigger($db, 'fail_credit', 'persone');
    check($service->claimCredit(3, 1), 'failed operation can be retried successfully');
    fixtureTrigger($db, 'fail_rating', 'UPDATE OF rating', 'persone', 'injected rating failure', 'NEW.user_id = 3');
    try { $service->claimRating(3, .01); throw new RuntimeException('Expected rating failure'); }
    catch (\yii\db\Exception $expected) {}
    check((int)$db->createCommand('SELECT COUNT(*) FROM history_rating WHERE user_id=3')->queryScalar() === 0
        && (float)$db->createCommand('SELECT rating FROM persone WHERE id=3')->queryScalar() === 2.0, 'rating failure rolls back its history');
    dropFixtureTrigger($db, 'fail_rating', 'persone');

    $start = microtime(true) + 1;
    for ($i = 0; $i < 8; $i++) {
        $command = [PHP_BINARY, '-c', php_ini_loaded_file(), __FILE__, 'worker', $file, (string)$start];
        $pipes = [];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, null, ['bypass_shell' => PHP_OS_FAMILY === 'Windows']);
        if (!is_resource($process)) throw new RuntimeException('Cannot start test worker.');
        fclose($pipes[0]);
        $processes[] = [$process, $pipes];
    }
    $granted = 0;
    foreach ($processes as [$process, $pipes]) {
        $output = trim(stream_get_contents($pipes[1]));
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) throw new RuntimeException('Worker failed: ' . $output . $error);
        if ($output === 'granted') $granted++;
        elseif ($output !== 'already') throw new RuntimeException('Unexpected worker result: ' . $output);
    }
    $processes = [];
    check($granted === 1, 'eight concurrent requests grant exactly one bonus');
    check((int)$db->createCommand('SELECT COUNT(*) FROM history_balance WHERE user_id=2')->queryScalar() === 1,
        'concurrent requests create exactly one history row');
    check((float)$db->createCommand('SELECT credit FROM persone WHERE id=2')->queryScalar() === 11.0,
        'concurrent requests change credit exactly once');
    echo "Daily reward and concurrent claim checks passed.\n";
} finally {
    foreach ($processes as [$process, $pipes]) {
        if (is_resource($process)) { proc_terminate($process); proc_close($process); }
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
    }
    if (isset($db)) $db->close();
    if (is_file($file)) unlink($file);
}
