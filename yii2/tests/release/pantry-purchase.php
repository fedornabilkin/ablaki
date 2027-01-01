<?php
use common\modules\world\models\domain\{CharacterAutomation, GardenHarvest, HarvestPurchase, WorldFlags};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage};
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
        Clock::$at=$joint[0]['harvested_at']+GardenHarvest::FRESH_SECONDS;
        economyCheck(!$batch([$first,$next])[0]['fresh'],'purchase does not reset the fresh harvest interval');
        Clock::$at=$now;
        $store->operationId=CharacterAutomation::operation($db,$freshUser);
        $store->move($freshUser,$carrot,-1,$joint[0]['stacks'][0]['inventory_id']);
        $store->move($freshUser,$carrot,1);
        economyCheck(!$batch([$first,$next]) && !$batch([$next]),'spent stack cannot back a drying batch');
    } finally { Clock::$at=$now; $trial->rollBack(); $db->schema->refresh(); }
})();
