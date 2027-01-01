<?php
use common\modules\world\models\{Command,WorldTime};
use common\modules\world\models\domain\{CanteenSupply,CharacterAutomation,NpcCanteen,NpcElixirSupply,WorldFood,WorldPresence};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory,CraftStorage};
use WorldInteractionFixture\Clock;
use yii\db\Query;

(static function () use ($db,$yiiRoot,$freshUser,$bot,$world,$policy,$start) {
    require_once $yiiRoot.'/console/world-migrations/m270101_160000_canteen_lots.php';
    $test = $db->beginTransaction();
    $old = Clock::$at;
    try {
        Clock::$at = $start;
        $db->createCommand()->update('world_node',['settings_json'=>'{}'],['id'=>$world])->execute();
        $migrate = static function () use ($db) {
            (new m270101_160000_canteen_lots(['db'=>$db]))->up();
            $db->schema->refresh();
        };
        require_once $yiiRoot.'/console/world-migrations/m261202_050000_unified_object_budget.php';
        (new m261202_050000_unified_object_budget(['db'=>$db,'compact'=>true]))->up();
        $migrate();
        (new NpcElixirSupply($db))->enroll($policy,$start-600);
        $node = (int)NpcCanteen::place($db)['id'];
        $menu = static fn()=>WorldFood::kitchen($db,$freshUser,$node);
        $db->createCommand()->delete('world_health_event',['user_id'=>$freshUser])->execute();
        $db->createCommand()->update('world_player_health',['hp'=>50],['user_id'=>$freshUser])->execute();
        economyCheck($menu()['offer']===null && $menu()['servings']['available']===0,'a published price alone cannot serve a meal');
        $store = new CraftStorage($db);
        $store->operationId = CharacterAutomation::operation($db,$bot);
        $bag = (new CanonicalInventory($store))->backpack($bot);
        $carrot = (new Query())->from('craft_item')->where(['code'=>'world-carrot'])->one($db);
        $roots = static fn()=>(int)(new Query())->from('craft_inventory')->where(['storage_id'=>$bag['id'],'item_id'=>$carrot['id']])->sum('item_quantity',$db);
        $db->createCommand()->update('user',['latest_activity'=>\common\services\user\UserActivity::date($start-1000)],['id'=>$bot])->execute();
        $step = static function () use ($db,$world,$bot) {
            $engine = new CharacterAutomation($db);
            $engine->perform(['world'=>$world,'user'=>$bot],['owner_user_id'=>$bot]);
            return $engine->view($bot)['phase'];
        };
        $lots = (new Query())->from(CanteenSupply::TABLE);
        $presence = new WorldPresence($db);
        require __DIR__."/canteen-resume.php";
        require __DIR__.'/canteen-crop.php';
        $store->move($bot,$carrot,6);
        $before = $roots();
        $phases = [];
        for ($i=0;$i<12;$i++) {
            $phase=$step();
            $phases[]=$phase;
            if ($phase==='stock_kitchen' || $phase==='none') break;
            economyCheck(!$menu()['offer'],'a carried dish cannot be sold remotely');
            $trip=$presence->current($bot)['journey'];
            Clock::$at = ($trip['arrives_at'] ?? Clock::$at)+30;
        }
        economyCheck(in_array('food_travel',$phases,true) && in_array('cook',$phases,true) && end($phases)==='stock_kitchen'
            && $roots()===$before-2 && (int)$lots->count('*',$db)===1,'courier walks from the fire with one cooked serving and spends two actual roots '.implode(',',$phases));
        $migrate();
        $stock=$menu();
        $lot=$lots->one($db);
        economyCheck($stock['servings']['available']===1 && $stock['servings']['expires_at']===(int)$lot['cooked_at']+259200
            && !WorldFood::kitchen($db,$bot,$node)['offer'],'reinstall preserves age, real stock and no self trade');
        $expire=$db->beginTransaction();
        $now=Clock::$at;
        try {
            Clock::$at=$stock['servings']['expires_at'];
            economyCheck(!$menu()['offer'],'expiry prevents consumption even before maintenance');
            (new CanteenSupply($db))->expire($world);
            economyCheck($lots->one($db)['state']==='spoiled','maintenance accounts for spoilage');
        } finally { Clock::$at=$now; $expire->rollBack(); }
        $terms=['unit_price'=>$stock['offer']['unit_price'],'starts_at'=>$stock['meal']['current']['starts_at']];
        $revision=$stock['health']['revision'];
        $buy=static fn($key)=>Command::run($freshUser,$key,'world.food.consume',['code'=>NpcCanteen::DISH,'kitchen_node_id'=>$node,'health_revision'=>$revision,'purchase'=>$terms],
            static fn($op)=>WorldFood::consume($db,$freshUser,NpcCanteen::DISH,$revision,$op,$node,$terms));
        $wallet=static fn()=>(float)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db);
        $balance=$wallet();
        $key=bin2hex(random_bytes(16));
        $id=(int)(new \common\modules\world\modules\economy\models\domain\EconomyHierarchy($db))->accounts($node)['budget']['id'];
        $holds=(new Query())->from('world_canteen_freight');
        $reserved=static fn()=>(float)(new Query())->select('reserved')->from('economy_account')->where(['id'=>$id])->scalar($db);
        $db->createCommand()->update('economy_account',['amount'=>'0.0000','reserved'=>'0.0000'],['id'=>$id])->execute();
        $abort=$db->beginTransaction();
        try { $buy($key); economyCheck(!$holds->exists($db),"no unfunded delivery at the expense of working capital"); } finally { $abort->rollBack(); }
        economyCheck($wallet()===$balance && $menu()['servings']['available']===1,'cancelled transaction restores portion and wallet');
        $db->createCommand()->update('economy_account',['amount'=>'200.0000'],['id'=>$id])->execute();
        $check=$db->beginTransaction();
        try {
            require_once $yiiRoot.'/console/world-migrations/m270101_200000_canteen_reserve.php';
            (new m270101_200000_canteen_reserve(['db'=>$db,'compact'=>true]))->up();
            $db->schema->refresh();
            $db->createCommand()->update('economy_account',['amount'=>'1000.0000'],['id'=>$id])->execute();
            $entry=(new Query())->from('world_reserve_entry');
            $one=$buy($key);
            $row=$entry->one($db);
            $receipt=$lots->one($db);
            \common\modules\world\models\domain\CanteenFund::open($db,NpcCanteen::place($db))
                ->fund((int)$receipt['transfer_id'],$receipt['sale_op']);
            economyCheck($one===$buy($key) && $wallet()===$balance-8 && $reserved()===1.572
                && (int)$entry->count('*',$db)===1 && (float)$row['liquid']===0.072
                && (int)$row['transfer_id']===(int)$receipt['transfer_id'],'one net receipt funds separate freight and district holds, no replay');
        } finally { $check->rollBack(); $db->schema->refresh(); }
        $paid=$buy($key);
        $receipt=$lots->one($db);
        economyCheck($buy($key)===$paid && $wallet()===$balance-8 && !$menu()['offer'] && (int)$receipt['remaining']===0
            && $receipt['state']==='eaten' && $paid['serving']['quantity']===1 && (int)(new Query())->from('economy_transfer')
            ->where(['kind'=>'meal_purchase','operation_id'=>$receipt['sale_op'],'id'=>$receipt['transfer_id']])->count('*',$db)===1,
            'a paid physical serving has one debit, consumption and immutable replay receipt');
        $hold=$holds->one($db);
        economyCheck((int)$holds->count('*',$db)===1 && (int)$hold['source_transfer']===(int)$receipt['transfer_id']
            && $reserved()===1.5 && $reserved()<=(float)$receipt['net_cr'],'one delivery hold from a new sale without charging the customer again');
        require __DIR__."/canteen-reserve.php";
        Clock::$at=(int)$hold['expires_game_at'];
        $supply=new CanteenSupply($db);
        $supply->expire($world); $supply->expire($world);
        economyCheck($reserved()===0.0 && $holds->one($db)['state']==='expired' && $balance-8===$wallet(),
            'unclaimed hold expires once without a wage');
    } finally { Clock::$at=$old; $test->rollBack(); $db->schema->refresh(); }
})();
