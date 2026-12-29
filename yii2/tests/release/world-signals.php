<?php
use common\modules\world\models\{Node, NodeFactory, NodeTemplate, Build};
use common\modules\world\models\domain\{AutomationWork, ConstructionFinished, MapAttention, WorldAccessPolicy, WorldActivity, WorldFlags, WorldQuery};
use common\modules\world\modules\craft\models\domain\{CraftStorage, WorldStorage};
use yii\db\{Connection, Query};

function checkMapAttention(Connection $db): void
{
    $tx = $db->beginTransaction();
    try {
        $now = time();
        $reader = new MapAttention($db);
        $get = static fn($root, $user=9001) => array_column($reader->read($root, $user, $now), null, 'id');
        $node = static fn($key) => (int)Node::requireOne(['code'=>'fixture-'.$key])->id;
        $site = $node('site'); $house = $node('house'); $room = $node('room'); $bed = $node('bed-1');
        $db->createCommand()->update('world_node', ['condition'=>1], ['id'=>$room])->execute();
        economyCheck($get($site)[$house]['below'] && !$get($site)[$house]['own'] && $get($site)[$site]['below']
            && !isset($get($site)[$room]) && $get($house)[$room]['own'] === ['repair'], 'visible ancestor signals do not expose lower node ids');
        $world = new WorldQuery($db, new WorldAccessPolicy(9001));
        economyCheck($world->snapshot($site)['id'] > 0 && !$get($site, 0) && !isset($get($site,9099)[$house]), 'attention belongs only to the reader');
        $db->createCommand()->update('world_node', ['visibility'=>'private','owner_user_id'=>9099], ['id'=>$house])->execute();
        economyCheck(!isset($get($site)[$house]), 'a hidden ancestor prevents a signal even for an owned child');
        $db->createCommand()->update('world_node', ['condition'=>2], ['id'=>$room])->execute();
        $cycle = (new Query())->from('world_crop_cycle')->where(['bed_id'=>$bed,'owner_user_id'=>9001])->orderBy('id')->one($db);
        $db->createCommand()->update('world_crop_cycle',['closed_at'=>null,'status'=>'growing','ready_at'=>$now],['id'=>$cycle['id']])->execute();
        $db->createCommand()->insert('world_bed_active_cycle',['bed_id'=>$bed,'cycle_id'=>$cycle['id']])->execute();
        economyCheck(in_array('harvest',$get($bed)[$bed]['own'],true), 'ripe crop honours its accepted harvest window');
        $db->createCommand()->update('world_crop_cycle',['ready_at'=>$now-999999],['id'=>$cycle['id']])->execute();
        economyCheck(!isset($get($bed)[$bed]), 'expired crop no longer asks for harvest');
        $store = (new Query())->from('craft_storage')->where(['kind'=>'stockpile','owner_user_id'=>9001,'status'=>'active'])->orderBy('id')->one($db);
        $id = (int)$store['node_id'];
        $op = bin2hex(random_bytes(16));
        $db->createCommand()->insert('game_operation',['id'=>$op,'user_id'=>9001,'type'=>'fixture.terminal','created_at'=>$now])->execute();
        $db->createCommand()->update('craft_storage',['capacity'=>1],['id'=>$store['id']])->execute();
        $item = (new Query())->from('craft_item')->where(['code'=>'classic-log'])->one($db);
        $db->createCommand()->insert('craft_inventory',['storage_id'=>$store['id'],'user_id'=>9001,'item_id'=>$item['id'],'slot'=>1,'item_quantity'=>1])->execute();
        $inventory = (int)$db->getLastInsertID();
        economyCheck(in_array('full',$get($id)[$id]['own'],true), 'filled stockpile, not an offer for sale');
        $db->createCommand()->insert('inventory_movement',['operation_id'=>$op,'inventory_id'=>$inventory,'item_id'=>$item['id'],'quantity'=>1,
            'source_storage_id'=>$store['id'],'reason'=>'harvest.sold','created_at'=>$now])->execute();
        $db->createCommand()->update('craft_inventory',['slot'=>null,'item_quantity'=>0,'item_id'=>null],['id'=>$inventory])->execute();
        economyCheck($get($id)[$id]['own'] === ['sold'] && !$reader->read($id,9001,$now+86401) && !$get($id,9099),
            'a completed sale lights only its owner and expires after one day');
    } finally { $tx->rollBack(); }
}

