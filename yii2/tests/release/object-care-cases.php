<?php
use yii\db\Query;
use common\modules\world\models\domain\{ObjectCare,CharacterAutomation};
use common\modules\world\models\{Node,Build,BuildWork};
use common\modules\world\support\GameError;

(function($db) {
    $tx = $db->beginTransaction();
    try {
        $assert = static function ($ok,$label) { if (!$ok) throw new RuntimeException($label); echo "PASS $label\n"; };
        $now=time()-86400;
        $user=9004; $helper=9001;
        $node=(int)Node::requireOne(['code'=>'source-mini-storage'])->parent_id;
        $get=fn()=>Node::requireOne($node);
        $op=fn()=>CharacterAutomation::operation($db,$user);
        $read=fn()=>(new Query())->select(['condition','id'])->from('world_node')->orderBy('id')->indexBy('id')->column($db);
        $before=$read();
        $count=ObjectCare::scan($db,$now,100);
        $assert($count>0 && $read()===$before && ObjectCare::scan($db,$now,100)===0,'installation preserves condition, restart has no second tick');
        $assert(ObjectCare::scan($db,$now+86399,100)===0,'no wear before a full day');
        ObjectCare::scan($db,$now+86400,100);
        $after=$read();
        foreach (['source-mini-storage','npc-bot-mine','npc-bot-garden-bed','npc-bot-forge','npc-bot-workshop'] as $code) {
            $id=Node::requireOne(['code'=>$code])->id;
            $assert($after[$id]<$before[$id] && $after[$id]>0,'one time loss '.$code);
        }
        $assert($after[$node]===96000 && $after[1]===$before[1] && $get()->owner_user_id==$user,'material/strength wear preserves geography and owner');
        try { Build::repair($user,$node,$op()); throw new RuntimeException('silent debit'); }
        catch (GameError $e) { $assert($e->reason==='REPAIR_COST_CHANGED','old tabs cannot silently consume materials'); }
        $b=Build::repair($user,$node,$op(),['classic-plank'=>1]);
        $wallet=fn()=>(new Query())->select('credit')->from('persone')->where(['user_id'=>$helper])->scalar($db);
        $balance=$wallet();
        $where=['role'=>'budget','subject_id'=>(new Query())->select('id')->from('economy_subject')->where(['node_id'=>$node])];
        $db->createCommand()->update('economy_account',['amount'=>'4.0000'],$where)->execute();
        $b->configure($user,null,'2.0000',$op());
        $budget=fn()=>(new Query())->from('economy_account')->where($where)->one($db);
        $assert((float)$budget()['reserved']===2.0,'paid repair holds the actual object budget');
        $work=BuildWork::start($b,$helper);
        $db->createCommand()->update('world_build_work',['accounted_at'=>time()-3],['id'=>$work['id']])->execute();
        BuildWork::heartbeat($b,$helper,$op(),true);
        $b=Build::requireOne($b->id);
        try { $db->transaction(fn()=>$b->finish($op(),true)); throw new RuntimeException('cancelled claimed repair'); }
        catch (GameError $e) { $assert($e->reason==='REPAIR_IN_PROGRESS' && $wallet()===$balance,'no payment or loss of accepted work on early cancellation'); }
        $b=Build::requireOne($b->id);
        $work=BuildWork::start($b,$helper);
        $db->createCommand()->update('world_build_work',['accounted_at'=>time()-$b->required_seconds],['id'=>$work['id']])->execute();
        BuildWork::heartbeat($b,$helper,$op(),true);
        $assert($get()->condition==100000 && $b->status==='completed' && (float)$budget()['reserved']===0.0
            && (float)$budget()['amount']===2.0 && (float)$wallet()===(float)$balance+2,'resumed repair restores strength and pays exactly once from employer');
        try { $b->finish($op()); throw new RuntimeException('paid twice'); }
        catch(GameError $e) { $assert($e->reason==='BUILD_CLOSED' && (float)$wallet()===(float)$balance+2,'repeated completion refused'); }
    } finally { $tx->rollBack(); }
})($db);
