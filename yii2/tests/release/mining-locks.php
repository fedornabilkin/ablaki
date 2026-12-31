<?php
use common\modules\world\support\{CommandRequest, CommandTransaction, JobQueue, Locks};
use yii\db\{Connection, Exception as DbException};

/** A registry-first dispatcher and an owner-first heartbeat share a real FK. */
function checkMiningLocks(Connection $db): void
{
    if ($db->driverName !== 'pgsql') return;
    $worker = Yii::createObject(fixtureDatabase());
    $job = $worker->beginTransaction();
    $api = $db->beginTransaction();
    try {
        $worker->createCommand("SET LOCAL lock_timeout='750ms'")->execute();
        (new Locks($worker))->row('world_registry', ['id' => 1]);
        (new Locks($db))->owners([9004]);
        $id = (new JobQueue($worker))->enqueue('outbox.delivery', 'fixture-registry-fk', [], 9004);
        economyCheck($id > 0, 'job FK must not wait for the heartbeat owner lock');
        try {
            $worker->createCommand('SELECT id FROM "user" WHERE id=9004 FOR UPDATE NOWAIT')->queryOne();
            throw new RuntimeException('Owner update was not serialized.');
        } catch (DbException $e) {
            if (($e->errorInfo[0] ?? '') !== '55P03') throw $e;
        }
        $job->rollBack();
        economyCheck((bool)(new Locks($db))->row('world_registry', ['id' => 1]), 'heartbeat can proceed');
    } finally {
        if ($job->isActive) $job->rollBack();
        $api->rollBack();
        $worker->close();
    }

    // Fail lock acquisition in PostgreSQL itself. Only a fresh top-level transaction can recover.
    $probe = new class(array_diff_key(fixtureDatabase(), ['class' => true])) extends Connection {
        public int $failures = 0;
        public int $attempts = 0;
        public function createCommand($sql = null, $params = [])
        {
            if (str_contains((string)$sql, '"world_registry"') && str_ends_with($sql, ' FOR UPDATE')
                && ++$this->attempts <= $this->failures) {
                parent::createCommand("DO $$ BEGIN RAISE EXCEPTION USING ERRCODE='40P01'; END $$")->execute();
            }
            return parent::createCommand($sql, $params);
        }
    };
    $command = new CommandRequest(9004, 'fixture-pulse-lock', 'world.mining.heartbeat', [], 'fixture', CommandRequest::DIRECT);
    $calls = 0;
    $next = static function () use (&$calls): array { return [++$calls]; };
    $run = static fn() => (new CommandTransaction($probe))->handle($command, $next);
    $probe->failures = 1;
    economyCheck($run() === [1] && $probe->attempts === 2, 'one retry before entering the handler');
    $probe->attempts = 0;
    $probe->failures = 2;
    try {
        $run();
        throw new RuntimeException('Unexpected third attempt.');
    } catch (DbException $e) {
        if (($e->errorInfo[0] ?? '') !== '40P01') throw $e;
    }
    economyCheck($probe->attempts === 2 && !$probe->getTransaction() && $calls === 1, 'no extra execution');
    $probe->close();
}
