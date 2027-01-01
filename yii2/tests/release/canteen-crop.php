<?php
use common\modules\world\models\Command;
use common\modules\world\models\domain\WorldFood;
use common\modules\world\models\domain\NpcCanteen;
use WorldInteractionFixture\Clock;
use yii\db\Query;

// Isolate the one-seed route from the parallel sale and expiry fixtures.
(static function () use ($db,$bot,$bag,$store,$carrot,$step,$presence,$start,$world,$freshUser,$node,$lots,$menu,$yiiRoot,$policy) {
    $trial=$db->beginTransaction();
    $now=Clock::$at;
    try {
        $garden = (int)(new Query())->select('id')->from('world_node')->where(['code'=>'npc-bot-garden'])->scalar($db);
        $gardenAccount=(int)(new \common\modules\world\modules\economy\models\domain\EconomyHierarchy($db))->accounts($garden)['budget']['id'];
        $db->createCommand()->update('economy_account',['amount'=>'100.0000'],['id'=>$gardenAccount])->execute();
        $seed=(new Query())->from('craft_item')->where(['code'=>'world-carrot-seed'])->one($db);
        $seeds = static fn()=>(int)(new Query())->from('craft_inventory')->where(['storage_id'=>$bag['id'],'item_id'=>$seed['id']])->sum('item_quantity',$db);
        if ($seeds()>1) $store->move($bot,$seed,1-$seeds());
        $tally = static fn()=>(int)(new Query())->from('craft_inventory')->where(['user_id'=>$bot,'item_id'=>$carrot['id']])->sum('item_quantity',$db);
        $db->createCommand()->update('world_night_policy',['activated_at'=>$start+86400],['world_id'=>$world])->execute();

        economyCheck($seeds()===1 && !$tally(),'one existing operator seed, no roots');
        $phases=[];
        for ($i=0;$i<29;$i++) {
            $phase=$step();
            $phases[]=$phase;
            $trip=$presence->current($bot)['journey'];
            $cycle=(new Query())->from('world_crop_cycle')->where(['owner_user_id'=>$bot,'closed_at'=>null])->one($db);
            if ($phase==='harvest') {
                economyCheck($tally()===3 && !$seeds(),'one actual harvest yields three roots');
                require __DIR__.'/pantry-purchase.php';
            }
            if ($phase==='make_seeds') economyCheck($tally()===2 && $seeds()===2,'one root becomes two actual seeds');
            if ($phase==='stock_kitchen' || $phase==='none') break;
            Clock::$at = ($trip['arrives_at'] ?? Clock::$at)+31;
            if ($cycle && $phase==='water') Clock::$at=max(Clock::$at,min((int)$cycle['ready_at'],(int)($cycle['water_due_at']??PHP_INT_MAX)));
        }
        economyCheck(end($phases)==='stock_kitchen' && in_array('harvest',$phases,true) && in_array('make_seeds',$phases,true)
            && $tally()===0 && $seeds()===2 && $menu()['servings']['available']===1,
            'two remaining roots reach the cookfire and then the counter '.implode(',',$phases));
        $stock=$menu();
        $terms=['unit_price'=>$stock['offer']['unit_price'],'starts_at'=>$stock['meal']['current']['starts_at']];
        $revision=$stock['health']['revision'];
        $buy=static fn($key)=>Command::run($freshUser,$key,'world.food.consume',['code'=>NpcCanteen::DISH,'kitchen_node_id'=>$node,'health_revision'=>$revision,'purchase'=>$terms],
            static fn($op)=>WorldFood::consume($db,$freshUser,NpcCanteen::DISH,$revision,$op,$node,$terms));
        $wallet=static fn()=>(float)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db);
        $balance=$wallet();
        $key=bin2hex(random_bytes(16));
        $kitchenAccount=(int)(new \common\modules\world\modules\economy\models\domain\EconomyHierarchy($db))->accounts($node)['budget']['id'];
        $db->createCommand()->update('economy_account',['amount'=>'200.0000'],['id'=>$kitchenAccount])->execute();
        $first=$buy($key);
        economyCheck($first===$buy($key) && $wallet()===$balance-8 && !$menu()['offer'] && $lots->one($db)['state']==='eaten',
            'the grown serving sells exactly once to another person');
        for ($i=0;$i<12;$i++) {
            Clock::$at=($presence->current($bot)['journey']['arrives_at'] ?? Clock::$at)+31;
            $again=$step();
            if ($again==='sow') break;
        }
        economyCheck($again==='sow' && $seeds()===1 && $tally()===0 && (new Query())->from('world_crop_cycle')
            ->where(['closed_at'=>null,'owner_user_id'=>$bot])->exists($db),'next sowing uses the saved seed and leaves one');
        require __DIR__.'/canteen-trip.php';
    } finally { Clock::$at=$now; $trial->rollBack(); $db->schema->refresh(); }
})();
