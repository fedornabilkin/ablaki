<?php
use common\modules\world\models\Command;
use common\modules\world\models\domain\{CharacterAutomation,NpcCanteen,WorldFood,WorldPantry};
use common\modules\world\modules\economy\models\domain\{BudgetDisbursement,EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use WorldInteractionFixture\Clock;
use yii\db\Query;

// Independent high-stock fixture. The real one-seed three-root case resumes after rollback.
(static function () use ($db,$freshUser,$bot,$lot,$tracked,$buy,$yiiRoot) {
    $tx=$db->beginTransaction();
    $at=Clock::$at;
    try {
        $node=(int)NpcCanteen::place($db)['id'];
        $read=static fn($id)=>WorldFood::kitchen($db,$id,$node)['pantry'];
        $wallet=static fn($id)=>Money::parse((string)(new Query())->select('credit')->from('persone')->where(['user_id'=>$id])->scalar($db));
        $call=static function($id,$action,$token,$key=null,$keep=null) use($db,$node) {
            $payload=WorldPantry::input(['action'=>$action,'token'=>$token,'keep'=>$keep],$node);
            return Command::run($id,$key??bin2hex(random_bytes(16)),'world.pantry.action',$payload,
                static fn($op)=>(new WorldPantry($db,$id,$node))->run($payload,$op));
        };
        require_once $yiiRoot.'/console/world-migrations/m270101_190000_dry_pantry.php';
        for ($i=0;$i<2;$i++) (new m270101_190000_dry_pantry(['db'=>$db,'compact'=>true]))->up();
        $db->schema->refresh();
        economyCheck($read($freshUser)['dry']['problem']==='SOURCE_SHORT','two roots cannot make four portions');
        $op=(new Query())->select('operation_id')->from('world_harvest_lot')->where(['inventory_id'=>$lot['id']])->scalar($db);
        $db->createCommand()->update('world_harvest_result',['quantity'=>25],['operation_id'=>$op])->execute();
        $db->createCommand()->update('craft_inventory',['item_quantity'=>23],['id'=>$lot['id']])->execute();
        for ($i=0;$i<8;$i++) $buy();
        $units=$tracked();
        economyCheck(count($units)===10,'ten paid physical roots');
        $budget=(int)(new EconomyHierarchy($db))->accounts($node)['budget']['id'];
        $db->createCommand()->update('economy_account',['amount'=>'300.0000'],['id'=>$budget])->execute();
        (new BudgetDisbursement($db))->wage($budget,$freshUser,Money::parse('200'),CharacterAutomation::operation($db,$freshUser),'wage','Fixture');
        $change=$db->beginTransaction();
        try {
            $db->createCommand()->update('craft_inventory',['item_quantity'=>1],['id'=>$lot['id']])->execute();
            economyCheck($read($freshUser)['dry']['problem']==='FRESH_RESERVE','protect district stock before any conversion');
        } finally { $change->rollBack(); }
        $quote=$read($freshUser)['dry'];
        economyCheck(isset($quote['terms']),'drying enabled after real wages '.($quote['problem']??''));
        $here=static function ($id) use ($db,$node) {
            $row=['node_id'=>$node,'seen_at'=>Clock::$at,'revision'=>1,'walk_world_id'=>null,'walk_arrives_at'=>null];
            $db->createCommand()->upsert('world_presence',['user_id'=>$id]+$row,$row)->execute();
        };
        $here($freshUser);
        require __DIR__.'/community-pantry.php';
        require __DIR__.'/pantry-cargo.php';
        $begin=$call($freshUser,'dry',$quote['terms']);
        economyReject(fn()=>$call($freshUser,'finish',$begin['operation_id']),'PANTRY_WAIT');
        $call($freshUser,'cancel',$begin['operation_id']);
        economyCheck($tracked()===$units,'cancelled drying keeps ten receipts and all stock');
        $start=$call($freshUser,'dry',$quote['terms']);
        $change=$db->beginTransaction();
        try {
            Clock::$at+=181;
            $db->createCommand()->update("world_presence",["revision"=>2],["user_id"=>$freshUser])->execute();
            economyReject(fn()=>$call($freshUser,"finish",$start["operation_id"]),"PANTRY_CHANGED");
            economyCheck($tracked()===$units,"leaving the kitchen invalidates the job before spending");
        } finally { $change->rollBack();Clock::$at=$at; }
        Clock::$at+=181;
        $key=bin2hex(random_bytes(16));
        $cash=$wallet($freshUser);
        $change=$db->beginTransaction();
        try {
            $db->createCommand()->update('persone',['credit'=>'30.9999'],['user_id'=>$freshUser])->execute();
            economyCheck($call($freshUser,'cancel',$start['operation_id'])['pantry_action']==='cancel'
                && $read($freshUser)['dry']['problem']==='PROTECTED_CASH','cannot consume the three-meal and seven-credit buffer');
        } finally { $change->rollBack(); }
        $receipt=$call($freshUser,'finish',$start['operation_id'],$key);
        $portion=(new Query())->from('world_pantry_portion');
        economyCheck($receipt===$call($freshUser,'finish',$start['operation_id'],$key) && $receipt['quantity']===4
            && !$tracked() && (int)(new Query())->from('world_pantry_input')->count('*',$db)===10
            && $cash->compare($wallet($freshUser))===0 && (int)$portion->count('*',$db)===4
            && Money::parse((string)$portion->sum('cost',$db))->decimal()===$quote['price'],'one conversion, four physical servings, no second charge');
        require __DIR__.'/district-freight.php';
        require __DIR__.'/district-aid.php';
        require __DIR__.'/estate-cycle.php';
        $first=$read($freshUser)['first'];
        $buyer=(int)(new Query())->from('world_membership')->select('user_id')->where(['<>','user_id',$freshUser])->orderBy('id')->scalar($db);
        $here($buyer);
        economyReject(fn()=>$call($buyer,'eat',$first['token']),'PANTRY_CHANGED');
        $call($freshUser,'list',$first['token'],null,3);
        $offer=$read($buyer)['offer'];
        economyCheck(!$read($freshUser)['offer'] && $offer['expires_at']===$first['expires_at'],'a cook cannot trade with themselves');
        $pending=$call($buyer,'buy',$offer['token']);
        $call($freshUser,'withdraw',$offer['token']);
        Clock::$at+=121;
        economyReject(fn()=>$call($buyer,'finish',$pending['operation_id']),'PANTRY_CHANGED');
        $call($buyer,'cancel',$pending['operation_id']);
        $call($freshUser,'list',$read($freshUser)['first']['token'],null,3);
        $new=$read($buyer)['offer'];
        economyReject(fn()=>$call($buyer,'buy',$offer['token']),'PANTRY_CHANGED');
        $pending=$call($buyer,'buy',$new['token']);
        $before=$wallet($buyer);
        Clock::$at+=121;
        $key=bin2hex(random_bytes(16));
        $finish=static fn()=>$call($buyer,'finish',$pending['operation_id'],$key);
        $paid=$finish();
        $amount=Money::parse($new['price']);
        economyCheck($paid===$finish() && $amount->decimal()===$paid['paid_cr']
            && $wallet($buyer)->compare($before->subtract($amount))===0
            && $wallet($freshUser)->compare($cash->add($amount))===0 && !$read($buyer)['offer']
            && $read($freshUser)['count']===3 && $read($buyer)['count']===1 && $read($buyer)['first']['expires_at']===$first['expires_at']
            && (int)$portion->count('*',$db)===4,'one local sale keeps cost, unique portion and original expiry across replay');
        economyReject(fn()=>$call($freshUser,'list',$read($freshUser)['first']['token'],null,3),'PANTRY_CHANGED');
        $change=$db->beginTransaction();
        try {
            $db->createCommand()->update('world_pantry_portion',['expires'=>Clock::$at+20],['ordinal'=>3])->execute();
            $op=CharacterAutomation::operation($db,$freshUser);
            $planner=new \common\modules\world\models\domain\AutomationFood($db,$freshUser,$op);
            $auto=$planner->buyMeal(WorldFood::state($db,$freshUser));
            economyCheck($auto[0]==='eating' && (int)(new Query())->select('ordinal')->from('world_pantry_portion')
                ->where(['used_op'=>$op])->scalar($db)===3 && $read($freshUser)['count']===2,
                'automatic meal consumes the earliest expiry without another purchase');
        } finally { $change->rollBack(); }
        $mealKey=bin2hex(random_bytes(16));
        $readToken=$read($freshUser)['first']['token'];
        $eat=$call($freshUser,'eat',$readToken,$mealKey);
        economyCheck($eat===$call($freshUser,'eat',$readToken,$mealKey) && $read($freshUser)['count']===2
            && $eat['consumed_quantity']===1,'eating debits only one physical serving');
        economyReject(fn()=>$call($freshUser,'eat',$read($freshUser)['first']['token']),'MEAL_UNAVAILABLE');
        Clock::$at=$first['expires_at'];
        economyCheck($read($freshUser)['count']===0 && !$read($buyer)['first'],'at expiry neither buyer nor cook can spend the lot');
    } finally { Clock::$at=$at; $tx->rollBack(); $db->schema->refresh(); }
})();
