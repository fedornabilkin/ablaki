<?php
use common\modules\world\models\Node;
use common\modules\world\models\domain\{WorldSources, HiredExtraction, ExtractionStorage, GardenEmployment, CharacterAutomation};
use common\modules\world\support\GameError;
(function ($db) {
    $tx = $db->beginTransaction();
    try {
        $assert = static function ($ok, $message) { if (!$ok) throw new RuntimeException($message); echo "PASS $message\n"; };
        $reject = static function ($fn, $reason) use ($assert) {
            try { $fn(); } catch (GameError $e) { $assert($e->reason === $reason, $reason.' got '.$e->reason); return; }
            throw new RuntimeException("Expected $reason");
        };
        $glass=Node::requireOne(['code'=>'fixture-greenhouse']);
        $owner=(int)$glass->owner_user_id;
        $db->createCommand()->update('world_node',['status'=>'active','condition'=>$glass->max_condition],['id'=>$glass->id])->execute();
        $glass->refresh();
        $reject(fn()=>HiredExtraction::configure($glass,$owner,true,'1.2000'),'EMPLOYER_STORAGE_REQUIRED');
        $mini=\common\modules\world\models\NodeFactory::create(\common\modules\world\models\NodeTemplate::requireOne(['code'=>'mini-storage-level-6']),$glass,$owner,'Store','greenhouse-store',null,'constructing');
        $db->createCommand()->update('world_node',['status'=>'active','condition'=>$mini->max_condition],['id'=>$mini->id])->execute();
        $db->createCommand()->insert('craft_storage',['identity_key'=>'stockpile:fixture:greenhouse','kind'=>'stockpile','node_id'=>$mini->id,'owner_user_id'=>$owner,'capacity'=>5])->execute();
        HiredExtraction::configure($glass,$owner,true,'1.2000');
        $card=(new \common\modules\world\models\domain\WorldQuery($db,new \common\modules\world\models\domain\WorldAccessPolicy($owner)))->node((int)$glass->id);
        $assert(in_array('farm_work',$card['extensions'],true) && $card['details']->garden_rate==='1.2000','greenhouse has a shared farm offer');
        $bed=Node::requireOne(['code'=>'fixture-greenhouse-bed']);
        $env=\common\modules\world\models\domain\CultivationEnvironment::forSowing($db,(int)$bed->id,9001,true);
        $assert($env['grow_duration_bps']===8000,'employer greenhouse keeps growth protection');
        HiredExtraction::configure($glass,$owner,false,'0.0000');
        $assert(HiredExtraction::rates($glass)['base_reward_cr']==='1.2000','greenhouse preserves disabled wage');
        $at = static fn($name) => Node::requireOne(['code'=>'npc-bot-'.$name]);
        $bot = (int)$at('water')->owner_user_id;
        foreach (['mine','forest','meadow','clay','water','sand','stone','trap-1','trap-2'] as $name) {
            $node = $at($name);
            $assert(WorldSources::options($node) && HiredExtraction::supports($node), 'published actions at '.$name);
            $db->createCommand()->update('world_node',['settings_json'=>'{"production_enabled":true}'],['id'=>$node->id])->execute();
            $node = $at($name);
            HiredExtraction::configure($node,$bot,true,'0.7500');
            $assert(HiredExtraction::rates($node)['enabled'], 'owner opens '.$name);
            HiredExtraction::configure($node,$bot,false,'0.0000');
            $terms = HiredExtraction::rates($at($name));
            $assert(!$terms['enabled'] && $terms['base_reward_cr']==='0.7500','disable retains rate at '.$name);
        }
        $garden = $at('garden');
        $db->createCommand()->update('world_node',['settings_json'=>'{}'],['id'=>$garden->id])->execute();
        $garden = $at('garden');
        HiredExtraction::configure($garden,$bot,true,'0.8000');
        $job = new GardenEmployment($db);
        $budget = (new \common\modules\world\modules\economy\models\domain\EconomyHierarchy($db))->accounts((int)$garden->id)['budget'];
        $db->createCommand()->update('economy_account',['amount'=>'0.0000','reserved'=>'0.0000'],['id'=>$budget['id']])->execute();
        $reject(fn()=>$job->quote($garden->id,'classic-water',2,null),'GARDEN_WAGE_UNAVAILABLE');
        $db->createCommand()->update('economy_account',['amount'=>'5.0000'],['id'=>$budget['id']])->execute();
        $sow = $job->quote($garden->id,'classic-water',2,null);
        $assert($sow['harvest_reward_cr']==='0.8000','configured flat payment per delivered harvest');
        HiredExtraction::configure($garden,$bot,false,'1.0000');
        $accepted = $job->quote($garden->id,'classic-water',1,['terms_json'=>json_encode($sow)]);
        $assert($accepted['harvest_reward_cr']==='0.8000','accepted garden rate survives closing');
        $store = ExtractionStorage::local($garden)[0];
        $db->createCommand()->update('craft_storage',['status'=>'archived'],['id'=>$store['id']])->execute();
        $reject(fn()=>HiredExtraction::configure($garden,$bot,true,'1.0000'),'EMPLOYER_STORAGE_REQUIRED');
    } finally { $tx->rollBack(); }
})($db);
