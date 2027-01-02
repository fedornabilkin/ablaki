<?php
use common\modules\world\models\{Build,BuildWork,Command,Node};
use common\modules\world\models\domain\{EstatePlan,EstateSeries,EstateCost};
use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use common\modules\world\modules\craft\models\domain\CraftStorage;
use yii\db\Query;
(static function() use ($db,$yiiRoot,$freshUser) {
    $tx=$db->beginTransaction();
    try {
        require_once $yiiRoot.'/console/world-migrations/m270102_030000_estate_receipts.php';
        for ($i=0;$i<2;$i++) (new m270102_030000_estate_receipts(['db'=>$db,'compact'=>true]))->up();
        $db->schema->refresh();
        $user=$freshUser;
        $site=(int)(new Query())->from('world_membership')->select('starter_site_id')->where(['user_id'=>$user,
            'world_id'=>\common\modules\world\models\domain\EconomyRuntime::world($db)])->scalar($db);
        $row=['node_id'=>$site,'seen_at'=>time(),'revision'=>1,'walk_world_id'=>null,'walk_arrives_at'=>null];
        $db->createCommand()->upsert('world_presence',['user_id'=>$user]+$row,$row)->execute();
        $db->createCommand()->update('world_map_cell',['state'=>'open'],['parent_id'=>$site])->execute();
        $db->createCommand()->upsert('world_map_cell',['parent_id'=>$site,'x'=>1,'y'=>1,'state'=>'open','price'=>'0.0000','created_at'=>time(),'updated_at'=>time()],['state'=>'open'])->execute();
        $id=(int)(new EconomyHierarchy($db))->accounts($site)['budget']['id'];
        $db->createCommand()->update('economy_account',['amount'=>'2600.0000'],['id'=>$id])->execute();
        $stock=new CraftStorage($db);
        $stock->workspaceNodeId=$site;
        Command::run($user,bin2hex(random_bytes(16)),'fixture.estate',[],static function($op) use($db,$stock,$user) {
            $stock->operationId=$op;
            foreach (['classic-plank'=>80,'classic-rope'=>16,'classic-stone'=>50] as $code=>$count) {
                $item=(new Query())->from('craft_item')->where(['code'=>$code])->one($db);
                $stock->move($user,$item,$count);
            }
            return [];
        });
        $plan=static fn()=>new EstatePlan($db,$user,$site);
        $panel=static fn()=>$plan()->panel();
        $call=static function($state,$action='part',$key=null) use($user,$site,$plan) {
            $input=['node_id'=>$site,'action'=>$action,'cell'=>$state['cell'],'home'=>$state['house_id']?:null,'token'=>$state['token']];
            return Command::run($user,$key??bin2hex(random_bytes(16)),'world.estate.'.$action,$input,static fn($op)=>$plan()->run($input,$op));
        };
        $balance=static fn()=>(new Query())->from('economy_account')->where(['id'=>$id])->select('amount')->scalar($db);
        $next=$panel();
        $change=$db->beginTransaction();
        try {
            $template=\common\modules\world\models\NodeTemplate::requireOne(['code'=>'house']);
            $db->createCommand()->update('world_template',['name'=>'Проверка изменения условий'],['id'=>$template->id])->execute();
            economyReject(static fn()=>$call($next),'ESTATE_CHANGED');
            economyCheck(!(new Query())->from(EstateSeries::TABLE)->exists($db),'no receipt for stale quote');
        } finally { $change->rollBack(); }
        $fail=$db->beginTransaction();
        try {
            $db->createCommand()->update('economy_account',['amount'=>'0.0000','reserved'=>'0.0000'],['id'=>$id])->execute();
            $before=$stock->quantities($user);
            economyReject(static fn()=>$call($panel()),'INSUFFICIENT_BUDGET');
            economyCheck($before===$stock->quantities($user) && !(new Query())->from(EstateSeries::TABLE)->exists($db),
                'no materials lost when payment is refused');
        } finally { $fail->rollBack(); }
        $classic=$db->beginTransaction();
        try {
            $template=\common\modules\world\models\NodeTemplate::requireOne(['code'=>'house']);
            $args=['parent_id'=>$site,'template_id'=>(int)$template->id,'labor_budget'=>'0','terms_digest'=>$next['terms_digest']]+$next['cell'];
            $id1=Command::run($user,bin2hex(random_bytes(16)),'world.build.create',$args,
                static fn($op)=>['id'=>Build::begin($user,$args,$op)->id]);
            $existing=Build::requireOne($id1['id']);
            $existing->worked_seconds=$existing->required_seconds;
            $existing->finish(\common\modules\world\models\domain\CharacterAutomation::operation($db,$user,$site));
            $v=$panel();
            economyCheck($v['kind']==='estate' && $v['credited']['verified'] && $v['credited']['fee']===$next['full']['fee'],
                'current issued charge and matching consumption credited for existing house');
            $db->createCommand()->update('world_node',['code'=>'legacy-no-receipt'],['id'=>$existing->node_id])->execute();
            $v=$panel();
            economyCheck(!$v['credited']['verified'] && $v['credited']['fee']==='0.0000' && $v['left']===$v['full'],
                'no assumed payment for unverified imported home');
        } finally { $classic->rollBack(); }
        $start=$balance();
        $houseId=0;
        $guard=static fn()=>(new Query())->from('world_node')->where(['id'=>$site])->select(['id','template_id','parent_id','owner_user_id','position_x','position_y'])->one($db);
        $siteBefore=$guard();
        foreach (['house','estate'] as $kind) {
            $before=$panel();
            economyCheck($before['kind']===$kind && !$before['done'] && count($before['parts'])===6 && $before['at_site'],'active six-part '.$kind.' project');
            if ($kind==='estate') {
                $houseBefore=(new Query())->from('world_node')->where(['id'=>$houseId])->one($db);
                economyCheck($before['credited']['verified'] && $before['credited']['goods']===$homeCost['goods'] && $before['credited']['fee']===$homeCost['fee'],'credit just the six completed house payments');
            } else $homeCost=$before['full'];
            for ($i=1;$i<=6;$i++) {
                $state=$panel();
                $key=bin2hex(random_bytes(16));
                $reply=$call($state,'part',$key);
                $project=(int)$reply['build_id'];
                $after=$panel();
                $fee=$balance();
                economyCheck($after['count']===$i && $after['working'] && $reply===$call($state,'part',$key)
                    && $balance()===$fee,'one non-repeatable '.$kind.' payment '.$i);
                economyReject(static fn()=>$call($state),'ESTATE_CHANGED');
                if ($kind==='estate' && $i===1) {
                    $checkWear=$db->beginTransaction();
                    try {
                        $due=time()+2*86400;
                        \common\modules\world\models\domain\ObjectCare::scan($db,$due,100);
                        \common\modules\world\models\domain\ObjectCare::scan($db,$due+86400,100);
                        economyCheck(Node::requireOne($houseId)->condition<$houseBefore['condition'],'unfinished title does not freeze house wear');
                    } finally { $checkWear->rollBack(); }
                }
                if ($i===1) {
                    if ($kind==='house') $houseId=$after['house_id'];
                    $call($after,'pause');
                    economyCheck($panel()['paused'] && $panel()['house_id']===$houseId && $balance()===$fee,'pause keeps all property and releases the worker');
                    economyReject(static fn()=>BuildWork::start(Build::requireOne($project),$user),'ESTATE_WAIT');
                    if ($kind==='estate') {
                        economyCheck(!Build::find()->where(['active_node_id'=>$houseId])->exists(),'pausing an upgrade releases the repair slot');
                    }
                    $call($panel(),'resume');
                    economyCheck(!EstateSeries::acceptsInterval(Build::requireOne($project),1),'interval before resume cannot pay for the new part');
                }
                $p=['build_id'=>$project];
                if ($i===2 && $kind==='house') {
                    $state=['tick_at'=>(int)(new Query())->select('ready_at')->from(EstateSeries::TABLE)->where(['build_id'=>$project])->max('ready_at',$db), 'target_id'=>$houseId,'step_id'=>$project,'phase'=>'build','world_id'=>(int)Node::requireOne($site)->root_id];
                    $operator=new \common\modules\world\models\domain\AutomationWork($db);
                    $settle=static fn()=>Command::run($user,bin2hex(random_bytes(16)),'fixture.offline',$p,
                        static function($op) use ($state,$user,$operator) {
                            $operator->settle($user,$state,1000000,$op);
                            return [];
                        });
                    $settle();
                    $settle();
                } else {
                Command::run($user,bin2hex(random_bytes(16)),'world.build.start',$p,
                    static fn($op)=>BuildWork::start(Build::requireOne($project),$user,$op));
                $db->createCommand()->update('world_build_work',['last_seen_at'=>time(),'accounted_at'=>time()-1000000],['build_id'=>$project,'ended_at'=>null])->execute();
                Command::run($user,bin2hex(random_bytes(16)),'world.build.heartbeat',$p,
                    static fn($op)=>BuildWork::heartbeat(Build::requireOne($project),$user,$op,false));
                }
                $closed=Build::requireOne($project);
                economyCheck((int)$closed->worked_seconds===$after['work_to'] && $closed->status===($i===6?'completed':'building')
                    && !(new Query())->from('world_builder')->where(['user_id'=>$user])->exists($db),'time cannot overrun '.$kind.' part '.$i);
                if ($i!==6) economyReject(static fn()=>BuildWork::start($closed,$user),'ESTATE_WAIT');
            }
        }
        $final=$panel();
        economyCheck($guard()===$siteBefore && $final['done'] && $final['count']===6 &&
            $houseBefore===(new Query())->from('world_node')->where(['id'=>$houseId])->one($db)
            && (new Query())->from(EstateSeries::TABLE)->where(['site_id'=>$site])->count('*',$db)==12,
            'one title on same private site, unchanged house, owner, condition, coordinates and rights');
        economyCheck(\common\modules\world\modules\economy\value\Money::parse((string)$start)
            ->subtract(\common\modules\world\modules\economy\value\Money::parse((string)$balance()))->decimal()===$final['full']['fee'],
            'actual installments equal current full estimate');
        economyCheck($final['wall'] && $final['yard'] && $final['receipts'][0]['goods']['classic-stone']===15
            && $final['receipts'][1]['goods']['classic-stone']===2,'stone reinforcement and yard share the actual remainder');
        $rate=static fn($extra)=>\common\modules\world\models\domain\ObjectCare::dailyRate(
            ['node_type'=>'BUILDING'],$final['credited']['goods'],$extra);
        economyCheck($rate(15)<$rate(0),'finished masonry reduces future exposure only');
        $improve=static function($view,$choice,$key) use ($user,$site,$plan) {
            $input=['node_id'=>$site,'action'=>'improve','cell'=>null,'home'=>$view['house_id'],'token'=>$view['token'],'choice'=>$choice];
            return Command::run($user,$key,'world.estate.improve',$input,static fn($op)=>$plan()->run($input,$op));
        };
        $oldBudget=$balance();
        $active=array_values(array_filter($final['improvements'],static fn($option)=>$option['usable']));
        if ($active) {
            $link=$db->beginTransaction();
            try {
                $key=bin2hex(random_bytes(16));
                $improve($final,$active[0]['code'],$key);
                $improve($final,$active[0]['code'],$key);
                $linked=$panel()['improvements'];
                economyCheck(count($linked)===1 && $linked[0]['selected'] && $linked[0]['node']===$active[0]['node']
                    && $balance()===$oldBudget,'use existing local facility without charging twice');
                economyReject(static fn()=>$improve($final,$active[0]['code'],bin2hex(random_bytes(16))),'ESTATE_CHANGED');
            } finally { $link->rollBack(); }
        }
        $db->createCommand()->upsert('world_map_cell',['parent_id'=>$site,'x'=>-2,'y'=>0,'state'=>'open','price'=>'0.0000',
            'created_at'=>time(),'updated_at'=>time()],['state'=>'open'])->execute();
        $available=$panel();
        $options=array_column($available['improvements'],null,'code');
        $item=$options['workshop-building'];
        economyCheck(!$item['node'] && $item['goods'] && $item['wear']>0,'real workshop terms and maintenance');
        Command::run($user,bin2hex(random_bytes(16)),'fixture.estate',[],static function($op) use($db,$stock,$user,$item) {
            $stock->operationId=$op;
            foreach ($item['goods'] as $code=>$count) {
                $stock->move($user,(new Query())->from('craft_item')->where(['code'=>$code])->one($db),$count);
            }
            return [];
        });
        $key=bin2hex(random_bytes(16));
        $improve($available,$item['code'],$key);
        $improve($available,$item['code'],$key);
        $underway=$panel()['improvements'][0];
        economyCheck($underway['selected'] && !$underway['usable'] && $underway['project']>0
            && \common\modules\world\modules\economy\value\Money::parse($oldBudget)
                ->subtract(\common\modules\world\modules\economy\value\Money::parse($item['fee']))->decimal()===$balance()
            && (new Query())->from(EstateSeries::TABLE)->where(['site_id'=>$site])->count('*',$db)==12,
            'one real building, no instant capability and no thirteenth installment');
        $last=Build::requireOne($underway['project']);
        $last->worked_seconds=$last->required_seconds;
        $last->finish(\common\modules\world\models\domain\CharacterAutomation::operation($db,$user,$site));
        $specialized=$panel()['improvements'][0];
        economyCheck($specialized['selected'] && $specialized['usable'] && !$specialized['project']
            && $specialized['node']===$underway['node']
            && $houseBefore===(new Query())->from('world_node')->where(['id'=>$houseId])->one($db),
            'only a completed real workshop is operational and house unchanged');
    } finally { $tx->rollBack(); }
})();
