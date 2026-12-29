<?php
use common\modules\world\models\domain\TestCampSurveyUpdate;

// Disposable PG16 fixture only. Simulate an unintentional write during history recording.
(static function ($db): void {
    $db->createCommand('CREATE TEMP TABLE migration (version text PRIMARY KEY, apply_time integer)')->execute();
    $db->createCommand(<<<'SQL'
CREATE FUNCTION pg_temp.simulate_cell_change() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE world_map_cell SET price=price+1 WHERE id=(SELECT min(id) FROM world_map_cell);
    RETURN NEW;
END $$;
SQL)->execute();
    $db->createCommand('CREATE TRIGGER change_cell BEFORE INSERT ON migration FOR EACH ROW EXECUTE FUNCTION pg_temp.simulate_cell_change()')->execute();
    $update = new TestCampSurveyUpdate($db);
    $prior = $db->createCommand('SELECT * FROM world_map_cell ORDER BY id')->queryAll();
    if (!$prior) throw new RuntimeException('Expected populated maps before survey upgrade.');
    try {
        $update->run([TestCampSurveyUpdate::VERSION]);
        throw new RuntimeException('Accepted a changed cell.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'Stored cells changed')) throw $error;
    }
    if ($prior !== $db->createCommand('SELECT * FROM world_map_cell ORDER BY id')->queryAll()
        || $db->createCommand('SELECT count(*) FROM migration')->queryScalar()) {
        throw new RuntimeException('Failed upgrade changed a stored cell, schema or history.');
    }
    $db->createCommand('DROP TRIGGER change_cell ON migration')->execute();
    $report = $update->run([TestCampSurveyUpdate::VERSION]);
    $retry = $update->run([]);
    if (!$report['applied'] || $retry['applied'] || $report['before'] !== $retry['after']
        || $report['before']['total'] !== count($prior) || $report['camp_cells_checked'] !==
            $report['after']['camp_open'] + $report['after']['camp_discovered']
        || (int)$db->createCommand('SELECT count(*) FROM migration')->queryScalar() !== 1) {
        throw new RuntimeException('Survey upgrade or retry lost cells.');
    }
    $db->createCommand('DROP TABLE pg_temp.migration')->execute();
    echo "Camp migration rollback, preservation and retry passed.\n";
})($db);
