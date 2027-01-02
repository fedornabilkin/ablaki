<?php
use common\modules\world\models\domain\{CultivationClock,CultivationMulch};
foreach (['CultivationMulch','CultivationSchedule','CultivationClock'] as $class) {
    require dirname(__DIR__, 2)."/common/modules/world/models/domain/$class.php";
}
$terms = ['watering_schedule'=>['version'=>2,'waterings'=>2,'interval_seconds'=>90,'mulch_fibre'=>2]];
$row = ['owner_user_id'=>8,'terms_json'=>json_encode($terms),'water_due_at'=>190,'planted_at'=>100,'ready_at'=>300,'event_loss_bps'=>2000];
$project = static fn($cycle,$at) => CultivationClock::project($cycle,['water_window_seconds'=>40,'harvest_window_seconds'=>60],$at);
$offer = static fn($cycle,$at,$owner=8) => CultivationMulch::available($cycle,$project($cycle,$at),$owner);
foreach (['','0','-1','1.5','yes','3','100'] as $value) {
    putenv('WORLD_GARDEN_MULCH_FIBRE='.$value);
    if ($offer($row,190)!==null) throw new RuntimeException('Disabled, invalid or changed policy.');
}
putenv('WORLD_GARDEN_MULCH_FIBRE=2');
if ($offer($row,189)!==2 || $offer($row,229)!==2 || $offer($row,230)!==null || $offer($row,190,9)!==null) throw new RuntimeException('Invalid actor or deadline.');
foreach ([['terms_json'=>'{}'],['water_due_at'=>100],['water_missed'=>1],['water_due_at'=>null]] as $case) {
    if ($offer($case+$row,190)!==null) throw new RuntimeException('Invalid cycle.');
}
if ($project($row,300)['yield_factor_bps']!==4000 || $project(['water_due_at'=>null]+$row,300)['yield_factor_bps']!==8000) throw new RuntimeException('Weather loss must be preserved.');
echo "PASS owner mulch replaces a single watering, keeping deadlines and weather.\n";
