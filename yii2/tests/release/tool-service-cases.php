<?php
use yii\db\Query;
use common\modules\world\modules\craft\models\domain\ToolService;
use common\modules\world\models\domain\WorldFlags;
use common\modules\world\support\GameError;
use common\modules\world\models\Node;
(function ($db) {
    $tx = $db->beginTransaction();
    try {
        $user=9004;
        $assert=static function ($ok,$label) { if (!$ok) throw new RuntimeException($label); echo "PASS $label\n"; };
        $shop=(int)Node::requireOne(['code'=>'npc-bot-workshop'])->id;
        $forge=(int)Node::requireOne(['code'=>'npc-bot-forge'])->id;
        $service=new ToolService($db,new WorldFlags($db,Yii::$app->getModule('world')));
        $req=static function ($suffix,$body,$expected=200) use ($assert,$service,$user) {
            try {
                $r=match ($suffix) {
                    's'=>$service->listing($user,$body['node_id']),
                    '-preview'=>$service->quote($user,$body),
                    default=>$service->execute($user,array_intersect_key($body,['node_id'=>1,'instance_id'=>1]),$body['request_key'],$body['quote_id'],$body['expected_revisions'])
                };
                $assert($expected===200,'tool repair'.$suffix.' accepted');
                return (object)$r;
            } catch(GameError $e) {
                if ($expected===200) throw $e;
                $assert(in_array($e->reason,['INSUFFICIENT_FUNDS','STATION_REQUIRED','REVISION_CHANGED'],true),'tool repair denied '.$e->reason);
            }
        };
        $db->createCommand()->delete('world_presence',['user_id'=>$user])->execute();
        $db->createCommand()->insert('world_presence',['user_id'=>$user,'node_id'=>$shop,'revision'=>1,'seen_at'=>time()])->execute();
        $tool=static fn($code)=>(int)(new Query())->select('e.id')->from(['e'=>'craft_equipment_instance'])
            ->innerJoin(['i'=>'craft_inventory'],'i.id=e.inventory_id')->innerJoin(['d'=>'craft_item'],'i.item_id=d.id')
            ->where(['d.code'=>$code,'i.user_id'=>$user,'e.status'=>'active'])->orderBy('e.id')->scalar($db);
        $id=$tool('world-stone-pickaxe');
        $db->createCommand()->update('craft_equipment_instance',['durability'=>97],['id'=>$id])->execute();
        $payload=['node_id'=>$shop,'instance_id'=>$id];
        $req('s',['node_id'=>$shop]);
        $req('-preview',['node_id'=>$forge,'instance_id'=>$tool('classic-pickaxe')]);
        $req('-preview',['node_id'=>$forge,'instance_id'=>$id],409);
        $make=static function ($key) use ($payload,$req) {
            $q=$req('-preview',$payload);
            return $payload+['request_key'=>'fixture-tool-confirm-'.$key,'quote_id'=>$q->quote_id,'expected_revisions'=>(array)$q->expected_revisions];
        };
        $order=$make(1); $other=$make(2);
        $wallet=static fn()=>(new Query())->select('credit')->from('persone')->where(['user_id'=>$user])->scalar($db);
        $durability=static fn()=>(new Query())->select('durability')->from('craft_equipment_instance')->where(['id'=>$id])->scalar($db);
        $before=$wallet();
        $db->createCommand()->update('persone',['credit'=>'0.0000'],['user_id'=>$user])->execute();
        $req('',$order,409);
        $assert((int)$durability()===97,'failed payment rolls back equipment repair');
        $db->createCommand()->update('persone',['credit'=>$before],['user_id'=>$user])->execute();
        $order=$make(3);
        $result=$req('',$order);
        $assert((int)$durability()===100 && $wallet()<$before && $result->restored===100,'real repair, identity and debit');
        $after=$wallet();
        $assert($req('',$order)->operation_id===$result->operation_id && $wallet()===$after,'lost response replay');
        $req('',$other,409);
        $assert($wallet()===$after,'competing quote cannot charge twice');
    } finally { $tx->rollBack(); }
})($db);
