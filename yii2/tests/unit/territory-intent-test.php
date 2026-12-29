<?php
use common\modules\world\models\domain\{SurveyLine, TerritoryIntent};

$folder=dirname(__DIR__,2).'/common/modules/world/models/domain/';
foreach (['SurveyLine','MapExploration','TerritoryIntent'] as $name) require $folder.$name.'.php';
$origin = ['x'=>0,'y'=>0];
$east = ['x'=>1,'y'=>0];
$camp = ['0:0'=>'open'];
if (TerritoryIntent::next($camp, [], [], [], 2, false)['action'] !== 'explore') throw new RuntimeException('Explore first');
$grid = SurveyLine::entry(1,0);
$camp['1:0']='discovered';
for ($k=0;$k<22;$k++) {
    $step = TerritoryIntent::next($camp, ['1:0'=>$grid], [], [], 2, false);
    if ($step['action'] !== 'explore' || $step['path'] !== [$east]) throw new RuntimeException('One nested discovery');
    $i=SurveyLine::index(...array_values($step['point']));
    if ($grid[$i]!=='0') throw new RuntimeException('Repeat');
    $grid[$i]='1';
}
if (TerritoryIntent::next($camp,['1:0'=>$grid],[],[],2,false)['action']!=='buy') throw new RuntimeException('Buy after survey');
$camp['1:0']='open';
if (TerritoryIntent::next($camp,['1:0'=>SurveyLine::OWNED],[],[],2,false)['action']!=='place') throw new RuntimeException('One placement');
if (TerritoryIntent::next($camp,['1:0'=>SurveyLine::OWNED],[],[],2,true)['action']==='place') throw new RuntimeException('No duplicate');
$unknown = array_fill_keys(['1:0','0:1','-1:0','0:-1','1:1','1:-1','-1:1','-1:-1'],true);
if (TerritoryIntent::next(['0:0'=>'open'],[],[],$unknown,1,false)!==null) throw new RuntimeException('Locked or unqualified');
foreach (['step_id','job_node'] as $kind) {
    if (TerritoryIntent::ready([$kind=>1],['hp'=>100,'can_eat'=>true],'shift',false)) throw new RuntimeException('Working');
}
if (TerritoryIntent::ready([],['hp'=>59,'can_eat'=>true],'shift',false) ||
    TerritoryIntent::ready([],['hp'=>100,'can_eat'=>true],'rest',false) ||
    TerritoryIntent::ready([],['hp'=>100,'can_eat'=>true],'shift',true)) throw new RuntimeException('Needs first');
