<?php
/** Pure audit: no database connection or player operations. */
define('YII_ENABLE_ERROR_HANDLER', false);
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/vendor/yiisoft/yii2/Yii.php';
Yii::setAlias('@common', dirname(__DIR__, 2) . '/common');

use common\modules\world\domain\ConstructionPacing;
use common\modules\world\models\domain\EconomyProfile;
use common\modules\world\modules\economy\value\Money;

function pacingCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    echo 'PASS ' . $message . PHP_EOL;
}

$profile = EconomyProfile::load();
EconomyProfile::validate($profile);
$original = serialize($profile);
$report = ConstructionPacing::report($profile);
pacingCheck($report['route']['buildings'] === 30 && $report['route']['templates'] === 29, 'Route includes the second greenhouse bed and each nested storage objective.');
pacingCheck($report['route']['price_cr'] === '3970.0000', 'Construction prices are unchanged.');
pacingCheck($report['route']['materials']['classic-plank'] === 340 && $report['route']['materials']['classic-rope'] === 69, 'Required materials include repeated object types.');
pacingCheck($report['starter_core']['price_cr'] === '220.0000' && $report['starter_core']['remaining_before_materials_cr'] === '30.0000', 'Five core buildings fit the city start grant before materials and fees.');
foreach ($profile['objects'] as $code => $object) {
    pacingCheck(!isset($object['work_seconds']) && $report['objects'][$code]['work_seconds'] === (int)ceil($object['max_condition'] * 0.6),
        'Base work follows durability for ' . $code);
}
pacingCheck($report['objects']['drilling-rig']['team_elapsed_seconds'][4] === 2400, 'Four workers share the rig workload.');
$sum = Money::parse('0'); $seconds = 0;
foreach ($report['stages'] as $stage) { $sum = $sum->add(Money::parse($stage['price_cr'])); $seconds += $stage['work_seconds']; }
pacingCheck($sum->decimal() === $report['route']['price_cr'] && $seconds === $report['route']['work_seconds'], 'Stage subtotals reconcile with the complete route.');
$changed = $profile;
$changed['objects']['garden-bed']['price_cr'] = '10.1234';
$changed['objects']['garden-bed']['max_condition'] += 5;
$changedReport = ConstructionPacing::report($changed);
pacingCheck($changedReport['route']['price_cr'] === '3970.2468' && $changedReport['route']['work_seconds'] === $report['route']['work_seconds'] + 6, 'Audit uses exact money and includes both beds after a terms change.');
unset($changed['objects']['mine']);
try { ConstructionPacing::report($changed); throw new RuntimeException('Missing terms silently ignored.'); }
catch (InvalidArgumentException $e) { pacingCheck(true, 'Missing route terms fail instead of understating the cost.'); }
pacingCheck(serialize($profile) === $original && !$report['applied'], 'Audit never changes the candidate.');
