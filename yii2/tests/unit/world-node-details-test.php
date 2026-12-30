<?php
use common\modules\world\models\domain\{NodeDetailsView, PublicInn};

$domain = dirname(__DIR__, 2) . '/common/modules/world/models/domain';
require $domain . '/NodeDetailsView.php';
require $domain . '/GardenEmployment.php';
require $domain . '/PublicInn.php';

$row = [
    'id' => '8', 'node_type' => 'PLOT', 'plot_kind' => 'garden', 'condition' => '40', 'max_condition' => '75',
    'area' => '12', 'exposure_class' => 'indoor', 'settings_json' => '{"secret":42}', 'ordinal' => '2',
    'garden_node_id' => '5', 'custom_field' => 'private',
];
$settings = ['npc_role' => 'inn', 'production_enabled' => true, 'field_kitchen' => 1, 'storage_capacity' => '5'];
$attributes = NodeDetailsView::attributes($row) + ['harvested_quantity' => 7, 'shelter_instance_id' => 9];
$view = new NodeDetailsView(true, 8, [], [], [8 => ['id' => '32']]);
$helper = $view->forNode($row, $attributes, false, $settings, false);
if ($helper !== [
    'condition' => 40, 'max_condition' => 75, 'repair_active' => false,
    'plot_kind' => 'garden', 'ordinal' => 2, 'production_enabled' => true, 'field_kitchen' => false,
    'storage_capacity' => 5, 'last_build_id' => 32,
]) throw new RuntimeException('Helper fields must be explicit, including a project link only when preselected.');

$owner = $view->forNode($row, $attributes, true, $settings, false);
if ($owner['area'] !== 12 || $owner['exposure_class'] !== 'indoor' || $owner['is_lodging'] !== true
    || $owner['settings_json'] !== $row['settings_json'] || $owner['garden_node_id'] !== 5
    || $owner['harvested_quantity'] !== 7 || $owner['shelter_instance_id'] !== 9
    || array_key_exists('custom_field', $owner) || array_key_exists('inn_price_cr', $owner)) {
    throw new RuntimeException('A role string alone must not enable an inn or expose unrelated node attributes.');
}

$legacy = new NodeDetailsView(false, null, [], [], []);
$detail = ['node_id' => '8', 'plot_kind' => 'garden', 'area' => '18', 'level' => '3'];
$private = $legacy->forNode($row, $detail, true, [], false);
$public = $legacy->forNode($row, $detail, false, [], false);
if ($private['area'] !== 18 || $private['level'] !== 3 || $private['is_lodging'] !== false
    || array_key_exists('node_id', $private) || $public !== [
        'plot_kind' => 'garden', 'production_enabled' => false, 'field_kitchen' => false, 'storage_capacity' => 0,
    ]) throw new RuntimeException('Legacy details keep their own fields, overrides and defaults.');

$inn = $view->forNode(['id' => 9], [], false, $settings, true);
if ($inn['inn_capacity'] !== PublicInn::CAPACITY || $inn['inn_price_cr'] !== PublicInn::PRICE
    || array_key_exists('last_build_id', $inn)) throw new RuntimeException('Public offers and project links belong to their own node.');

$greenhouse = ['id' => 10, 'node_type' => 'BUILDING'];
$offer = ['hired_extraction' => ['enabled' => true, 'reward_cr' => '1.2500']];
$shown = $view->forNode($greenhouse, [], false, $offer, false, 'small-greenhouse');
$other = $view->forNode($greenhouse, [], false, $offer, false, 'warehouse');
$offer['hired_extraction']['enabled'] = false;
$closed = $view->forNode($greenhouse, [], false, $offer, false, 'small-greenhouse');
$saved = $view->forNode($greenhouse, [], true, $offer, false, 'small-greenhouse');
if ($shown['garden_hire'] !== true || $shown['garden_rate'] !== '1.2500'
    || array_key_exists('garden_rate', $other) || array_key_exists('garden_rate', $closed)
    || $saved['garden_hire'] !== false || $saved['garden_rate'] !== '1.2500') {
    throw new RuntimeException('Only the owner retains visibility of the disabled greenhouse offer.');
}
