<?php
use common\modules\world\models\domain\{WorldPresence,CharacterAutomation};
use common\modules\world\modules\craft\models\domain\ProductionReservations;
use WorldInteractionFixture\Clock;
use yii\db\Query;

(static function () use ($db,$yiiRoot,$freshUser,$node,$tracked,$wallet,$units,$quote,$read,$call) {
    $tx=$db->beginTransaction();
    $at=Clock::$at;
    try {
        require_once $yiiRoot.'/console/world-migrations/m270101_210000_drying_cargo.php';
        for ($i=0;$i<2;$i++) (new m270101_210000_drying_cargo(['db'=>$db,'compact'=>true]))->up();
        $db->schema->refresh();
        $cash=$wallet($freshUser);
        $from=(int)(new Query())->from('world_node')->select('id')->where(['code'=>'npc-bot-inn'])->scalar($db);
        $db->createCommand()->update('world_presence',['node_id'=>$from],['user_id'=>$freshUser])->execute();
        $menu=static fn()=>$read($freshUser);
        economyCheck($menu()["dry"]["problem"]==="NO_ROUTE","no direct walk through an unexplored yard");
        $from=(int)(new Query())->from("world_node")->select("parent_id")->where(["id"=>$node])->scalar($db);
        $db->createCommand()->update("world_presence",["node_id"=>$from],["user_id"=>$freshUser])->execute();
        $offer=$menu()['cargo']??null;
        economyCheck($offer && $offer['seconds']>0 && $offer['price']===$quote['price'],'paid cargo has a real route and unchanged price');
        $key=bin2hex(random_bytes(16));
        $start=$call($freshUser,'carry',$offer['token'],$key);
        economyCheck($start===$call($freshUser,'carry',$offer['token'],$key),'one departure across request replay');
        economyReject(fn()=>$call($freshUser,'carry',$offer['token']),'PANTRY_CHANGED');
        $token=$start['operation_id'];
        $transit=$menu()['cargo'];
        $inventory=(int)$units[0]['active_inventory'];
        $hold=new ProductionReservations($db);
        economyCheck($transit['token']===$token && $transit['state']==='walking' && $hold->quantity($inventory)>0,
            'restart sees the same reserved cargo');
        economyReject(fn()=>$hold->assertWrite($inventory,['item_quantity'=>0]),'INVENTORY_RESERVED');
        $sub=$db->beginTransaction();
        try {
            Clock::$at=$transit['expires_at'];
            economyCheck(!$tracked() && !$hold->quantity($inventory) && !$menu()['cargo'],'expiry never renews or permanently locks a lot');
        } finally { $sub->rollBack();Clock::$at=$at; }
        $sub=$db->beginTransaction();
        try {
            $call($freshUser,'cancel',$token);
            economyCheck(!$hold->quantity($inventory) && $tracked()===$units,'cancel releases original lots without replacement');
            economyReject(fn()=>$call($freshUser,'cancel',$token),'PANTRY_CHANGED');
        } finally { $sub->rollBack(); }
        $sub=$db->beginTransaction();
        try {
            $walk=new WorldPresence($db);
            $walk->visit($freshUser,$from,$walk->current($freshUser)['revision'],false,false,CharacterAutomation::operation($db,$freshUser));
            economyCheck(!$hold->quantity($inventory) && $tracked()===$units,'reroute releases only the holds');
        } finally { $sub->rollBack(); }
        Clock::$at=$transit['arrives_at'];
        $arrived=$menu();
        economyCheck($arrived['cargo']['state']==='arrived' && $arrived['dry']['terms']!==$quote['terms'],'arrival needs explicit renewed confirmation');
        economyReject(fn()=>$call($freshUser,'dry',$quote['terms']),'PANTRY_CHANGED');
        $dry=$call($freshUser,'dry',$arrived['dry']['terms']);
        Clock::$at+=181;
        $key=bin2hex(random_bytes(16));
        $receipt=$call($freshUser,'finish',$dry['operation_id'],$key);
        economyCheck($receipt===$call($freshUser,'finish',$dry['operation_id'],$key) && $receipt['quantity']===4
            && !$tracked() && !$hold->quantity($inventory) && $cash->compare($wallet($freshUser))===0,
            'delivered ten paid roots become four portions exactly once without a second debit');
    } finally { $tx->rollBack();$db->schema->refresh();Clock::$at=$at; }
})();
