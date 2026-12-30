<?php
use common\modules\world\models\domain\PublicAtlas;

require dirname(__DIR__, 2) . '/common/modules/world/models/domain/NodeCardView.php';
require dirname(__DIR__, 2) . '/common/modules/world/models/domain/PublicAtlas.php';

$card = PublicAtlas::card([
    'id'=>5, 'node_type'=>'BUILDING', 'status'=>'constructing', 'label'=>'Дом', 'name'=>'secret',
    'code'=>'secret', 'owner_user_id'=>123, 'settings_json'=>'secret', 'finance_id'=>123,
    'position_x'=>-1, 'position_y'=>2, 'map_width'=>5, 'map_height'=>5, 'map_origin_x'=>-2, 'map_origin_y'=>-2,
    'footprint_json'=>'[{"x":0,"y":1,"private":"secret"}]',
], 'cabin', 2, true);
if (array_keys($card) !== ['id','type','label','status','coordinates','map','footprint','plot_kind','map_kind','presence_count','working']
    || str_contains(json_encode($card), 'secret') || $card['presence_count'] !== 2 || !$card['working']) {
    throw new RuntimeException('Unexpected public atlas projection.');
}
