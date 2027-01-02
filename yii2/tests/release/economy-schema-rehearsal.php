<?php

declare(strict_types=1);

use yii\db\Connection;

define('YII_ENABLE_ERROR_HANDLER', false);
$yii = dirname(__DIR__, 2);
require __DIR__ . '/fixtures/database.php';
require $yii . '/vendor/autoload.php';
require $yii . '/vendor/yiisoft/yii2/Yii.php';
require dirname(__DIR__, 3) . '/deploy/economy/EconomySchemaStep.php';
if (getenv('ABL_TEST_DSN') !== FIXTURE_POSTGRES || PHP_SAPI !== 'cli') {
    throw new RuntimeException('Use the isolated PG16 release fixture only');
}
Yii::setAlias('@common', $yii . '/common');
$app = new yii\console\Application([
    'id' => 'schema-rehearsal', 'basePath' => $yii,
    'components' => ['db' => fixtureDatabase()],
]);
$db = $app->db;
$observer = Yii::createObject(fixtureDatabase());
$schema = 'economy_ci_' . bin2hex(random_bytes(8));
function verifyStep(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}
function expectStop(EconomySchemaStep $runner, int $stage, string $message): void
{
    try {
        $runner->run($stage);
    } catch (RuntimeException $e) {
        if ($e->getMessage() === $message) {
            return;
        }
        throw $e;
    }
    throw new RuntimeException('Expected rejection for ' . $message);
}
function committedState(Connection $observer): array
{
    return [
        $observer->createCommand("SELECT oid,relname,relkind FROM pg_class
            WHERE relnamespace=current_schema()::regnamespace ORDER BY oid")->queryAll(),
        $observer->createCommand('SELECT version,apply_time,xmin FROM migration ORDER BY version')->queryAll(),
    ];
}
function externalReport(Connection $observer, int $expected): void
{
    $report = file_get_contents(dirname(__DIR__, 3) . '/docs/reports/2027-01-02-economy-schema.sql');
    $rows = [];
    verifyStep(!$observer->pdo->inTransaction(), 'External preflight must be standalone');
    foreach (explode(';', trim($report, ";\n")) as $sql) {
        $stmt = $observer->pdo->query($sql);
        if ($stmt->columnCount()) {
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    verifyStep(!$observer->pdo->inTransaction() && count($rows) === 9, 'Incomplete external report');
    foreach ($rows as $offset => $row) {
        verifyStep($row['result'] === ($offset < $expected ? 'applied' : 'pending')
            && $row['catalog_only'] === ($expected === 9 ? 'schema_verified' : 'check_next_step'), 'Unexpected state');
    }
}
foreach ([$db, $observer] as $connection) {
    verifyStep($connection->createCommand("SELECT current_database()='ablakin_ci'
        AND current_setting('server_version_num')::int / 10000 = 16")->queryScalar() === true, 'Wrong fixture');
}
$runner = new EconomySchemaStep($db, static fn(Connection $conn) =>
    $conn->dsn === FIXTURE_POSTGRES && preg_match('/^economy_ci_[0-9a-f]{16}$/D',
        $conn->createCommand('SELECT current_schema()')->queryScalar()) === 1);
$db->createCommand("CREATE SCHEMA $schema")->execute();
try {
    foreach ([$db, $observer] as $connection) {
        $connection->createCommand("SET search_path TO $schema")->execute();
        $connection->schema->defaultSchema = $schema;
    }
    $db->createCommand('CREATE TABLE migration(version varchar(180) PRIMARY KEY, apply_time integer)')->execute();
    verifyStep($runner->inspect() === 0, 'Initial catalog');
    externalReport($observer, 0);
    expectStop($runner, 2, 'Unexpected stage');
    $lease = $observer->beginTransaction();
    $observer->createCommand('SELECT pg_advisory_xact_lock(7260927,120402)')->execute();
    expectStop($runner, 1, 'Migrator busy');
    $lease->rollBack();
    $lease = $observer->beginTransaction();
    $observer->createCommand('LOCK TABLE migration IN SHARE MODE')->execute();
    try {
        $runner->run(1);
        throw new RuntimeException('Missing ledger lock timeout');
    } catch (yii\db\Exception $e) {
        verifyStep($e->errorInfo[0] === '55P03' && !$db->getTransaction(), 'Wrong failure or open transaction');
    } finally {
        $lease->rollBack();
    }
    externalReport($observer, 0);
    echo "PASS wrong stage, busy release lock and 55P03 stopped\n";
    foreach (range(1, 9) as $stage) {
        if ($stage === 4) {
            // Corrupt a NEW table after insertion of the ledger row, before the in-transaction SELECT.
            $db->createCommand(<<<'SQL'
                CREATE FUNCTION distort() RETURNS trigger LANGUAGE plpgsql AS $$
                BEGIN
                    ALTER TABLE world_pantry_input ADD COLUMN unexpected integer;
                    RETURN NEW;
                END $$
                SQL)->execute();
            $db->createCommand('CREATE TRIGGER test_fault AFTER INSERT ON migration
                FOR EACH ROW EXECUTE FUNCTION distort()')->execute();
            $before = committedState($observer);
            expectStop($runner, 4, 'Catalog mismatch');
            verifyStep(!$db->getTransaction() && committedState($observer) === $before, 'Partial schema or ledger leaked');
            externalReport($observer, 3);
            $db->createCommand('DROP TRIGGER test_fault ON migration')->execute();
            echo "PASS fault after ledger insert rolled back all three tables and version. Stages 1-3 unchanged\n";
        }
        verifyStep($runner->run($stage), 'Missing commit');
        $after = committedState($observer);
        verifyStep(count($after[1]) === $stage, 'Version not visible after commit');
        externalReport($observer, $stage);
        verifyStep(!$runner->run($stage) && $after === committedState($observer), 'Replay changed state');
        echo "PASS $stage commit, external catalog and replay\n";
    }
    expectStop($runner, 8, 'Unexpected stage');
    externalReport($observer, 9);
    echo "PASS independent schema_verified 9/9\n";
} finally {
    $observer->close();
    $db->close();
    $db->createCommand("DROP SCHEMA $schema CASCADE")->execute();
}
