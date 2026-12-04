<?php
use common\services\referral\ContestFund;

$root = dirname(__DIR__,2).'/common/';
require $root.'modules/world/modules/economy/value/Money.php';
require $root.'modules/world/modules/craft/domain/BackpackLayout.php';
require $root.'services/referral/ContestFund.php';

$catalog = [
    'wood'=>['name'=>'Дерево','stack_size'=>100,'price'=>'0.0016'],
    'rope'=>['name'=>'Верёвка','stack_size'=>50,'price'=>null],
    'bed'=>['name'=>'Кровать','stack_size'=>1,'price'=>'0.0003'],
];
$draft = [1=>['wood'=>1],2=>['rope'=>1],3=>['bed'=>1]];
$fund = ContestFund::calculate($catalog,$draft,['rope'=>'0.0003']);
if ($fund['values'] !== [1=>'0.0048',2=>'0.0009',3=>'0.0003'] || $fund['total'] !== '0.0060'
    || $fund['contents'] !== [1=>['wood'=>3],2=>['rope'=>3],3=>['bed'=>1]]) {
    throw new RuntimeException('Whole-item distribution must conserve exact fractional value.');
}
foreach ([[$draft,[]], [$draft,['rope'=>'0']], [$draft,['rope'=>'0.00001']],
    [[1=>['bed'=>51]]+$draft,['rope'=>'0.0003']], [[3=>[]]+$draft,['rope'=>'0.0003']],
    [[2=>['unknown'=>1]]+$draft,[]]] as [$input,$prices]) {
    try { ContestFund::calculate($catalog,$input,$prices); }
    catch (InvalidArgumentException $expected) { continue; }
    throw new RuntimeException('Invalid or undeliverable prize composition accepted.');
}
echo "PASS exact contest fund, manual valuations, invalid selections and backpack limits\n";
