<?php
use common\modules\world\models\{Supplies,Node};
use common\modules\world\models\domain\{AutomationFood,CharacterAutomation,HiredExtraction,NpcEntryWork,NpcFirstRoot,NpcFunding,NpcInfrastructure,NpcProductionStock,WorldFood,WorldSources};
use common\modules\world\modules\economy\models\domain\BudgetSpending;
use common\modules\world\modules\economy\value\Money;
use WorldInteractionFixture\Clock;
use yii\db\Query;

// Nested fixture only. Do not change the stock, clocks or deposits of the enclosing tests.
(static function () use ($db,$yiiRoot,$accounts,$bot,$world,$freshUser,$water,$waterStore) {
    $tx=$db->beginTransaction();
    $at=Clock::$at;
    try {
        require_once $yiiRoot.'/console/world-migrations/m261106_210000_world_npc_funding.php';
        (new m261106_210000_world_npc_funding(['db'=>$db,'compact'=>true]))->up();
        $db->schema->refresh();
        $npc=new NpcInfrastructure($db);
        $policy=$npc->policy();
        $site=(int)$policy['site_node_id'];
        $city=(int)$policy['city_node_id'];
        $id=(int)$water->id;
        $nodes=$npc->nodes($policy);
        $op=static fn()=>CharacterAutomation::operation($db,$bot);
        $account=static fn($node)=>(int)$accounts->accounts($node)['budget']['id'];
        $free=static fn($node)=>(new BudgetSpending($db))->available($account($node));
        $set=static function($node,$money)use($db,$account) {
            $row=(new Query())->from('economy_account')->where(['id'=>$account($node)])->one($db);
            $amount=Money::parse((string)$row['reserved'])->add(Money::parse($money));
            $db->createCommand()->update('economy_account',['amount'=>$amount->decimal()],['id'=>$row['id']])->execute();
        };
        $db->createCommand()->update('persone',['credit'=>'0'],['user_id'=>[$bot,$freshUser]])->execute();
        $db->createCommand()->update('world_npc_funding',['last_refill_at'=>0,'enabled'=>1],['site_id'=>$site])->execute();
        $set($id,'0.7837');
        $set($city,'0');
        $fund=new NpcFunding($db);
        $entry=new NpcEntryWork($db);
        $operation=$op();
        $fund->refill($policy,$nodes,$operation);
        $entry->open($policy,$nodes,$operation);
        economyCheck($free($id)->decimal()==='0.7837','no issuance from an empty city');
        $set($city,'1000');
        $entry->open($policy,$nodes,$operation);
        $after=$free($city);
        $entry->open($policy,$nodes,$operation);
        $rate=Money::parse(HiredExtraction::rates($water)['reward_cr']);
        $payment=(new Query())->from('economy_transfer')->where(['source_account_id'=>$account($city),
            'operation_id'=>$operation,'kind'=>'npc_entry_funding']);
        economyCheck($free($id)->compare($rate)===0 && $free($city)->compare($after)===0
            && Money::parse('1000')->subtract($after)->compare(Money::parse((string)$payment->sum('amount',$db)))===0,
            'one backed transfer for the wage gap and no double funding');
        $db->createCommand()->update('world_player_health',['hp'=>85],['user_id'=>$freshUser])->execute();
        $here=static function ($user,$place) use($db) {
            $row=['node_id'=>$place,'seen_at'=>Clock::$at,'revision'=>7,'walk_world_id'=>null,'walk_arrives_at'=>null];
            $db->createCommand()->upsert('world_presence',['user_id'=>$user]+$row,$row)->execute();
        };
        $here($freshUser,$id);
        $cash=static fn()=>Money::parse((string)(new Query())->select('credit')->from('persone')->where(['user_id'=>$freshUser])->scalar($db));
        $stock=static fn()=>(int)(new Query())->from(['i'=>'craft_inventory'])->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')
            ->where(['i.storage_id'=>$waterStore['id'],'d.code'=>'classic-water'])->sum('item_quantity',$db);
        $prior=$stock();
        $rule=WorldSources::options($water)['gather-water'];
        economyCheck(!$rule['tools'] && $cash()->isZero(),'zero credits and no tool prerequisite');
        WorldSources::start($id,$freshUser,CharacterAutomation::operation($db,$freshUser),'gather-water',null);
        economyCheck($cash()->isZero() && $free($id)->isZero(),'reserved but no wage before delivery');
        Clock::$at+=$rule['work_seconds']+1;
        WorldSources::checkpoint($id,$op(),$freshUser);
        WorldSources::checkpoint($id,$op(),$freshUser);
        economyCheck($cash()->compare($rate)===0 && $stock()===$prior+$rule['output']['classic-water'],
            'one water batch and one wage after repeated completion');
        $db->createCommand()->update('craft_inventory',['item_quantity'=>0,'item_id'=>null,'slot'=>null],
            ['user_id'=>$bot,'item_id'=>(new Query())->select('id')->from('craft_item')->where(['code'=>['world-carrot','world-carrot-seed']])])->execute();
        $here($bot,$site);
        economyCheck(!NpcFirstRoot::needed($db,$freshUser,$world) && NpcFirstRoot::needed($db,$bot,$world),'only the seedless resident operator');
        $claim=Supplies::gather($site,$bot,$op(),true,true);
        economyCheck(array_column($claim['gathered_items'],'quantity','code')===['world-carrot'=>1]
            && !NpcFirstRoot::needed($db,$bot,$world),'one real quota root, no other supplies');
        $food=new AutomationFood($db,$bot,$op(),new NpcProductionStock($db,$policy));
        economyCheck(($food->plan($site,WorldFood::state($db,$bot),false,true)[0]??null)==='make_seeds',
            'the operator actually consumes its first root in the ordinary seed recipe');
        economyCheck(!NpcFirstRoot::needed($db,$bot,$world),'no second bootstrap after consumption');
    } finally { $tx->rollBack();Clock::$at=$at;$db->schema->refresh(); }
})();