function checkWorkshopAssembly(Connection $db, WorldFlags $flags): void
{
    $tx = $db->beginTransaction();
    try {
        $site = Node::requireOne(['code'=>'fixture-site']);
        $op = bin2hex(random_bytes(16));
        $db->createCommand()->insert('game_operation',['id'=>$op,'user_id'=>9001,'type'=>'fixture.terminal','created_at'=>time()])->execute();
        $shop = NodeFactory::create(NodeTemplate::requireOne(['code'=>'workshop-building']),$site,9001,'Мастерская','signal-workshop',null,'constructing');
        $id = (int)$shop->id;
        $job = new Build();
        $job->setAttributes(['node_id'=>$id,'active_node_id'=>$id,'parent_id'=>$site->id,'owner_user_id'=>9001,
            'required_seconds'=>100,'worked_seconds'=>40,'labor_budget'=>'0.0000','materials_json'=>'{}','status'=>'building','revision'=>1,'created_at'=>time()],false);
        if (!$job->save(false)) throw new RuntimeException('fixture build failed');
        $world = new WorldQuery($db, new WorldAccessPolicy(9001));
        economyCheck($world->node($id)['details']->work_progress === 40,'workshop reports actual project progress');
        $automation = new AutomationWork($db);
        $state = ['job_node'=>null,'job_build'=>null,'action_code'=>null,'world_id'=>(int)$site->root_id];
        $selection = $automation->choose(9001,(int)$site->id,$state,$op);
        economyCheck($selection === ['build',$id,(int)$job->id], 'automation selects one permitted workshop task');
        // Same project in a new tick. Closing the parent chain must stop the attempt.
        $city = Node::requireOne($site->parent_id);
        $db->createCommand()->update('world_node',['condition'=>0],['id'=>$city->id])->execute();
        $state['job_node'] = $id; $state['job_build'] = (int)$job->id;
        $blocked = $automation->choose(9001,(int)$site->id,$state,$op);
        economyCheck($blocked === ['blocked',$id,null] && (int)Build::requireOne($job->id)->worked_seconds===40
            && !(new Query())->from('world_build_work')->where(['build_id'=>$job->id])->exists($db),
            'unavailable workshop path leaves the job untouched for this tick');
        $db->createCommand()->update('world_node',['condition'=>$city->condition],['id'=>$city->id])->execute();
        $job->worked_seconds = 100;
        $job->finish($op);
        $event = (new Query())->from('game_outbox')->where(['operation_id'=>$op,'event_type'=>ConstructionFinished::TYPE])->one($db);
        $feed = new WorldActivity($db);
        for ($i=0;$i<2;$i++) $feed->consume(json_decode($event['payload_json'],true),$event);
        economyCheck((new Query())->from('world_activity')->where(['source_id'=>$event['id'],'scope'=>'object'])->count('*',$db)==1,
            'real workshop completion survives replay with a single event');
        $bench = (new Query())->from('craft_item')->where(['code'=>'classic-bench'])->one($db);
        $store = new CraftStorage($db);
        $store->operationId = $op;
        $store->move(9001, $bench, 1);
        $storage = new WorldStorage($db,$flags);
        $choices = $storage->placementOptions(9001,$id)['items'];
        $option = array_values(array_filter($choices, static fn($o)=>$o['name']===$bench['name'] && $o['available']))[0];
        $input = $option['input'];
        $quote = $storage->preview(9001,$input);
        $storage->transfer(9001,bin2hex(random_bytes(16)),$input,$quote['quote_id'],(array)$quote['expected_revisions']);
        economyCheck($option['placement_group']==='equipment' && (new Query())->from('craft_inventory')
            ->where(['storage_id'=>$input['destination_storage_id'],'slot'=>$input['position'],'item_id'=>$bench['id'],'item_quantity'=>1])->exists($db),
            'workshop with a real installed station uses the standard transfer');
    } finally { $tx->rollBack(); }
}
checkMapAttention($db);
checkWorkshopAssembly($db,$flags);
