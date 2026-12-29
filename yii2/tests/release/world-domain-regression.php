<?php
/** Compatible suites share the expensive initial fixture, not each other's mutations. */
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
$apiConfig = require dirname(__DIR__, 2) . '/api/config/main.php';
// The old purchase and deployment routes must not bypass construction after conversion.
$beforeWorldConversion = static function ($db, $app, $yiiRoot) use ($apiConfig): void {
    try {
        require __DIR__ . '/world-api-application.php';
        require_once __DIR__ . '/world-command-cases.php';
        $site = (int)(new yii\db\Query())->select('id')->from('world_node')->where(['code' => 'fixture-site'])->scalar($db);
        (new WorldCommandCases($db, $site))->run();
    } finally {
        Yii::$app = $app;
    }
};
$deferCampSurveyMigration = true;
require __DIR__ . '/world-economy-runtime.php';
unset($beforeWorldConversion);
$fixture = get_defined_vars();
foreach (['world-event-foundation.php', 'world-craft-refactor.php'] as $suite) {
    $isolation = $db->beginTransaction();
    try {
        (static function (string $suite, array $fixture): void {
            extract($fixture, EXTR_SKIP);
            require __DIR__ . '/' . $suite;
        })($suite, $fixture);
    } finally {
        $isolation->rollBack();
    }
}
echo "World shared domain regression checks passed.\n";
require __DIR__ . '/world-api-cases.php';
