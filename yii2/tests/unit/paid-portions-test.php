<?php
use common\modules\world\models\domain\PaidPortions;
use common\modules\world\modules\economy\value\Money;
$world = dirname(__DIR__, 2).'/common/modules/world';
require $world.'/modules/economy/value/Money.php';
require $world.'/models/domain/PaidPortions.php';
$check = static function (bool $ok): void {
    if (!$ok) throw new RuntimeException('Paid portion conservation failure.');
};
$reject = static function (callable $test): void {
    try { $test(); } catch (InvalidArgumentException $e) { return; }
    throw new RuntimeException('Invalid paid receipt accepted.');
};
$lot = static fn(int $id, int $end, string $paid) =>
    PaidPortions::fromReceipt($id, 100, $end, 4, Money::parse($paid), 0, 4);
$a = $lot(11, 300, '25.0001');
$b = $lot(13, 200, '20.0003');
$c = $lot(12, 200, '24.0000');
$d = $lot(14, 150, '10.0002');
$plan = PaidPortions::plan([$a,$b,$d,$c], 150, 5);
$check(array_column($plan['take'],'receipt') === [12,13] && $plan['missing'] === 0);
$check(array_column($plan['keep'],'quantity') === [3,4] && $plan['loss']->decimal() === '10.0002');
$check($plan['cost']->decimal() === '29.0000' && $b->quantity === 4);
$left = PaidPortions::plan($plan['keep'], 200, 5);
$check($left['loss']->decimal() === '15.0003' && $left['missing'] === 1 && $left['cost']->decimal() === '25.0001');
$check(!PaidPortions::plan([], 100, 0)['take']);
foreach (['0.0004','0.0005','8.0001','8.0002','8.0003','899999999999999.9999'] as $price) {
    $original = $lot(1, 1000, $price);
    for ($i=1; $i<=4; $i++) {
        [$first,$second] = $original->split($i);
        $parts = $second ? [$second,$first] : [$first];
        $sum = Money::parse('0');
        for ($j=1; $j<=4; $j++) {
            $next = PaidPortions::plan($parts, 400, 1);
            $sum = $sum->add($next['cost']);
            $check($sum->compare($original->split($j)[0]->cost()) === 0);
            $check($next['take'][0]->offset === $j-1 && $next['take'][0]->expires === 1000);
            $parts = $next['keep'];
        }
        $check(!$parts && $sum->decimal() === $price);
    }
}
$reject(fn() => PaidPortions::plan([$a,$a], 100, 1));
$reject(fn() => PaidPortions::plan([$a,$a->split(2)[1]], 100, 2));
$reject(fn() => PaidPortions::plan([$a,$lot(11, 301, '25.0001')], 100, 1));
$reject(fn() => PaidPortions::plan([$a], 99, 1));
$reject(fn() => PaidPortions::plan([$a], 100, 45));
$reject(fn() => $a->split(0));
$reject(fn() => $a->split(5));
$reject(fn() => $lot(2, 100, '1.0000'));
$reject(fn() => $lot(2, 200, '0.0003'));
echo "PASS paid portions preserve receipt cost and age across splits and expiry\n";
