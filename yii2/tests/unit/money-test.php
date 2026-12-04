<?php
use common\modules\world\modules\economy\value\Money;

require dirname(__DIR__, 2) . '/common/modules/world/modules/economy/value/Money.php';

$one = Money::parse('0.0001');
$three = Money::parse('0.0003');
if ($three->ratioFloor(1, 2)->compare($one) !== 0 ||
    $three->ratioCeil(1, 2)->compare($one->add($one)) !== 0) {
    throw new RuntimeException('Half of three minimum credit units must round down to one or up to two.');
}
$first = $one->portion(5000);
$second = $one->portion(5000, $first['carry']);
if (!$first['amount']->isZero() || $second['amount']->compare($one) !== 0 || $second['carry'] !== 0) {
    throw new RuntimeException('Two half-unit fees must conserve one exact credit unit.');
}
echo "PASS exact credit rounding and fractional carry\n";
