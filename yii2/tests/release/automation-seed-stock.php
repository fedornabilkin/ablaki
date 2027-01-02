<?php
use WorldInteractionFixture\Clock;
use yii\db\Query;

// A hungry worker has water and an empty garden. The seed is in their own
// mini-store. No offer, payment, recipe modification or extra seed is needed.
(static function () use ($db,$tick,$freshUser,$mini,$backpack,$presence) {
    $save = $db->beginTransaction();
    $before = Clock::$at;
    try {
        $seed = (int)(new Query())->select('id')->from('craft_item')->where(['code'=>'world-carrot-seed'])->scalar($db);
        $warehouse = (int)(new Query())->select('id')->from('craft_storage')->where(['node_id'=>$mini->id,'kind'=>'stockpile'])->scalar($db);
        $rows = (new Query())->from('craft_inventory')->where(['user_id'=>$freshUser,'item_id'=>$seed]);
        $stock = static fn($id)=>(int)(clone $rows)->andWhere(['storage_id'=>$id])->sum('item_quantity',$db);
        $moved = $db->createCommand()->update('craft_inventory',['storage_id'=>$warehouse,'slot'=>1,'item_quantity'=>2],
            ['storage_id'=>$backpack['id'],'user_id'=>$freshUser,'item_id'=>$seed])->execute();
        economyCheck($moved===1 && $stock($warehouse)===2 && $stock($backpack['id'])===0,'both seeds are in one real warehouse stack');
        $payments = static fn()=>(int)(new Query())->from('economy_transfer')->where(['source_user_id'=>$freshUser])->count('*',$db);
        $prior=$payments();
        Clock::$at+=31;
        $phase=$tick()['phase'];
        $trip=$presence->current($freshUser)['journey'];
        economyCheck($phase==='food_travel' && $trip && $stock($warehouse)===2 && $payments()===$prior,
            'a hungry worker walks for the missing seed without taking it at a distance, got '.$phase);
        $advance=static function () use ($presence,$freshUser,$tick) {
            for ($i=0;$i<10;$i++) {
                $trip=$presence->current($freshUser)['journey'];
                Clock::$at=max(Clock::$at+31,($trip['arrives_at']??0)+1);
                $phase=$tick()['phase'];
                if (!in_array($phase,['food_travel','travel'],true)) return $phase;
            }
            return 'loop';
        };
        $lost=$db->beginTransaction();
        $departure=Clock::$at;
        try {
            $db->createCommand()->update('craft_inventory',['item_id'=>null,'item_quantity'=>0,'slot'=>null],
                ['storage_id'=>$warehouse,'item_id'=>$seed])->execute();
            economyCheck($advance()!=='fetch_harvest' && $stock($backpack['id'])===0 && $payments()===$prior,
                'an empty seed stack after arrival gives neither an item nor a charge');
        } finally { $lost->rollBack();Clock::$at=$departure; }
        $arrived=$advance();
        economyCheck($arrived==='fetch_harvest' && $stock($warehouse)===1 && $stock($backpack['id'])===1 && $payments()===$prior,
            'one actual seed moves once at arrival, got '.$arrived);
        economyCheck($advance()==='dig' && $advance()==='sow' && $stock($warehouse)===1 && !$stock($backpack['id']),
            'one planting spends the collected seed and leaves the rest');
    } finally { $save->rollBack(); Clock::$at=$before; }
})();
