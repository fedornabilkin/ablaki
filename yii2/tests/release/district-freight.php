<?php
use common\modules\world\models\{Command,Node};
use common\modules\world\models\domain\{DistrictFreight,FreightReceipt,WorldFood,WorldPantry,WorldPresence};
use common\modules\world\modules\economy\value\Money;
use WorldInteractionFixture\Clock;
use yii\db\Query;

// Reuse the four cooked portions and actual cost from the preceding ten-root receipt.
(static function () use ($db,$yiiRoot,$freshUser,$node,$read,$wallet,$here,$call) {
    $tx=$db->beginTransaction();
    $at=Clock::$at;
    try {
        require_once $yiiRoot.'/console/world-migrations/m270102_010000_district_freight.php';
        for ($i=0;$i<2;$i++) (new m270102_010000_district_freight(['db'=>$db,'compact'=>true]))->up();
        $db->schema->refresh();
        $source=Node::findOne($node);
        $host=Node::findOne($source->parent_id);
        $town=Node::findOne($host->parent_id);
        $other=Node::find()->where(['node_type'=>'SETTLEMENT','parent_id'=>$town->parent_id])
            ->andWhere(['<>','id',$town->id])->orderBy('id')->one();
        $clone=static function (Node $ref,int $parent,int $owner,int $x,int $y) {
            $copy=new Node();
            $key='freight-'.bin2hex(random_bytes(5));
            $copy->setAttributes(['code'=>$key,'slug'=>$key,'parent_id'=>$parent,'owner_user_id'=>$owner,
                'position_x'=>$x,'position_y'=>$y,'visibility'=>'public','active_project_id'=>null]+array_diff_key($ref->attributes,['id'=>true]),false);
            economyCheck($copy->save(false),'second settlement fixture address');
            $db=Node::getDb();
            $cell=['parent_id'=>$parent,'x'=>$x,'y'=>$y];
            if (!(new Query())->from('world_map_cell')->where($cell)->exists($db)) {
                $db->createCommand()->insert('world_map_cell',$cell+['price'=>0,'created_at'=>time(),'updated_at'=>time(),'state'=>'open'])->execute();
            }
            return (int)$copy->id;
        };
        $world=(int)$town->root_id;
        $driver=9001;
        [$one,$two]=[9611,9612];
        foreach ([$one,$two] as $i=>$person) {
            $db->createCommand()->insert('user',['id'=>$person,'username'=>'Passenger'.$i])->execute();
            $db->createCommand()->insert('persone',['id'=>$person,'user_id'=>$person,'credit'=>'100.0000','balance'=>'0.0000'])->execute();
            $auth=Yii::$app->authManager;
            $auth->assign($auth->getPermission('world-closed-test'),$person);
            $site=$clone($host,(int)$other->id,$person,$i,0);
            if (!$i) $target=$clone($source,$site,$person,0,0);
            $db->createCommand()->insert('world_membership',['starter_site_id'=>$site,'world_id'=>$world,'user_id'=>$person,'joined_at'=>$at,'grace_until'=>$at])->execute();
            $here($person);
            $db->createCommand()->update('world_presence',['node_id'=>$target],['user_id'=>$person])->execute();
        }
        $here($freshUser);
        $here($driver);
        $menu=static fn($id)=>WorldFood::kitchen($db,$id,$target)['freight']??[];
        $send=static function($id,$action,$token,$key=null) use ($db,$target) {
            $input=WorldPantry::input(['action'=>$action,'token'=>$token],$target);
            return Command::run($id,$key??bin2hex(random_bytes(16)),'world.pantry.action',$input,
                static fn($op)=>(new WorldPantry($db,$id,$target))->run($input,$op));
        };
        $list=static fn()=>$call($freshUser,'list',$read($freshUser)['first']['token'],null,1);
        $list();
        $view=$menu($driver);
        economyCheck(isset($view['dispatch']) && $view['seconds']>0,'real route to another public kitchen');
        $trip=$send($driver,'dispatch',$view['dispatch']);
        $offer=$menu($one);
        $deny=$db->beginTransaction();
        try {
            $db->createCommand()->update('persone',['credit'=>'0.0000'],['user_id'=>$one])->execute();
            economyReject(fn()=>$send($one,'book',$offer['book']),'INSUFFICIENT_CREDIT');
            economyCheck($read($freshUser)['count']===4,'failed debit leaves goods alone');
        } finally { $deny->rollBack(); }
        $key=bin2hex(random_bytes(16));
        $book=$send($one,'book',$offer['book'],$key);
        economyCheck($book===$send($one,'book',$offer['book'],$key) && $book['held_cr']===$offer['total']
            && $wallet($one)->add(Money::parse($book['held_cr']))->decimal()==='100.0000','single hold and replay');
        economyReject(fn()=>$send($two,'book',$offer['book']),'FREIGHT_CHANGED');
        $single=$db->beginTransaction();
        $bookedAt=Clock::$at;
        try {
            Clock::$at+=181;
            $before=$wallet($driver);
            $leg=$send($driver,'haul',$menu($driver)['haul']);
            Clock::$at=$leg['arrives_at']+1;
            FreightReceipt::perform($db,['trip'=>$trip['operation_id'],'phase'=>'walking']);
            economyCheck($wallet($driver)->subtract($before)->decimal()===$offer['fee'] && $read($freshUser)['count']===3
                && $wallet($one)->add(Money::parse($offer['total']))->decimal()==='100.0000','one passenger pays exact full fare');
        } finally { $single->rollBack();Clock::$at=$bookedAt; }
        $list();
        $share=$menu($two);
        $send($two,'book',$share['book']);
        economyCheck($share['fare']===Money::parse($offer['fee'])->divideExact(2)->decimal() && $read($freshUser)['count']===2,
            'second buyer reserves half the fare and the next real portion');
        $payable=Money::parse($offer['price'])->add(Money::parse($share['price']));
        $carrier=$wallet($driver);
        $seller=$wallet($freshUser);
        $cancel=$db->beginTransaction();
        try {
            $refund=$menu($two)['recall'];
            $send($two,'recall',$refund);
            economyReject(fn()=>$send($two,'recall',$refund),'FREIGHT_CHANGED');
            economyCheck($wallet($two)->decimal()==='100.0000' && $menu($one)['quantity']===1,'second rider refund once');
            $send($one,'recall',$menu($one)['recall']);
            economyCheck($wallet($one)->decimal()==='100.0000' && $read($freshUser)['count']===4,'void leaves the food at origin');
        } finally { $cancel->rollBack(); }
        economyCheck(!isset($menu($driver)['haul']),'must finish loading before walking');
        Clock::$at+=181;
        $start=$send($driver,'haul',$menu($driver)['haul']);
        $position=new WorldPresence($db);
        economyCheck(!empty($position->current($driver)['journey']) && $wallet($driver)->compare($carrier)===0,'real departure before payment');
        Clock::$at=$start['arrives_at']+1;
        $finish=static fn()=>FreightReceipt::perform($db,['phase'=>'walking','trip'=>$trip['operation_id']]);
        foreach (['reroute','private','expired','missing_cell','blocked_user'] as $case) {
            $fail=$db->beginTransaction();
            try {
                if ($case==='reroute') $db->createCommand()->update('world_presence',['revision'=>99],['user_id'=>$driver])->execute();
                if ($case==='missing_cell') $db->createCommand()->delete('world_map_cell',
                    ['parent_id'=>Node::findOne($target)->parent_id,'x'=>0,'y'=>0])->execute();
                if ($case==='blocked_user') $db->createCommand()->update('user',['blocked_at'=>time()],['id'=>$two])->execute();
                if ($case==='private') $db->createCommand()->update('world_node',['visibility'=>'private'],['id'=>$target])->execute();
                if ($case==='expired') $db->createCommand()->update('world_pantry_portion',['expires'=>1],['state'=>'shipping'])->execute();
                $finish();
                $finish();
                economyCheck($wallet($one)->decimal()==='100.0000' && $wallet($two)->decimal()==='100.0000'
                    && $wallet($driver)->compare($carrier)===0 && $wallet($freshUser)->compare($seller)===0,'full refund on '.$case);
            } finally { $fail->rollBack(); }
        }
        $jobs=new \common\modules\world\support\JobQueue($db);
        $db->createCommand()->update('game_job',['available_at'=>1],['type'=>FreightReceipt::JOB])->execute();
        $handler=static fn($payload)=>FreightReceipt::perform($db,$payload);
        foreach (['loading','walking'] as $stage) {
            $claim=$jobs->claim([FreightReceipt::JOB]);
            economyCheck($claim && $jobs->perform($claim,$handler) && !$jobs->perform($claim,$handler),'worker replay '.$stage);
        }
        $finish();
        economyCheck($wallet($driver)->compare($carrier->add(Money::parse($offer['fee'])))===0
            && $wallet($freshUser)->compare($seller->add($payable))===0 && $wallet($one)->compare($wallet($two))===0
            && $wallet($one)->add($wallet($two))->add($payable)->add(Money::parse($offer['fee']))->decimal()==='200.0000',
            'one carrier payment, equal fares, exact seller proceeds and no new money');
        economyCheck($menu($one)['eat_by']===$offer['expires_at'] && $menu($two)['eat_by']===$share['expires_at']
            && $read($freshUser)['count']===2,'delivered intact, expiry unchanged');
        $meal=WorldFood::mealWindow(null,$db);
        Clock::$at=$meal['next']['starts_at']+1;
        $op=\common\modules\world\models\domain\CharacterAutomation::operation($db,$two);
        $worker=new \common\modules\world\models\domain\AutomationFood($db,$two,$op);
        economyCheck(($worker->buyMeal(WorldFood::state($db,$two))[0]??null)==='eating'
            && !isset($menu($two)['unpack']),'offline holder eats delivered food without a second payment');
        $token=$menu($one)['unpack'];
        $request=bin2hex(random_bytes(16));
        $result=$send($one,'unpack',$token,$request);
        economyCheck($result['consumed_quantity']===1 && $send($one,'unpack',$token,$request)===$result
            && !isset($menu($one)['unpack']),'one delivered serving is consumed at destination');
    } finally { Clock::$at=$at; $tx->rollBack(); $db->schema->refresh(); }
})();
