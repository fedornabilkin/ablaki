<?php
use common\modules\world\models\domain\SurveyLine;
require_once dirname(__DIR__, 2).'/common/modules/world/models/domain/SurveyLine.php';

foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
    $grid = SurveyLine::entry($dx, $dy);
    if (strlen($grid)!==25 || substr_count($grid, '2')!==3) throw new RuntimeException('Exactly three purchases');
    foreach ([-2, -1, 0] as $i) {
        if ($grid[12+$i*($dx+5*$dy)]!=='2') throw new RuntimeException('Entry must face the shared edge');
    }
    $origin = ['x' => 0, 'y' => 0, 'state' => 'open'];
    $start = SurveyLine::approach([$origin], $dx, $dy);
    if ($start['entry']!==$grid) throw new RuntimeException('First step from camp centre');
    $from = ['x' => $dx, 'y' => $dy, 'state' => 'open', 'grid' => $grid];
    $check = static fn ($f) => SurveyLine::approach([$f], 2*$dx, 2*$dy);
    if (!isset($check($from)['reason'])) throw new RuntimeException('Three is not five');
    $from['grid'][0]='1'; $from['grid'][24]='1';
    if (!isset($check($from)['reason'])) throw new RuntimeException('Scattered cells must not count');
    $from['grid'][12+($dx+5*$dy)]='1';
    $from['grid'][12+2*($dx+5*$dy)]='1';
    if ($check($from)['entry']!==$grid) throw new RuntimeException('Two extra discoveries suffice');
    if (!isset(SurveyLine::approach([$from], $dx+$dy, $dy-$dx)['reason'])) throw new RuntimeException('Wrong axis');
    $from['grid'][12]='0';
    if (!isset($check($from)['reason'])) throw new RuntimeException('Missing centre');
}
if (!isset(SurveyLine::approach([$origin], 1, 1)['reason'])) throw new RuntimeException('No diagonal jump');
$north = ['x' => 1, 'y' => 0, 'state' => 'open', 'grid' => SurveyLine::KNOWN];
$west = ['x' => 0, 'y' => 1, 'state' => 'open', 'grid' => SurveyLine::KNOWN];
if (SurveyLine::approach([$north, $west], 1, 1) !== SurveyLine::approach([$west, $north], 1, 1)) {
    throw new RuntimeException('Same side regardless of database order');
}
$north['state'] = 'discovered';
if (!isset(SurveyLine::approach([$north], 2, 0)['reason'])) throw new RuntimeException('Previous plot still needs ownership');
