<?php
use common\modules\world\models\domain\NodeCardView;

require dirname(__DIR__, 2) . '/common/modules/world/models/domain/NodeCardView.php';

$room = [
    'id' => '42', 'node_type' => 'ROOM', 'parent_id' => '7', 'root_id' => '1',
    'code' => null, 'name' => 'Дом у реки', 'label' => '', 'settings_json' => '{"private":true}',
];
$expected = [
    'id' => 42, 'type' => 'ROOM', 'parent_id' => 7, 'root_id' => 1,
    'code' => null, 'name' => 'Дом у реки', 'label' => 'Комната',
];
if (NodeCardView::identity($room, 'Дом у реки') !== $expected
    || NodeCardView::identity(['label' => 'Дом у реки'] + $room, 'Дом у реки') !== $expected) {
    throw new RuntimeException('A purchased room named after the house only changes its display label.');
}
if (NodeCardView::identity($room, null)['label'] !== 'Дом у реки'
    || NodeCardView::identity(['label' => 'Спальня'] + $room, 'Дом у реки')['label'] !== 'Спальня'
    || NodeCardView::identity(['node_type' => 'BUILDING'] + $room, 'Дом у реки')['label'] !== 'Дом у реки') {
    throw new RuntimeException('The legacy label rule must leave other rooms, custom labels and houses intact.');
}

$geo = ['position_x' => '-3', 'position_y' => '0', 'footprint_json' => null];
if (NodeCardView::geometry($geo) !== ['coordinates' => ['x' => -3, 'y' => 0], 'footprint' => null]
    || NodeCardView::cell(['x' => '-3', 'y' => '0', 'state' => 'open', 'id' => 7]) !== ['x' => -3, 'y' => 0, 'state' => 'open']) {
    throw new RuntimeException('Both cards and map cells use signed integer coordinates.');
}
try {
    NodeCardView::geometry(['footprint_json' => '{'] + $geo);
    throw new RuntimeException('Corrupt geometry must not silently become a single-cell object.');
} catch (JsonException) {
}
