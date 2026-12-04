<?php
use common\modules\world\domain\ConstructionTime;

require dirname(__DIR__, 2) . '/common/modules/world/domain/ConstructionTime.php';

foreach ([[1, 1], [100, 60], [300, 180], [4000, 2400], [20000, 12000]] as [$strength, $seconds]) {
    if (ConstructionTime::seconds($strength) !== $seconds) throw new RuntimeException("Unexpected work for $strength strength");
}
if (ConstructionTime::seconds(20000, true) !== 180 || ConstructionTime::seconds(20001, true) !== 181) {
    throw new RuntimeException('Camp dose must apply the exact 200/3 multiplier before rounding.');
}
echo "PASS strength determines solo construction and repair work, including the three-minute camp.\n";
