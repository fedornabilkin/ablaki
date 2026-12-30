<?php
use common\modules\world\models\domain\ResourceView;
use common\modules\world\modules\economy\models\domain\AccountBalanceView;
use common\modules\world\modules\economy\value\{Money, ReportAmount};

$world = dirname(__DIR__, 2) . '/common/modules/world';
require $world . '/modules/economy/value/Money.php';
require $world . '/modules/economy/value/ReportAmount.php';
require $world . '/modules/economy/models/domain/AccountBalanceView.php';
require $world . '/models/domain/ResourceView.php';

$balance = AccountBalanceView::fromRow(['amount' => '10.0001', 'reserved' => '1']);
if ($balance->fields() !== ['amount' => '10.0001', 'reserved' => '1.0000', 'available' => '9.0001']
    || $balance->withTreasury(Money::parse('0')) !== [
        'budget' => '10.0001', 'reserved' => '1.0000', 'available' => '9.0001', 'treasury' => '0.0000',
    ] || AccountBalanceView::fromRow(null)->fields() !== [
        'amount' => '0.0000', 'reserved' => '0.0000', 'available' => '0.0000',
    ]) throw new RuntimeException('Unexpected single-account projection.');
if (ReportAmount::decimal('900000000000000.0001') !== '900000000000000.0001') {
    throw new RuntimeException('Report totals must exceed the single-account limit without rounding.');
}
if (ResourceView::price('0.0001') !== '0.0001'
    || ResourceView::stock(['code' => 'classic-ore', 'name' => 'Ore', 'icon' => null, 'storage_id' => 3], 12)
        !== ['name' => 'Ore', 'icon' => null, 'quantity' => 12, 'item_code' => 'classic-ore']
    || ResourceView::stock(['name' => 'Ore', 'icon' => null, 'storage_id' => 3, 'item_quantity' => 15], 0)
        !== ['name' => 'Ore', 'icon' => null, 'quantity' => 0]) {
    throw new RuntimeException('A public stock entry must preserve the available quantity and minimum price.');
}
echo "PASS precise account, report and stock projections\n";
