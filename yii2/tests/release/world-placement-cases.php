<?php
use common\modules\world\models\{Build, Command, Node, NodeFactory, NodeTemplate};
use common\modules\world\models\domain\{EconomyConstruction, WorldTree};
use yii\db\Query;

function checkPlacementCases(\yii\db\Connection $db): void
{
    $tx = $db->beginTransaction();
    try {
        $site = Node::requireOne(['code'=>'fixture-site']);
        $garden = Node::requireOne(['code'=>'fixture-garden']);
        $city = Node::requireOne(['code'=>'north-city']);
        $tree = new WorldTree($db);
        $campfire = NodeTemplate::requireOne(['code'=>'campfire-place']);
        $square = NodeTemplate::requireOne(['code'=>'city-square']);
        $starter = NodeTemplate::requireOne(['code'=>'starter-site']);
        $store = NodeTemplate::requireOne(['code'=>'mini-storage-level-5']);
        $bed = NodeTemplate::requireOne(['code'=>'garden-bed']);
        economyCheck($campfire->permits($site) && !$campfire->permits($garden)
            && $bed->permits($garden) && !$bed->permits($site) && $store->permits($site)
            && $square->permits($city) && !$square->player_buildable && $starter->permits($city),
            'ordinary, garden, city-only and onboarding templates keep distinct rules');
        $city->settlement_kind = 'village';
        economyCheck(!$square->permits($city), 'village does not receive a city square');
        $id = (int)$site->id;
        $cell = $tree->nextPosition($id);
        $where = ['parent_id'=>$id] + $cell;
        $db->createCommand()->upsert('world_map_cell', $where + ['state'=>'open','price'=>'0.0000','created_at'=>time(),'updated_at'=>time()], ['state'=>'open'])->execute();
        $input = $where + ['template_id'=>(int)$campfire->id,'labor_budget'=>'0','terms_digest'=>EconomyConstruction::terms($campfire)['terms_digest']];
        $begin = static fn()=>Command::run(9001, bin2hex(random_bytes(16)), 'world.build.create', $input,
            static fn($operation)=>['id'=>Build::begin(9001, $input, $operation)->id]);
        $db->createCommand()->update('world_node', ['condition'=>0], ['id'=>$city->id])->execute();
        economyReject($begin, 'INVALID_PARENT');
        $db->createCommand()->update('world_node', ['condition'=>$city->condition], ['id'=>$city->id])->execute();
        $db->createCommand()->update('world_node', ['visibility'=>'private'], ['id'=>$city->id])->execute();
        economyReject($begin, 'NODE_NOT_FOUND');
        $db->createCommand()->update('world_node', ['visibility'=>$city->visibility], ['id'=>$city->id])->execute();
        $leaf = NodeFactory::create($store, $site, 9001, '', 'placement-test-leaf', $cell, 'constructing');
        economyCheck(!$campfire->permits($leaf), 'a terminal object has no building catalogue');
        $tree->assertParent('BUILDING',$site->getAttributes());
        economyReject(fn()=>$tree->assertParent('BUILDING',$leaf->getAttributes()), 'INVALID_PARENT');
        economyReject(fn()=>$tree->assertFreePosition($id,$cell['x'],$cell['y']), 'MAP_CELL_OCCUPIED');
        $stocks = static fn()=>(new Query())->from('craft_inventory')->where(['user_id'=>9001])->orderBy('id')->all($db);
        $before = $stocks();
        economyReject($begin, 'MAP_CELL_OCCUPIED');
        economyCheck($before === $stocks(), 'losing the chosen location consumes no materials');
    } finally { $tx->rollBack(); }
}
checkPlacementCases($db);
