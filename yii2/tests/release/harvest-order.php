<?php
use common\modules\world\models\domain\{CharacterAutomation,GardenHarvest};
use WorldInteractionFixture\Clock;
use yii\db\Query;

// Check extraction through the standard storage operation. Revert only this fixture.
(static function () use ($db,$mini,$freshUser,$backpack,$flags) {
    $save = $db->beginTransaction();
    $at = Clock::$at;
    try {
        $harvest = new GardenHarvest($db,$flags);
        $stack=(new Query())->from(['i'=>'craft_inventory'])->select('i.*')
            ->innerJoin(['s'=>'craft_storage'],'s.id=i.storage_id')
            ->innerJoin(['l'=>'world_harvest_lot'],'l.inventory_id=i.id')
            ->where(['s.node_id'=>$mini->id,'s.kind'=>'stockpile','i.user_id'=>$freshUser])->one($db);
        economyCheck((bool)$stack, 'harvest delivers a real stack before automatic collection');
        $item=(new Query())->from('craft_item')->where(['id'=>$stack['item_id']])->one($db);
        $remaining=static fn()=> (int)(new Query())->from('craft_inventory')
            ->where(['storage_id'=>$backpack['id'],'item_id'=>$item['id']])->sum('item_quantity',$db);
        $before=$remaining();
        $op = CharacterAutomation::operation($db,$freshUser,(int)$mini->id);
        $old=$stack;
        unset($old['id']);
        $old['slot']=((int)$stack['slot']===1 ? 2 : 1);
        $old['item_quantity']=10;
        $db->createCommand()->insert('craft_inventory',$old)->execute();
        $id=(int)$db->getLastInsertID();
        $db->createCommand()->insert('world_harvest_lot',['inventory_id'=>$id,'harvested_at'=>$at-GardenHarvest::FRESH_SECONDS+1,'operation_id'=>$op])->execute();
        $options=static fn()=> $harvest->supplyLots($freshUser,[$item['code']],false);
        $first=$options();
        economyCheck($first[0]['id']===$id && $first[0]['available']===10 && $id>$stack['id'], 'FEFO precedes inventory ID before the deadline');
        Clock::$at++;
        economyCheck($options()[0]['available']===7 && $remaining()===$before,'expiry projection counts the existing loss once without changing inventory');
        economyReject(fn()=>$harvest->withdraw($freshUser,(int)$mini->id,$id,10,$op),'HARVEST_QUANTITY_CHANGED');
        $harvest->withdraw($freshUser,(int)$mini->id,$id,7,$op);
        economyCheck($remaining()===$before+7 && $options()[0]['id']===(int)$stack['id'],'one physical collection with the existing spoilage loss and the fresher lot intact');
    } finally { Clock::$at=$at; $save->rollBack(); }
})();
