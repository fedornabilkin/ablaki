<?php
use common\modules\world\models\domain\{SurveyLine, CampSurveyGrants};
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

require_once dirname(__DIR__, 2).'/common/modules/world/models/domain/CampSurveyGrants.php';
foreach ([[1,0],[-1,0],[0,1],[0,-1],[0,0],[2,-1],[-1,2],[2,2],[2,-2],[-2,2],[-2,-2]] as [$x,$y]) {
    $indices = CampSurveyGrants::strip($x, $y, SurveyLine::EMPTY);
    $start = CampSurveyGrants::grant(['grid' => SurveyLine::EMPTY], $indices);
    $dx = abs($x) >= abs($y) ? ($x < 0 ? -1 : 1) : 0;
    $dy = $dx ? 0 : ($y < 0 ? -1 : 1);
    if ($start['grid'] !== SurveyLine::entry($dx, $dy)) throw new RuntimeException('Unexpected approach');
    if (CampSurveyGrants::strip(-$x, -$y, $start['grid']) !== $indices) throw new RuntimeException('Changed existing direction');
}
foreach ([[1,0],[-1,0],[0,1],[0,-1]] as [$dx,$dy]) {
    $grid = SurveyLine::entry($dx,$dy);
    $rows = [(1-$dx).':'.(1-$dy) => ['state'=>'open']];
    if (CampSurveyGrants::approach(1,1,[], $rows) !== [$dx,$dy]) throw new RuntimeException('Single open side ignored');
    if (CampSurveyGrants::approach(1,1,['entry'=>$grid],[]) !== [$dx,$dy]) throw new RuntimeException('Lost recorded entry');
    $opposite = SurveyLine::entry(-$dx, -$dy);
    $cell = ['x'=>1,'y'=>1];
    $old = ['grid'=>$opposite, 'transactions'=>[12=>['price'=>'1.2000']]];
    $fix = CampSurveyGrants::forCell($cell, $rows, $old, SurveyLine::EMPTY);
    $merged = CampSurveyGrants::grant($old, $fix);
    if (substr_count($merged['grid'],'2') !== 5 || $merged['transactions'] !== $old['transactions']
        || CampSurveyGrants::grant($merged, $fix) !== $merged ||
        $fix !== CampSurveyGrants::forCell($cell, [], $old + ['entry'=>$grid], SurveyLine::EMPTY)) {
        throw new RuntimeException('Missing side or lost purchase');
    }
    if (!SurveyLine::traversable($grid,-2*$dx,-2*$dy) || SurveyLine::traversable($grid,$dx,$dy)
        || SurveyLine::traversable($grid,3,0)) throw new RuntimeException('Unexplored terrain is impassable');
}
$partial = SurveyLine::EMPTY;
$partial[1] = '2';
$partial[10] = '1';
$record = ['grid' => $partial, 'transactions' => [1 => ['price'=>'3.1000', 'operation_id'=>'purchase']],
    'below' => [12 => ['grid'=>$partial, 'transactions'=>[1=>['operation_id'=>'inside']]]]];
$indices = CampSurveyGrants::strip(1, 0, $partial);
$merged = CampSurveyGrants::grant($record, $indices);
if ($merged['grid'][1] !== '2' || substr_count($merged['grid'], '2') !== 4
    || $merged['transactions'] !== $record['transactions'] || $merged['below'][12]['transactions'] !== $record['below'][12]['transactions']
    || $merged['below'][12]['grid'][1] !== '2' || substr_count($merged['below'][12]['grid'], '1') !== 24
    || CampSurveyGrants::grant($merged, $indices) !== $merged) throw new RuntimeException('Changed paid progress or repeat');

$east = SurveyLine::entry(-1, 0);
$south = SurveyLine::entry(0, -1);
foreach ([[$east, $south], [$south, $east]] as [$local, $other]) {
    $one = CampSurveyGrants::strip(2, 2, $local, $other);
    if (CampSurveyGrants::grant(['grid'=>$local], $one)['grid'] !== $local) throw new RuntimeException('Second strip on a corner');
}
