<?php

use common\modules\world\models\Node;
use common\modules\world\models\domain\{CharacterAutomation, EconomyProfile, EconomyRuntime};
use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection, Query};

function workPost(string $path, string $key, array $body = [], string $token = 'craft-test', int $expected = 200): object
{
    [$status, , $result] = fixtureApiRequest('POST', "v1/world/$path", $token, [], $body, ['Idempotency-Key' => $key]);
    economyCheck($status === $expected, "$path returned $status " . ($result->code ?? ''));
    return $result;
}

function checkSlotRollback(Connection $db, string $table, string $workTable, callable $start): void
{
    $sessions = (new Query())->from($workTable);
    $before = $sessions->count('*', $db);
    fixtureTrigger($db, 'skip_work_slot', 'INSERT', $table, null);
    try {
        $start();
    } catch (RuntimeException $error) {
        if ($error->getMessage() !== 'Work slot write failed.') throw $error;
        economyCheck($sessions->count('*', $db) === $before, "missing $table slot rolls back its work session");
        return;
    } finally {
        dropFixtureTrigger($db, 'skip_work_slot', $table);
    }
    throw new RuntimeException("The server accepted a missing $table slot.");
}

function checkMineCommands(Connection $db, int $id, int $stock): void
{
    $tx = $db->beginTransaction();
    try {
        $revision = EconomyRuntime::current($db);
        $profile = $revision['raw_profile'];
        $profile['automation'] = EconomyProfile::load()['automation'];
        $db->createCommand()->update('world_economy_profile', ['config_json' => json_encode($profile, JSON_THROW_ON_ERROR)],
            ['id' => $revision['id']])->execute();
        $path = "objects/$id/mining";
        $worker = 'fresh-member';
        $settings = ['enabled' => true, 'places' => 1, 'reward_cr' => '2', 'storage_id' => $stock];
        $key = 'fixture-work-settings';
        workPost("$path/settings", $key, $settings, $worker, 403);
        workPost("$path/settings", $key, ['places' => 101] + $settings, 'craft-test', 422);
        $saved = workPost("$path/settings", $key, $settings);
        economyCheck($saved->changed_node_ids === [$id] && $saved->employment->places === 1
            && $saved->employment->storage_id === $stock && $saved->employment->reward_cr === '2.0000', 'owner sets one paid place');
        foreach (['enabled' => false, 'places' => 2, 'reward_cr' => '1', 'storage_id' => $stock + 1] as $field => $value) {
            economyCheck(workPost("$path/settings", $key, [$field => $value] + $settings, 'craft-test', 409)->code === 'REQUEST_KEY_REUSED',
                "settings receipt binds $field");
        }
        $world = (int)Node::requireOne($id)->root_id;
        $hire = ['world_id' => $world, 'user_id' => 9002, 'job_node' => $id];
        $db->createCommand()->insert('world_automation', $hire + ['action_code' => 'mine-stone',
            'hire_id' => CharacterAutomation::log($db, $world, 9002, 'hired', $id)])->execute();
        $reserved = static fn() => Money::parse((string)(new EconomyHierarchy($db))->accounts($id)['budget']['reserved'])->decimal();
        $body = ['action_code' => 'mine-stone', 'output_storage_id' => $stock];
        $start = static fn(int $status = 200) => workPost("$path/start", 'fixture-hired-start', $body, $worker, $status);
        economyCheck($start(409)->code === 'WORKPLACES_FULL' && $reserved() === '0.0000', 'the last retained place blocks another hire without reserving wages');
        $db->createCommand()->delete('world_automation', $hire)->execute();
        checkSlotRollback($db, 'world_mining_worker', 'world_source_work', $start);
        economyCheck($reserved() === '0.0000', 'failed start releases the wage and its key');
        $active = $start();
        economyCheck($active->working && $active->node_id === $id && $active->changed_node_ids === []
            && $active->output_storage_id === $stock && $active->workers === 1 && $reserved() === '2.0000', 'one hire holds one wage');
        foreach (['action_code' => 'mine-iron', 'output_storage_id' => $stock + 1] as $field => $value) {
            economyCheck(workPost("$path/start", 'fixture-hired-start', [$field => $value] + $body, $worker, 409)->code === 'REQUEST_KEY_REUSED',
                "start receipt binds $field");
        }
        economyCheck(workPost("$path/stop", 'fixture-hired-start', $body, $worker, 409)->code === 'REQUEST_KEY_REUSED', 'start is not stop');
        $stop = static fn() => workPost("$path/stop", 'fixture-hired-stop', [], $worker);
        $paused = $stop();
        economyCheck(!$paused->working && $paused->workers === 0 && $paused->work_id === $active->work_id
            && $paused->changed_node_ids === [] && $reserved() === '2.0000', 'stop keeps the accepted batch');
        $revert = $db->beginTransaction();
        try {
            $abandon = static fn() => workPost("$path/stop", 'fixture-abandon-once', ['abandon_work_id'=>$paused->work_id], $worker);
            $cancelled = $abandon();
            economyCheck($cancelled->work_id === null && $reserved() === '0.0000'
                && $abandon()->work_id === null && $reserved() === '0.0000','abandon releases the unpaid reserve once');
            workPost("$path/stop", 'fixture-older-tab-reject', ['abandon_work_id'=>$paused->work_id], $worker, 409);
        } finally { $revert->rollBack(); }
        workPost("$path/settings", 'fixture-new-wage', ['reward_cr' => '1'] + $settings);
        $events = (new Query())->from('game_outbox');
        $count = $events->count('*', $db);
        economyCheck(json_encode($saved) === json_encode(workPost("$path/settings", $key, $settings))
            && json_encode($active) === json_encode($start()) && $events->count('*', $db) === $count
            && !worldRead($path, $worker)->working, 'lost receipts do not restart work or revert the new rate');
        $resume = workPost("$path/start", 'fixture-hired-resume', $body, $worker);
        economyCheck(json_encode($paused) === json_encode($stop()) && worldRead($path, $worker)->working
            && $resume->work_id === $active->work_id && $resume->employment->reward_cr === '1.0000'
            && $resume->employment->accepted_reward_cr === '2.0000' && $reserved() === '2.0000', 'late stop cannot cancel a resumed batch or duplicate its wage');
    } finally {
        $tx->rollBack();
    }
}

