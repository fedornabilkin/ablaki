<?php
use common\modules\world\models\domain\DryingPlan;
use common\modules\world\modules\economy\value\Money;
$world = dirname(__DIR__, 2).'/common/modules/world';
require $world.'/modules/economy/value/Money.php';
require $world.'/models/domain/NpcCanteen.php';
require $world.'/models/domain/PaidPortions.php';
require $world.'/models/domain/DryingPlan.php';
$check = static function (bool $ok): void {
    if (!$ok) throw new RuntimeException('Invalid drying preflight.');
};
$recipe = ['ingredients'=>['world-carrot'=>10], 'quantity'=>4, 'output'=>'dry', 'context'=>'station'];
$p = ['items'=>['dry'=>['kind'=>'consumable','restore_health'=>1]], 'recipes'=>['batch'=>$recipe]];
$check(DryingPlan::recipe($p,'dry') === $p['recipes']);
$check(DryingPlan::recipe([],'dry') === null && DryingPlan::recipe($p,'world-cooked-carrot') === null);
$ambiguous = $p;
$ambiguous['recipes']['copy'] = $recipe;
$check(DryingPlan::recipe($ambiguous,'dry') === null);
$p['recipes']['batch']['ingredients']['world-carrot'] = 9;
$check(DryingPlan::recipe($p,'dry') === null);
$check(DryingPlan::stockProblem(3,15,10,32,4,false) === null);
$check(DryingPlan::stockProblem(3,14,10,32,4,false) === 'FRESH_RESERVE');
$check(DryingPlan::stockProblem(3,15,9,32,4,false) === 'SOURCE_SHORT');
$check(DryingPlan::stockProblem(3,15,10,33,10,false) === 'NO_SPACE');
$check(DryingPlan::stockProblem(3,15,10,40,4,true) === null);
$check(DryingPlan::stockProblem(3,15,10,40,3,true) === 'NO_SPACE');
$check(DryingPlan::stockProblem(3,15,10,41,4,true) === 'NO_SPACE');
$m = static fn($n)=>Money::parse((string)$n);
$accrual = ['allowance'=>$m(0),'carry'=>0];
for ($i=0;$i<3;$i++) $accrual = DryingPlan::accrue($m(25),$m(100),$accrual['allowance'],$m('0.0001'),$accrual['carry']);
$check($accrual['allowance']->decimal()==='0.0001' && $accrual['carry']===0);
foreach ([[25,100,40],[51,100,51],[25,12,12]] as [$price,$free,$ceiling]) {
    $grant=DryingPlan::accrue($m($price),$m($free),$m(0),$m(180),0);
    $check($grant['allowance']->compare($m($ceiling))===0 && $grant['carry']===0);
}
$cash = DryingPlan::accrue($m(25),$m(56),$m(0),$m(75),0);
$check($cash['allowance']->decimal()==='25.0000');
$check(DryingPlan::moneyProblem($m(25),$m(8),$m(56),$cash['allowance'],$m(0))===null);
$short = DryingPlan::accrue($m(25),$m(56),$m(0),$m('74.9999'),0);
$check(DryingPlan::moneyProblem($m(25),$m(8),$m(56),$short['allowance'],$m(0))==='EARNINGS_SHORT');
$check(DryingPlan::moneyProblem($m(25),$m(8),$m('55.9999'),$m(25),$m(0))==='PROTECTED_CASH');
$check(DryingPlan::moneyProblem($m(25),$m(8),$m(56),$m(25),$m('0.0001'))==='EARNINGS_SHORT');
$check(DryingPlan::moneyProblem($m(25),$m(0),$m(56),$m(25),$m(0))==='PRICE_UNAVAILABLE');
$first = ['receipt'=>1, 'world'=>3, 'buyer'=>2, 'destination'=>4, 'fresh'=>true, 'isolated'=>true,
    'paid_cr'=>'12.5001','roots'=>5,'stacks'=>[['inventory_id'=>2,'quantity'=>5,'movement'=>11,'on_hand'=>5]]];
$second = ['receipt'=>2, 'paid_cr'=>'13.0002','stacks'=>[['inventory_id'=>3,'quantity'=>5,'movement'=>12,'on_hand'=>5]]] + $first;
$price = DryingPlan::basket(3,2,4,[$first,$second]);
$check($price?->decimal()==='25.5003');
$allocation=DryingPlan::allocation(400,$price);
$check($allocation['expires_game_at']===400+365*86400);
$check($allocation['unit_costs_cr']===['6.3750','6.3751','6.3751','6.3751']);
foreach ([['world'=>2],['buyer'=>3],['destination'=>9],['fresh'=>false],['isolated'=>false],['receipt'=>1],
    ['stacks'=>$first['stacks']],['roots'=>4],['paid_cr'=>'0']] as $bad) {
    $check(DryingPlan::basket(3,2,4,[$first,$bad+$second])===null);
}
$check(DryingPlan::basket(3,2,4,[$first])===null);
$merged=[$first,$second];
$merged[1]['stacks'][0]['inventory_id']=2;
$check(!DryingPlan::basket(3,2,4,$merged));
$merged[0]['stacks'][0]['on_hand']=$merged[1]['stacks'][0]['on_hand']=10;
$check(DryingPlan::basket(3,2,4,$merged)?->decimal()==='25.5003');
$merged[1]['stacks'][0]['movement']=11;
$check(!DryingPlan::basket(3,2,4,$merged));
echo "PASS drying preflight requires published terms, spare physical roots, space and earnings\n";
