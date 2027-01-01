<?php
use common\modules\world\models\domain\{AidService,CharacterAutomation,DistrictAid,DistrictAidPolicy,NpcCanteen,PublicInn,WorldFood};
use common\modules\world\modules\economy\models\domain\{BudgetDisbursement,EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use WorldInteractionFixture\Clock;
use yii\db\Query;

(static function () use ($db,$yiiRoot,$freshUser,$node,$wallet,$here,$call) {
    $outer=$db->beginTransaction();
    $at=Clock::$at;
    try {
        require_once $yiiRoot.'/console/world-migrations/m270102_020000_district_aid.php';
        for ($i=0;$i<2;$i++) (new m270102_020000_district_aid(['db'=>$db,'compact'=>true]))->up();
        $db->schema->refresh();
        $user=$freshUser;
        $here($user);
        $scope=static fn()=>DistrictAid::open($db,$user,$node,false);
        $aid=$scope();
        economyCheck($aid && $aid->market() && !$aid->participating(),'district resident has no deductions by default');
        $base=$wallet($user);
        $id=(int)(new EconomyHierarchy($db))->accounts($node)['budget']['id'];
        $db->createCommand()->update('economy_account',['amount'=>'8000.0000'],['id'=>$id])->execute();
        $pay=static fn($x)=>(new BudgetDisbursement($db))->wage($id,$user,Money::parse($x),
            CharacterAutomation::operation($db,$user,$node),'work','Оплата завершённой партии');
        $old=$pay('2');
        $key=bin2hex(random_bytes(16));
        $one=$call($user,'aid_join',$aid->token(),$key);
        economyCheck($one===$call($user,'aid_join',$aid->token(),$key) && $scope()->participating(),'one explicit choice and replay');
        DistrictAid::collect($db,$old,$user);
        $entries=(new Query())->from(DistrictAid::JOURNAL);
        economyCheck(!$entries->exists($db) && $base->add(Money::parse('2'))->compare($wallet($user))===0,'no retroactive charge');
        $t=$pay('2.0399');
        DistrictAid::collect($db,$t,$user);
        $panel=static fn()=>(new AidService($scope()))->panel('8.0000',false);
        $state=$panel();
        economyCheck($state['balance']==='0.0050' && $base->add(Money::parse('4.0349'))->compare($wallet($user))===0
            && !isset($state['audit']),'one rounded wage contribution and private report');
        foreach (['construction','repair'] as $job) {
            $wage=$db->beginTransaction();
            try {
                $op=CharacterAutomation::operation($db,$user,$node);
                $hold=(new \common\modules\world\modules\economy\models\domain\BudgetSpending($db))
                    ->reserve($id,Money::parse('2'),'Труд помощника',$op);
                $owner=(new Query())->from('world_node')->where(['id'=>$node])->one($db);
                $db->createCommand()->insert('world_build',[
                    'owner_user_id'=>$owner['owner_user_id'],'parent_id'=>$owner['parent_id'],'node_id'=>$node,
                    'job_kind'=>$job,'status'=>'completed','required_seconds'=>60,'materials_json'=>'{}',
                    'commitment_id'=>$hold,'labor_budget'=>'2.0000','created_at'=>time(),
                ])->execute();
                $build=\common\modules\world\models\Build::findOne($db->getLastInsertID());
                $db->createCommand()->insert('world_build_work',['build_id'=>$build->id,'user_id'=>$user,
                    'seconds'=>60,'started_at'=>time()-60,'last_seen_at'=>time()])->execute();
                $before=$wallet($user);
                \common\modules\world\models\BuildPayment::settle($build,$op,$user);
                $line=(new Query())->from('economy_transfer')->where(['operation_id'=>$op,'kind'=>$job.'_wage'])->scalar($db);
                DistrictAid::collect($db,(int)$line,$user);
                economyCheck($line && $panel()['balance']==='0.0100' && $wallet($user)->compare($before->add(Money::parse('1.9950')))===0,
                    'one contribution from settled '.$job.' wages');
            } finally { $wage->rollBack(); }
        }
        $temp=$db->beginTransaction();
        try {
            $db->createCommand()->update('world_node',['operational_status'=>'inactive'],['building_kind'=>'market'])->execute();
            $before=$wallet($user);
            $pay('4');
            economyCheck($panel()['balance']==='0.0050' && $wallet($user)->compare($before->add(Money::parse('4')))===0,'closed market pauses the actual debit');
        } finally { $temp->rollBack(); }
        $trial=$db->beginTransaction();
        try {
            $buyer=(int)(new Query())->from('world_membership')->select('user_id')->where(['<>','user_id',$user])->orderBy('id')->scalar($db);
            $db->createCommand()->update('persone',['credit'=>'12.0000'],['user_id'=>$buyer])->execute();
            (new \common\modules\world\models\domain\MarketSettlement($db))->pay(
                $buyer,$user,Money::parse('4'),CharacterAutomation::operation($db,$buyer,$node),'buyback');
            economyCheck($panel()['balance']==='0.0150' && $wallet($buyer)->decimal()==='8.0000','market seller contribution taken only from the settled net line');
            $db->createCommand()->update('persone',['credit'=>'0.0000'],['user_id'=>$user])->execute();
            $denied=(new AidService($scope()))->quote('night','1.0000');
            economyCheck($denied['status']==='funds' && $denied['share']==='0.0000','no partial award with insufficient cash');
        } finally { $trial->rollBack(); }
        $pay('4000');
        $state=$panel();
        economyCheck($state['balance']===$state['cap'] && $state['cap']===Money::parse('2')->multiply($aid->residents())->decimal(),'shared population ceiling');
        $pay('4');
        economyCheck($panel()['balance']===$state['cap'],'no further debit at cap');
        $fee=static fn($paid,$cash='0',$open=true)=>DistrictAidPolicy::fee(3,Money::parse($cash),Money::parse($paid),Money::parse('80'),$open)->decimal();
        economyCheck($fee('0.0399')==='0.0000' && $fee('0.0400')==='0.0001' && $fee('8','5.9999')==='0.0001'
            && $fee('8','6.01')==='0.0000' && $fee('8','0',false)==='0.0000','floor, cap, falling population and closed market');
        foreach (['construction_refund','reserve_crop','reserve_return','aid_service','aid_fee','pantry_share','freight_refund','starter_funding','personal_investment','meal_purchase'] as $kind)
            economyCheck(!DistrictAidPolicy::earned($kind,'market-buyback'),'excluded '.$kind);
        $previous=['id'=>11,'starts'=>100,'meals'=>48,'nights'=>120];
        $period=DistrictAidPolicy::TERM+100;
        $full=DistrictAidPolicy::window($period-1,$previous,10);
        $next=DistrictAidPolicy::window($period,$previous,12);
        foreach (['meal','night'] as $service) {
            $quote=DistrictAidPolicy::split(Money::parse('1'),Money::parse('0'),Money::parse('2'),$service,$full,false);
            economyCheck($quote['status']==='limit' && $quote['share']==='0.0000','exhausted '.$service.' counter');
        }
        economyCheck($full['meal']===0 && $full['night']===0 && $next['starts']===null && $next['eligible']
            && $next['meal']===48 && $next['night']===120 && !DistrictAidPolicy::window($period,$previous,10)['eligible'],
            '365 game-day window, per-service limits and renewal require an additional contribution');
        $sale=static function () use ($db,$user,$node) {
            $db->createCommand()->update('persone',['credit'=>'7.1000'],['user_id'=>$user])->execute();
            $stock=NpcCanteen::place($db);
            $id=(int)(new Query())->from('craft_item')->where(['code'=>NpcCanteen::DISH])->select('id')->scalar($db);
            $at=WorldInteractionFixture\Clock::$at;
            $day=(new \DateTimeImmutable('@'.$at))->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(7,30);
            Clock::$at=$day->getTimestamp();
            $db->createCommand()->insert('world_canteen_lot',['world_id'=>$stock['root_id'],'owner_id'=>$stock['owner_user_id'],
                'kitchen_id'=>$node,'source_node'=>$node,'item_id'=>$id,'inventory_id'=>1,'inventory_revision'=>1,
                'recipe_revision'=>1,'roots'=>2,'cooked_op'=>bin2hex(random_bytes(16)),'cooked_at'=>Clock::$at-120,
                'expires_game_at'=>Clock::$at+80000,'delivered_op'=>bin2hex(random_bytes(16)),'delivered_at'=>Clock::$at-60,
                'state'=>'ready','remaining'=>1])->execute();
        };
        $sale();
        $menu=WorldFood::kitchen($db,$user,$node);
        $meal=['starts_at'=>$menu['meal']['current']['starts_at'],'unit_price'=>$menu['offer']['unit_price'],'share'=>'0.9000'];
        $quote=$panel()['quote'];
        economyCheck($quote['share']==='0.9000' && $quote['personal']==='7.1000','only missing cash is payable');
        $snapshot=static fn()=>[$wallet($user)->decimal(),$panel()['balance'],(int)$entries->count('*',$db),
            (int)(new Query())->from('economy_transfer')->count('*',$db),(int)(new Query())->from('world_canteen_lot')->where(['state'=>'ready'])->count('*',$db)];
        $prior=$snapshot();
        $attempt=static fn($key,$in)=>\common\modules\world\models\Command::run($user,$key,'world.food.consume',
            ['code'=>NpcCanteen::DISH,'kitchen_node_id'=>$node,'health_revision'=>$menu['health']['revision'],'purchase'=>$in],
            static fn($op)=>WorldFood::consume($db,$user,NpcCanteen::DISH,$menu['health']['revision'],$op,$node,$in));
        $key=bin2hex(random_bytes(16));
        economyReject(fn()=>$attempt(bin2hex(random_bytes(16)),['share'=>'1.0000']+$meal),'AID_CHANGED');
        economyCheck($prior===$snapshot(),'stale quote cannot debit or eat');
        $trial=$db->beginTransaction();
        try {
            (new \common\services\user\CreditLedger($db))->changeExact($user,'-0.1000','world_invest','Проверка перевода');
            economyCheck($panel()['quote']['status']==='withdrawal','outgoing transfers cannot manufacture need');
            economyReject(fn()=>$attempt(bin2hex(random_bytes(16)),['share'=>'1.0000']+$meal),'AID_CHANGED');
        } finally { $trial->rollBack(); }
        $trial=$db->beginTransaction();
        try { $attempt($key,$meal); } finally { $trial->rollBack(); }
        economyCheck($prior===$snapshot(),'rollback releases food, cash and limits');
        $paid=$attempt($key,$meal);
        $end=$snapshot();
        economyCheck($paid===$attempt($key,$meal) && $snapshot()===$end && $end[0]==='0.0000'
            && $end[1]===Money::parse($prior[1])->subtract(Money::parse('0.9000'))->decimal()
            && $end[2]===$prior[2]+1 && $end[4]===$prior[4]-1 && $panel()['meal']===47,
            'single service, same receipt on replay, user never receives the transfer');
        $audit=(new AidService($scope()))->panel(null,true)['audit'];
        economyCheck($audit['services']==='0.9000' && $audit['portions']===1 && $audit['stays']===0,'aggregate admin coverage');
        $inn=(int)(new Query())->from('world_node')->select('id')->where(['code'=>'npc-bot-inn','root_id'=>$aid->world])->scalar($db);
        $db->createCommand()->update('world_presence',['node_id'=>$inn,'walk_arrives_at'=>null],['user_id'=>$user])->execute();
        $hotel=new PublicInn($db);
        $offer=$hotel->offer($user,$aid->world);
        economyCheck($offer && $offer['available'] && $offer['aid']['share']==='1.0000','confirmed night shortfall');
        Clock::$at=$offer['starts_at']+1;
        $hotel->checkIn($user,$inn);
        $hotel->checkIn($user,$inn);
        economyCheck($panel()['night']===119 && $hotel->offer($user,$aid->world)['booked']
            && $wallet($user)->isZero() && $panel()['balance']===Money::parse($end[1])->subtract(Money::parse('1'))->decimal(),
            'one confirmed bed on double check-in');
        $last=$panel();
        $pay('10');
        economyCheck($panel()['balance']===Money::parse($last['balance'])->add(Money::parse('0.025'))->decimal(),
            'new work refills the shared pool even after a member had reached the initial cap');
        $call($user,'aid_leave',$panel()['token']);
        $before=$wallet($user);
        $pay('2');
        economyCheck(!$scope()->participating() && $wallet($user)->compare($before->add(Money::parse('2')))===0,'opt out and no further levy');
    } finally { $outer->rollBack(); Clock::$at=$at; $db->schema->refresh(); }
})();
