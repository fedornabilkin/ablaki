<?php
use common\modules\world\modules\craft\models\domain\ItemDescription;
$root = dirname(__DIR__, 2) . '/common/modules/world/modules/craft';
require $root . '/models/domain/ItemDescription.php';
$catalog = require $root . '/data/default-catalog.php';
$items = array_column($catalog['items'], null, 'code');
foreach ($catalog['stations'] as $station) {
    if (empty($items[$station['item']]['description'])) throw new RuntimeException('Station lacks item text.');
}
foreach ($items as $item) {
    if (trim($item['description']) === '' || ItemDescription::text($item) !== $item['description']) {
        throw new RuntimeException('Incomplete seed: ' . $item['code']);
    }
}
$anvil = ['id' => 88, 'icon' => 'bed', 'code' => 'classic-anvil'];
if (ItemDescription::text($anvil + ['description' => 'Материал или изделие мастерской.']) !== $items['classic-anvil']['description']
    || ItemDescription::text($anvil + ['description' => '  Свой текст  ']) !== 'Свой текст'
    || ItemDescription::text(['id' => 88, 'code' => 'unknown']) !== '') throw new RuntimeException('Description is not tied to its catalogue definition.');
echo "PASS item text follows the definition, preserves custom copy and handles unknown codes\n";
