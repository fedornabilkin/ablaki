<?php
use common\modules\world\models\domain\{CanteenFund,CharacterAutomation,NpcCanteen,WorldFood};
use common\modules\world\modules\economy\models\domain\BudgetSpending;
use common\modules\world\modules\economy\value\Money;
use WorldInteractionFixture\Clock;
use yii\db\Query;

(static function () use ($db,$yiiRoot,$budget,$node,$freshUser,$bot,$read,$call,$wallet,$tracked,$lot) {
    $tx=$db->beginTransaction();
    $at=Clock::$at;
    try {
        require_once $yiiRoot.'/console/world-migrations/m270101_200000_canteen_reserve.php';
        for ($i=0;$i<2;$i++) (new m270101_200000_canteen_reserve(['db'=>$db,'compact'=>true]))->up();
        $db->schema->refresh();
        $menu=static fn()=>$read($freshUser)['reserve'];
        economyCheck($menu()['liquid']==='0.0000' && !$menu()['order'],'no order from an opening balance');
        // Isolate fulfilment against a backed opening commitment. Funding is exercised by canteen-lots.
        $place=NpcCanteen::place($db);
        $spend=new BudgetSpending($db);
        $op=CharacterAutomation::operation($db,$bot);
        $hold=$spend->reserve($budget,Money::parse('5'),'Fixture',$op);
        $db->createCommand()->insert(CanteenFund::ENTRY,['world_id'=>$place['root_id'],'node_id'=>$node,
            'account_id'=>$budget,'operation'=>$op,'kind'=>'fund','amount'=>'5','liquid'=>'5','commitment'=>$hold,
            'advance'=>0,'roots'=>0,'created_at'=>Clock::$at])->execute();
        $order=$menu()['order'];
        economyCheck($order && !$read($bot)['reserve']['order'],'only a real dated pair at an independent seller');
        $loss=$db->beginTransaction();
        try {
            $db->createCommand()->update('craft_inventory',['item_quantity'=>1],['id'=>$lot['id']])->execute();
            economyReject(fn()=>$call($freshUser,'deliver',$order['token']),'PANTRY_CHANGED');
        } finally { $loss->rollBack(); }
        $key=bin2hex(random_bytes(16));
        $deliver=static fn()=>$call($freshUser,'deliver',$order['token'],$key);
        $money=$wallet($freshUser);
        $free=$spend->available($budget);
        $price=Money::parse($order['price']);
        $trial=$db->beginTransaction();
        try { $deliver(); } finally { $trial->rollBack(); }
        economyCheck(count($tracked())===10 && $wallet($freshUser)->compare($money)===0,'rollback restores both units and seller');
        $paid=$deliver();
        $meal=$menu()['meal'];
        economyCheck($paid===$deliver() && count($tracked())===8 && $meal['price']===$order['price']
            && $meal['expires_at']===$order['expires_at'] && $wallet($freshUser)->compare($money->add($price))===0
            && $free->compare($spend->available($budget))===0,'two paid units delivered and reimbursed once with original age');
        economyReject(fn()=>$call($freshUser,'deliver',$order['token']),'PANTRY_CHANGED');
        economyCheck(!$read($bot)['reserve']['meal'],'operator cannot buy their own stock');
        $loss=$db->beginTransaction();
        try {
            Clock::$at=$meal['expires_at'];
            economyCheck(!$menu()['meal'],'expired goods immediately unavailable');
            CanteenFund::open($db,$place)->expire(true);
            CanteenFund::open($db,$place)->expire(true);
            economyCheck((int)(new Query())->from(CanteenFund::ENTRY)->where(['kind'=>'loss'])->count('*',$db)===1,'one write-off without refund');
        } finally { Clock::$at=$at; $loss->rollBack(); }
        $db->createCommand()->delete('world_health_event',['user_id'=>$freshUser])->execute();
        $db->createCommand()->update('world_player_health',['hp'=>51],['user_id'=>$freshUser])->execute();
        for ($i=0;$i<24 && !WorldFood::mealWindow(null,$db)['current'];$i++) Clock::$at+=3600;
        $auto=$db->beginTransaction();
        try {
            $planner=new \common\modules\world\models\domain\AutomationFood($db,$freshUser,CharacterAutomation::operation($db,$freshUser));
            $state=WorldFood::state($db,$freshUser);
            economyCheck($planner->buyMeal($state)===['buy_meal',$node] && !$menu()['meal']
                && $wallet($freshUser)->compare($money)===0 && $planner->buyMeal($state)===null,
                'autonomous food planner serves once at the kitchen when ordinary meals are out');
        } finally { $auto->rollBack(); }
        $key=bin2hex(random_bytes(16));
        $serve=static fn()=>$call($freshUser,'serve',$meal['token'],$key);
        $ate=$serve();
        economyCheck($ate===$serve() && $ate['consumed_quantity']===1 && !$menu()['meal'] && $menu()['roots']===0
            && $menu()['liquid']==='5.0000' && $wallet($freshUser)->compare($money)===0
            && $free->compare($spend->available($budget))===0,'one serving, full return to hold, no levy or second income');
        economyReject(fn()=>$call($freshUser,'serve',$meal['token']),'PANTRY_CHANGED');
    } finally { Clock::$at=$at; $tx->rollBack(); $db->schema->refresh(); }
})();
