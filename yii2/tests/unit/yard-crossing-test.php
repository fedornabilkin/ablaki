<?php
use common\modules\world\models\domain\{SurveyLine,WorldWalk,YardCrossing};

foreach (['SurveyLine','WorldWalk','YardCrossing'] as $name) {
    require_once dirname(__DIR__,2)."/common/modules/world/models/domain/$name.php";
}
foreach ([[1,0],[-1,0],[0,1],[0,-1]] as [$x,$y]) {
    $grid = SurveyLine::entry($x,$y);
    foreach (['0'=>false,'1'=>true,'2'=>true] as $state=>$allowed) {
        $grid[SurveyLine::index(-$x,-$y)] = (string)$state;
        if (YardCrossing::clear($grid, -2*$x, -2*$y, 4000*$x, 4000*$y) !== $allowed ||
            YardCrossing::clear($grid, 0, 0, -4000*$x, -4000*$y) !== $allowed ||
            YardCrossing::clear($grid, -2*$x, -2*$y, 1400*$x, 1400*$y) !== $allowed) {
            throw new RuntimeException('Each side and an interpolated turnaround require a surveyed strip');
        }
    }
    if (YardCrossing::clear($grid,0,0,2000*$x,2000*$y)) throw new RuntimeException('Unknown destination');
}
$diagonal = SurveyLine::EMPTY;
$diagonal[12] = $diagonal[18] = '2';
if (YardCrossing::clear($diagonal,0,0,2000,2000)) throw new RuntimeException('Corners alone do not connect cells');
$diagonal[13] = '1';
if (!YardCrossing::clear($diagonal,0,0,2000,2000) || YardCrossing::clear($diagonal,0,0,1999,2000)) {
    throw new RuntimeException('A diagonal corner cannot legitimize a segment inside an unknown cell');
}
foreach (range(-2,2) as $x) foreach (range(-2,2) as $y) {
    foreach (range(-2,2) as $u) foreach (range(-2,2) as $v) {
        $dx = ($u-$x)*WorldWalk::YARD_STEP_MM;
        $dy = ($v-$y)*WorldWalk::YARD_STEP_MM;
        if (!YardCrossing::clear(SurveyLine::KNOWN,$x,$y,$dx,$dy)) throw new RuntimeException('Full yard');
        for ($i=0; $i<25; ++$i) {
            $grid = SurveyLine::KNOWN;
            $grid[$i] = '0';
            if (YardCrossing::clear($grid,$x,$y,$dx,$dy) !== YardCrossing::clear($grid,$u,$v,-$dx,-$dy)) {
                throw new RuntimeException('A missing cell must block both directions equally');
            }
        }
    }
}
echo "Yard crossing checks passed.\n";