function checkBuildCommands(Connection $db, int $id, int $node): void
{
    $tx = $db->beginTransaction();
    try {
        $settings = json_decode(Node::requireOne($node)->settings_json ?: '{}', true);
        $settings['builder_limit_enabled'] = true;
        $db->createCommand()->update('world_node', ['settings_json' => json_encode($settings)], ['id' => $node])->execute();
        $path = "builds/$id";
        $start = static fn(int $status = 200) => workPost("$path/start", 'fixture-builder-start', [], 'craft-test', $status);
        economyCheck($start(409)->code === 'TRAVEL_REQUIRED', 'a builder must reach the repair site');
        $db->createCommand()->insert('world_presence', ['user_id' => 9001, 'node_id' => $node, 'revision' => 1, 'seen_at' => time()])->execute();
        $db->createCommand()->insert('world_automation', ['world_id' => Node::requireOne($node)->root_id, 'user_id' => 9002, 'job_build' => $id])->execute();
        economyCheck($start(409)->code === 'BUILDERS_LIMIT', 'retained helper takes the last builder place');
        $db->createCommand()->delete('world_automation', ['user_id' => 9002, 'job_build' => $id])->execute();
        checkSlotRollback($db, 'world_builder', 'world_build_work', $start);
        $active = $start();
        $work = $active->work;
        $shiftEvents = (new \yii\db\Query())->from('game_outbox')->where(['event_type'=>'world.character.activity','user_id'=>9001]);
        $startedEvents = $shiftEvents->count('*', $db);
        economyCheck($startedEvents > 0 && $start()->work->id === $work->id && $shiftEvents->count('*', $db) === $startedEvents,
            'replaying the same start does not publish a second worker activity');
        economyCheck($active->build->id === $id && $active->changed_node_ids === [$node] && $work->build_id === $id
            && $work->user_id === 9001 && !isset($work->ended_at) && worldRead('builds/active', 'craft-test')->build->id === $id,
            'active project agrees with the builder receipt');
        economyCheck(workPost("$path/stop", 'fixture-builder-start', [], 'craft-test', 409)->code === 'REQUEST_KEY_REUSED'
            && workPost('builds/' . ($id + 1) . '/start', 'fixture-builder-start', [], 'craft-test', 409)->code === 'REQUEST_KEY_REUSED',
            'a builder key belongs to one project and operation');
        $past = time() - 180;
        $db->createCommand()->update('world_build_work', ['started_at' => $past, 'last_seen_at' => $past, 'accounted_at' => $past], ['id' => $work->id])->execute();
        $stop = static fn() => workPost("$path/stop", 'fixture-builder-stop');
        $ended = $stop();
        economyCheck($ended->work->id === $work->id && $ended->work->ended_at !== null && $ended->work->seconds === 60
            && $ended->build->worked_seconds === 75 && $ended->changed_node_ids === [$node], 'one final minute is credited on stop');
        economyCheck(json_encode($active) === json_encode($start()) && worldRead('builds/active', 'craft-test')->build === null,
            'late start does not reopen a stopped session');
        $next = workPost("$path/start", 'fixture-builder-resume');
        $slots = (new Query())->from('world_builder')->where(['user_id' => 9001]);
        $events = (new Query())->from('game_outbox');
        $count = $events->count('*', $db);
        economyCheck($next->work->id !== $work->id && json_encode($ended) === json_encode($stop())
            && $events->count('*', $db) === $count && (int)$slots->select('work_id')->scalar($db) === $next->work->id
            && worldRead('builds/active', 'craft-test')->build->worked_seconds === 75, 'late stop keeps the new session and cannot double credit progress');
    } finally {
        $tx->rollBack();
    }
}
