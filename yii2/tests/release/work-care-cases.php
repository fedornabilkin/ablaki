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
