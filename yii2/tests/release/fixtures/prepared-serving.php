<?php
use common\modules\world\models\domain\{CanteenSupply,NpcCanteen};
use common\modules\world\models\WorldTime;
use WorldInteractionFixture\Clock;
use yii\db\Query;

// Starting stock for consumer-only tests. canteen-lots.php separately exercises real production.
return static function ($db, int $count=1) {
    if (!(new CanteenSupply($db))->ready()) return;
    $place=NpcCanteen::place($db);
    $fire=(new Query())->select('id')->from('world_node')->where(['code'=>'npc-bot-cookfire'])->scalar($db);
    $now=Clock::$at ?? time();
    for ($index=0;$index<$count;$index++) {
        $db->createCommand()->insert(CanteenSupply::TABLE,[
            'world_id'=>$place['root_id'],'owner_id'=>$place['owner_user_id'],'kitchen_id'=>$place['id'],
            'source_node'=>$fire,'item_id'=>(new Query())->select('id')->from('craft_item')->where(['code'=>NpcCanteen::DISH])->scalar($db),
            'inventory_id'=>1,'inventory_revision'=>1,'recipe_revision'=>1,'roots'=>2,
            'cooked_op'=>bin2hex(random_bytes(16)),'cooked_at'=>$now-60,'delivered_at'=>$now-30,
            'expires_game_at'=>WorldTime::gameAt($db,$now)+259200+$index,'state'=>'ready','remaining'=>1,
        ])->execute();
    }
};
