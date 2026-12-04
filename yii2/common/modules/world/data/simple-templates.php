<?php
// code => [name, type, level, parents, materials, settings]
return [
    'world' => ['Мир', 'WORLD', 1, [], [], []],
    'region' => ['Регион', 'REGION', 2, ['world'], [], []],
    'city' => ['Город', 'SETTLEMENT', 3, ['region'], [], ['settlement_kind' => 'city']],
    'starter-site' => ['Стоянка', 'PLOT', 4, ['city'], [], ['max_condition' => 20000, 'plot_kind' => 'campsite', 'allow_building' => 1, 'area' => 25]],
    'estate' => ['Усадьба', 'PLOT', 4, ['city'], ['classic-plank' => 8], ['plot_kind' => 'campsite', 'allow_building' => 1, 'area' => 25]],
    'starter-shelter' => ['Шалаш', 'BUILDING', 5, ['starter-site', 'estate'], ['classic-plank' => 4, 'classic-rope' => 2], ['building_kind' => 'shelter', 'exposure_class' => 'covered']],
    'house' => ['Дом', 'BUILDING', 5, ['starter-site', 'estate'], ['classic-plank' => 100, 'classic-stone' => 80, 'classic-rope' => 30], ['building_kind' => 'house', 'exposure_class' => 'indoor']],
    'forge' => ['Кузница', 'BUILDING', 5, ['starter-site', 'estate'], ['classic-plank' => 8, 'classic-stone' => 12], ['building_kind' => 'forge']],
    'garden' => ['Огород', 'PLOT', 5, ['starter-site', 'estate'], [], ['plot_kind' => 'garden', 'allow_building' => 0, 'fertility' => 100]],
    'mine' => ['Шахта', 'BUILDING', 5, ['starter-site', 'estate'], ['classic-plank' => 8, 'classic-stone' => 4], ['building_kind' => 'mine', 'production_enabled' => true]],
    'warehouse' => ['Склад', 'BUILDING', 5, ['starter-site', 'estate'], ['classic-plank' => 120, 'classic-stone' => 100, 'classic-rope' => 40], ['building_kind' => 'warehouse', 'exposure_class' => 'indoor', 'storage_capacity' => 30, 'allow_sales' => true]],
    'drilling-rig' => ['Буровая установка', 'ROOM', 6, ['mine'], ['classic-plank' => 300, 'classic-stone' => 400, 'classic-ingot' => 100, 'classic-rope' => 80], ['max_condition' => 144000, 'extraction' => ['item_code' => 'classic-ore', 'seconds_per_unit' => 60]]],
    'bedroom' => ['Комната', 'ROOM', 6, ['house'], ['classic-plank' => 4], ['exposure_class' => 'indoor', 'area' => 4]],
    'workroom' => ['Мастерская', 'ROOM', 6, ['house', 'forge'], ['classic-plank' => 6], ['exposure_class' => 'indoor', 'area' => 6]],
    'garden-bed' => ['Грядка', 'BED', 6, ['garden'], [], ['unlocked' => 1]],
    'place' => ['Место', 'PLACE', 7, ['bedroom', 'workroom', 'garden-bed'], [], []],
    'shelf' => ['Полка', 'PLACE', 7, ['bedroom', 'workroom'], ['classic-plank' => 2], []],
];
