<?php
/** Test data may only live on the disposable loopback database, or SQLite on a developer machine. */
const FIXTURE_POSTGRES = 'pgsql:host=127.0.0.1;port=5432;dbname=ablakin_ci';

function fixtureDatabase(string $local = 'sqlite::memory:'): array
{
    $config = ['class' => \yii\db\Connection::class];
    $dsn = getenv('ABL_TEST_DSN');
    if ($dsn === FIXTURE_POSTGRES) {
        return $config + ['dsn' => $dsn, 'username' => 'ablakin_ci', 'password' => 'ci-only-password', 'charset' => 'utf8'];
    }
    if ($dsn || getenv('GITHUB_ACTIONS') || !str_starts_with($local, 'sqlite:')) {
        throw new RuntimeException('An isolated loopback PostgreSQL test database is required.');
    }
    return $config + ['dsn' => $local];
}

/** Inject a failure (or ignore the row) at the same write in both fixture engines. */
function fixtureTrigger($db, string $name, string $event, string $table, ?string $message, string $when = ''): void
{
    $table = $db->quoteTableName($table);
    $condition = $when === '' ? '' : " WHEN ($when)";
    if ($db->driverName === 'pgsql') {
        $body = $message === null ? 'RETURN NULL' : 'RAISE EXCEPTION ' . $db->quoteValue($message);
        $db->pdo->exec("CREATE OR REPLACE FUNCTION $name() RETURNS trigger LANGUAGE plpgsql AS \$trigger\$ BEGIN $body; END \$trigger\$");
        $db->pdo->exec("CREATE TRIGGER $name BEFORE $event ON $table FOR EACH ROW$condition EXECUTE PROCEDURE $name()");
    } else {
        $action = $message === null ? 'IGNORE' : 'ABORT,' . $db->quoteValue($message);
        $db->pdo->exec("CREATE TRIGGER $name BEFORE $event ON $table$condition BEGIN SELECT RAISE($action); END");
    }
}

function dropFixtureTrigger($db, string $name, string $table): void
{
    $on = $db->driverName === 'pgsql' ? ' ON ' . $db->quoteTableName($table) : '';
    $db->pdo->exec("DROP TRIGGER $name$on");
}
