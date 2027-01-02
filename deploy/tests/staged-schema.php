<?php
// Only the disposable loopback CI cluster. Isolate every run from other test suites.
$yii = dirname(__DIR__,2).'/yii2';
require "$yii/vendor/autoload.php";
require "$yii/vendor/yiisoft/yii2/Yii.php";
require "$yii/tests/release/fixtures/database.php";
require __DIR__.'/../ReleaseSchema.php';
if (getenv('ABL_TEST_DSN') !== FIXTURE_POSTGRES) throw new RuntimeException('Requires CI PostgreSQL.');
Yii::setAlias('@common',"$yii/common");
$app = new yii\console\Application(['id'=>'schema-test','basePath'=>$yii,'components'=>['db'=>fixtureDatabase()]]);
$db = $app->db;
$schema = 'stage_'.bin2hex(random_bytes(6));
$db->createCommand("CREATE SCHEMA $schema")->execute();
$open = static function ($conn) use ($schema) {
    $conn->createCommand("SET search_path TO $schema")->execute();
    $conn->schema->defaultSchema = $schema;
};
function checkStage(bool $ok, string $tag): void
{
    if (!$ok) throw new RuntimeException("Failed: $tag");
    echo "PASS $tag\n";
}
try {
    $open($db);
    $db->pdo->exec('CREATE TABLE migration(version varchar(180) PRIMARY KEY, apply_time integer);
        CREATE TABLE world_presence(user_id int PRIMARY KEY, revision int, walk_arrives_at int, x int);
        INSERT INTO world_presence VALUES (1,7,2000000000,48)');
    // Recreate only the December release archive. Later stages must not enter its pinned 93 prerequisites.
    $release = sys_get_temp_dir() . '/' . $schema;
    $versions = [];
    foreach (['world-migrations'=>'m*.php', 'migrations'=>'m*telegram*.php'] as $dir=>$pattern) {
        mkdir("$release/console/$dir", 0700, true);
        foreach (glob("$yii/console/$dir/$pattern") as $file) {
            if (basename($file) > 'm261231_120000_walk_path.php') continue;
            $dest = "$release/console/$dir/" . basename($file);
            if (!symlink($file, $dest)) throw new RuntimeException('December fixture failed');
            $versions[] = $dest;
        }
    }
    checkStage(count($versions) === 95, 'exact December manifest');
    foreach ($versions as $file) {
        if (!str_starts_with(basename($file),'m261231_')) {
            $db->createCommand()->insert('migration',['version'=>basename($file,'.php')])->execute();
        }
    }
    $run = static fn(bool $apply)=>ReleaseSchema::run($db,$release,$apply);
    $refused = static function (bool $apply) use ($run) {
        try { $run($apply); } catch (RuntimeException $e) { return str_contains($e->getMessage(),'Unexpected release schema'); }
        return false;
    };
    checkStage($refused(false),'backend cannot run before schema');
    $tx = $db->beginTransaction();
    $db->createCommand('CREATE TABLE telegram_campaign(id int)')->execute();
    checkStage($refused(true),'unrecorded partial tables stop the installer');
    $tx->rollBack();
    $cfg = fixtureDatabase(); unset($cfg['class']);
    $old = new yii\db\Connection($cfg);
    $open($old);
    $lock = $old->beginTransaction();
    $old->createCommand('LOCK TABLE world_presence IN ACCESS SHARE MODE')->execute();
    $timed = false;
    try { $run(true); } catch (yii\db\Exception $ex) { $timed = $ex->errorInfo[0] === '55P03'; }
    $old->createCommand('UPDATE world_presence SET revision=8,x=49 WHERE user_id=1')->execute();
    $lock->commit();
    checkStage($timed && (int)$db->createCommand('SELECT count(*) FROM migration')->queryScalar()===94,
        'lock timeout leaves first migration committed and old writer available');
    checkStage(array_values($run(true)) === [false,true], 'resume only missing step');
    $old->createCommand('UPDATE world_presence SET revision=9,x=50 WHERE user_id=1')->execute();
    $path = '{"revision":4,"target":17}';
    $db->createCommand()->insert('world_presence',['user_id'=>2,'revision'=>4,'walk_arrives_at'=>2000000001,
        'walk_path_json'=>$path])->execute();
    checkStage(!array_filter($run(false)) && !array_filter($run(true)), 'no work on verify or second run');
    checkStage((int)$old->createCommand('SELECT count(*) FROM world_presence WHERE user_id=1 AND revision=9
        AND x=50 AND walk_arrives_at=2000000000 AND walk_path_json IS NULL')->queryScalar()===1
        && $db->createCommand('SELECT walk_path_json FROM world_presence WHERE user_id=2')->queryScalar()===$path,
        'active linear walk, new segmented walk and fresh writes preserved');
    $db->createCommand('ALTER TABLE world_presence ALTER COLUMN walk_path_json SET DEFAULT \'{}\'')->execute();
    checkStage($refused(false),'mismatched column stops activation');
} finally {
    foreach ($versions ?? [] as $file) unlink($file);
    if (isset($release)) {
        foreach (['/console/world-migrations','/console/migrations','/console',''] as $suffix) {
            if (is_dir($release.$suffix)) rmdir($release.$suffix);
        }
    }
    if (isset($lock) && $lock->isActive) $lock->rollBack();
    if ($db->transaction) $db->transaction->rollBack();
    $db->createCommand("DROP SCHEMA $schema CASCADE")->execute();
}
