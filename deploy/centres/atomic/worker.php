<?php
use common\services\user\FinancialMaintenanceBootstrap;
use yii\base\{Action,ActionEvent,Module};

// Separate process, real Yii admission hook and PostgreSQL write transaction.
(new FinancialMaintenanceBootstrap())->bootstrap($app);
try {
    $app->trigger(Module::EVENT_BEFORE_ACTION,new ActionEvent(new Action('probe',$app)));
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(),'scheduled writers are temporarily paused')) throw $error;
    echo "refused\n";
    exit;
}
$tx=$db->beginTransaction();
$count=$db->createCommand('UPDATE world_map_cell SET state=state WHERE id=(SELECT min(id) FROM world_map_cell)')->execute();
if ($count!==1) throw new RuntimeException('Unexpected fixture');
if (($argv[2]??'')==='hold') {
    echo "admitted\n";
    fflush(STDOUT);
    stream_set_timeout(STDIN,15);
    if (trim((string)fgets(STDIN))!=='finish') throw new RuntimeException('No release signal');
}
$tx->commit();
echo "committed\n";
