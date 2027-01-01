<?php
use common\modules\world\models\domain\CanteenReservePlan;
use common\modules\world\modules\economy\value\Money;

$world=dirname(__DIR__,2).'/common/modules/world';
require $world.'/modules/economy/value/Money.php';
require $world.'/models/domain/CanteenReservePlan.php';
$m=static fn(string $x)=>Money::parse($x);
$plan=static fn($people=4,$roots=0,$cash='0',$cost='0')=>CanteenReservePlan::snapshot($people,$roots,$m($cash),$m($cost));
$check=static function (bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
};
$limit=static fn($state,$free='300',$net='7.20',$week='105',$trip='1.50')=>
    $state->contribution($m($net),$m('5'),$m($trip),$m($free),$m($week))->decimal();
$check($limit($plan())==='0.0720','one percent of real net receipt');
$check($limit($plan(),'256.0001')==='0.0001','operating floor');
$check($limit($plan(),'255')==='0.0000','underfunded');
$check($limit($plan(),'300','7.20','301')==='0.0000','seven days protected');
$check($limit($plan(),'300','6.50')==='0.0000','no second use of delivery or materials');
$check($limit($plan(),'300','6.5012')==='0.0012','positive margin caps funding');
$check($limit($plan(4,6,'450','29.99'))==='0.0100','paid stock counts toward cash limit');
$check($limit($plan(4,6,'450','30'))==='0.0000','shared cap reached');
$check($limit($plan(0))==='0.0000','no residents');
$funded=$plan(4,0,'100');
$check($funded->purchase(11,11,11,$m('2.5'))===2,'protect eight roots and round down to a pair');
$check($funded->purchase(9,9,9,$m('2.5'))===0,'one excess root is not a meal');
$check($funded->purchase(120,106,99,$m('2.5'))===40,'cash');
$check($funded->purchase(100,10,3,$m('2.5'))===2,'space');
$check($funded->purchase(90,1,30,$m('2.5'))===0,'only a single root on offer');
$check($funded->purchase(90,5,30,$m('0'))===0,'no free goods');
$check($plan(4,94,'200','250')->purchase(120,110,70,$m('2'))===2,'physical cap');
$check($plan(1,30,'100','50')->purchase(120,110,70,$m('2'))===0,'population fell');
$check($plan(1,30,'100','50')->serving()->decimal()==='3.3333','existing stock is retained');
$check($funded->serving()===null,'an account cannot be eaten');
$rest=$m('10.0001');
$liquid=$m('0');
foreach ([6,4,2] as $left) {
    $cost=CanteenReservePlan::snapshot(2,$left,$liquid,$rest)->serving();
    $rest=$rest->subtract($cost);
    $liquid=$liquid->add($cost);
}
$check($rest->isZero() && $liquid->decimal()==='10.0001','last serving absorbs remainder exactly');
foreach ([[4,1,'0','1'],[4,0,'0','1'],[4,2,'0','0'],[4,2,'-1','1']] as $invalid) {
    try { $plan(...$invalid); throw new RuntimeException('accepted invalid accounting'); }
    catch (InvalidArgumentException $e) {}
}
