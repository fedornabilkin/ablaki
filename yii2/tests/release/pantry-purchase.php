<?php
use common\modules\world\models\domain\{CharacterAutomation, GardenHarvest, HarvestPurchase, PaidCropJournal, WorldFlags};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftInventory, CraftStorage, ProductionReservations};
use WorldInteractionFixture\Clock;
use yii\db\Query;

// Buy two roots from the just harvested batch, then roll the entire branch
// back so the ordinary cook, serving and replanting test remains unchanged.
(static function () use ($db, $world, $freshUser, $bot, $carrot, $tally, $yiiRoot) {
    $trial=$db->beginTransaction();
    $now=Clock::$at;
    try {
        require_once $yiiRoot.'/console/world-migrations/m261106_210000_world_npc_funding.php';
        (new m261106_210000_world_npc_funding(['db'=>$db,'compact'=>true]))->up();
        $db->schema->refresh();
        require_once $yiiRoot.'/console/world-migrations/m270101_180000_paid_root_units.php';
        for ($i=0;$i<2;$i++) (new m270101_180000_paid_root_units(['db'=>$db,'compact'=>true]))->up();
        $db->schema->refresh();
        $lot=(new Query())->select(['i.id','s.node_id'])->from(['i'=>'craft_inventory'])
            ->innerJoin(['s'=>'craft_storage'],'s.id=i.storage_id')
            ->innerJoin(['h'=>'world_harvest_lot'],'h.inventory_id=i.id')
            ->where(['i.item_id'=>$carrot['id'],'i.user_id'=>$bot,'i.item_quantity'=>3])->one($db);
        $shop=new GardenHarvest($db,new WorldFlags($db,Yii::$app->getModule('world')));
        $store=new CraftStorage($db);
        $pack=(new CanonicalInventory($store))->backpack($freshUser);
        $before=(int)(new Query())->from('craft_inventory')->where(['storage_id'=>$pack['id'],'item_id'=>$carrot['id']])->sum('item_quantity',$db);
        $buy=static function () use ($db,$freshUser,$shop,$lot) {
            $op=CharacterAutomation::operation($db,$freshUser);
            $shop->buy($freshUser,(int)$lot['node_id'],(int)$lot['id'],1,$op);
            return $op;
        };
        $batch=static fn($ops)=>HarvestPurchase::readBatch($db,$world,$freshUser,$ops);
        $tracked=static fn()=>PaidCropJournal::current($db,$world,$freshUser,(int)$pack['id']);
        economyCheck(!$tracked(),'additive journal leaves previous inventory unclaimed');
        $first=$buy();
        $next=$buy();
        $joint=$batch([$first,$next]);
        economyCheck((int)(new Query())->from('world_npc_revenue')->where(['buyer_id'=>$freshUser,
            'operation_id'=>[$first,$next],'node_id'=>$lot['node_id']])->count('*',$db)===2,
            'two settled purchases enter the existing NPC sale ledger once each');
        economyCheck(count($joint??[])===2 && $tally()===1 && $joint[0]['receipt']!==$joint[1]['receipt']
            && $joint[0]['stacks'][0]['inventory_id']===$joint[1]['stacks'][0]['inventory_id']
            && $joint[0]['stacks'][0]['on_hand']===$before+2
            && $joint[0]['stacks'][0]['movement']!==$joint[1]['stacks'][0]['movement']
            && !$batch([$first]) && !$batch([$next])[0]['isolated'] && !$batch([$next,$next]),
            'two paid roots merge with separate receipts and one physical quantity');
        $units=$tracked();
        require __DIR__.'/pantry-cycle.php';
        economyCheck(count($units)===2 && array_column($units,'transfer_id')===array_column($joint,'receipt')
            && !PaidCropJournal::current($db,$world,$bot,(int)$pack['id']),'two new receipts only for their actual buyer');
        $split=$db->beginTransaction();
        try {
            $row=(int)$units[0]['active_inventory'];
            $inv=new CanonicalInventory($store);
            $place=(int)(new Query())->select('slot')->from('craft_inventory')->where(['id'=>$row])->scalar($db);
            $used=(new Query())->select('slot')->from('craft_inventory')->where(['storage_id'=>$pack['id']])
                ->andWhere(['>','item_quantity',0])->column($db);
            $active=(new CraftInventory($store))->capacity($freshUser)['active_slots'];
            $free=array_diff(range(1,$active),$used);
            if (!$free) {
                // This fixture also exercises a completely occupied backpack.
                // Verify the rejection before isolating the spare-slot branch.
                try {
                    $inv->transfer($freshUser,$row,(int)$pack['id'],$active+1,1);
                    throw new RuntimeException('Unexpected transfer past capacity.');
                } catch (\yii\web\ConflictHttpException $e) {
                    economyCheck($tracked()===$units,'closed slot leaves the paid units intact');
                }
                $db->createCommand()->update('craft_capacity',['permanent_slots'=>CraftInventory::LIMIT],['user_id'=>$freshUser])->execute();
                $free=array_diff(range(1,CraftInventory::LIMIT),$used);
            }
            if (!$free) throw new RuntimeException('Synthetic buyer has no spare test slot.');
            $slot=min($free);
            $store->operationId=CharacterAutomation::operation($db,$freshUser);
            $hold=$db->beginTransaction();
            try {
                $order=['owner_user_id'=>$freshUser,'operation_id'=>$store->operationId];
                $db->createCommand()->insert('production_order',$order+[
                    'actor_id'=>(new Query())->select('id')->from('game_actor')->where(['user_id'=>$freshUser,'kind'=>'player'])->scalar($db),
                    'recipe_id'=>(new Query())->select('id')->from('craft_recipe')->where(['code'=>'world-cooked-carrot'])->scalar($db),
                    'node_id'=>$lot['node_id'],'quantity'=>1,'output_storage_id'=>$pack['id'],
                    'status'=>'running','recipe_snapshot_json'=>'{}','terms_json'=>'{}',
                    'started_at'=>$now,'finish_at'=>$now+60,
                ])->execute();
                $order['id']=(int)$db->getLastInsertID();
                $reserve=new ProductionReservations($db);
                $reserve->reserve($order,[$row=>2],[],$store->operationId);
                economyCheck(!$tracked() && !$batch([$first,$next]),'production hold excludes the stack from both projections');
                $reserve->release($order['id']);
                economyCheck($tracked()===$units,'release returns the same unexpired paid units');
            } finally { $hold->rollBack(); }
            $move=$inv->transfer($freshUser,$row,(int)$pack['id'],$slot,1);
            $apart=$tracked();
            economyCheck(count($apart)===2 && $apart[0]['active_inventory']===$move['inventory_id']
                && $apart[1]['active_inventory']===$row,'partial move carries only the first paid unit');
            $store->operationId=CharacterAutomation::operation($db,$freshUser);
            $inv->transfer($freshUser,$move['inventory_id'],(int)$pack['id'],$place,1);
            economyCheck($tracked()===$units,'merging back preserves original cost, harvest and quantity');
        } finally { $split->rollBack(); }
        economyCheck($tracked()===$units,'movement rollback also reverts the unit projection');
        Clock::$at=$joint[0]['harvested_at']+GardenHarvest::FRESH_SECONDS;
        economyCheck(!$tracked() && !$batch([$first,$next])[0]['fresh'],'purchase does not reset the fresh harvest interval');
        Clock::$at=$now;
        $store->operationId=CharacterAutomation::operation($db,$freshUser);
        $store->move($freshUser,$carrot,-1,$joint[0]['stacks'][0]['inventory_id']);
        $store->move($freshUser,$carrot,1);
        economyCheck($tracked()===[$units[1]],'replacement does not reinstate a consumed paid unit');
        economyCheck(!$batch([$first,$next]) && !$batch([$next]),'spent stack cannot back a drying batch');
    } finally { Clock::$at=$now; $trial->rollBack(); $db->schema->refresh(); }
})();
