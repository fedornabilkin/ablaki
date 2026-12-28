<?php
use common\modules\world\models\domain\{NpcInfrastructure,TestCountryCapital,TestWorldGeography};
use common\modules\world\modules\economy\models\domain\{BudgetFunding,EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use yii\db\Query;

(static function ($db) {
    $fixture = $db->beginTransaction();
    try {
        $policy = (new NpcInfrastructure($db))->policy();
        $bot = (int)$policy['bot_user_id'];
        $query = fn($table)=>(new Query())->from($table);
        $wallet = fn()=>(string)$query('persone')->select('credit')->where(['user_id'=>$bot])->scalar($db);
        $set = fn($amount)=>$db->createCommand()->update('persone',['credit'=>$amount],['user_id'=>$bot])->execute();
        $set('0');
        (new TestWorldGeography($db))->run();
        $ids = $query('world_node')->select(['id','code'])->where(['root_id'=>$policy['world_id']])->indexBy('code')->column($db);
        $budgets = new EconomyHierarchy($db);
        $account = fn($code)=>$budgets->accounts((int)$ids[$code])['budget'];
        $service = new TestCountryCapital($db);
        $set('5000');
        $op = bin2hex(random_bytes(16));
        $db->createCommand()->insert('game_operation',['id'=>$op,'user_id'=>$bot,'type'=>'fixture.capital','created_at'=>time()])->execute();
        $fund = new BudgetFunding($db);
        $prior = $query('economy_transfer')->where(['destination_account_id'=>$account('north-city')['id'],'kind'=>'personal_investment'])->sum('amount',$db);
        $need = Money::parse('560')->subtract(Money::parse((string)($prior ?? '0')));
        if (!$need->isZero()) $fund->contribute($bot,(int)$ids['north-city'],$need,'Fixture settlement contribution',$op);
        $fund->contribute($bot,(int)$ids['severia'],Money::parse('0.0002'),'Fixture existing balance',$op);
        $city = $account('north-city');
        foreach ([
            ['0','0.0000','2239.9998'], ['100.1234','0.0000','2139.8764'],
            ['1120','0.0000','1119.9998'], ['2239.9998','0.0000','0.0000'], ['3000','760.0002','0.0000'],
        ] as [$cash,$left,$issued]) {
            $tx = $db->beginTransaction();
            try {
                $set($cash);
                $result = $service->run();
                $mint = $query('economy_transfer')->where(['kind'=>'test_country_issue'])->sum('amount',$db);
                economyCheck($result['credited_cr']==='2239.9998' && $result['issued_cr']===$issued && $wallet()===$left
                    && Money::parse((string)($mint ?? '0'))->decimal()===$issued
                    && $result['debited_cr']===Money::parse($cash)->subtract(Money::parse($left))->decimal()
                    && $account('severia')['amount']==='1120.0000' && $account('yuzhnorechye')['amount']==='1120.0000'
                    && $account('north-city')===$city, 'only the exact country shortfall is issued for wallet '.$cash);
                $count = $query('economy_transfer')->count('*',$db);
                $set('5000');
                $again = $service->run();
                economyCheck(!$again['changed'] && $again['issued_cr']==='0.0000' && $again['debited_cr']==='0.0000'
                    && $wallet()==='5000.0000' && $query('economy_transfer')->count('*',$db)===$count,
                    'a later deposit never triggers a second country payment');
            } finally { $tx->rollBack(); }
        }
        $tx = $db->beginTransaction();
        try {
            $set('5000');
            $fund->contribute($bot,(int)$ids['severia'],Money::parse('1120'),'Fixture excess',$op);
            $fund->contribute($bot,(int)$ids['yuzhnorechye'],Money::parse('1120'),'Fixture exact',$op);
            $before = $wallet();
            economyCheck(!$service->run()['changed'] && $wallet()===$before && $account('severia')['amount']==='1120.0002',
                'funded countries retain existing capital and surplus');
        } finally { $tx->rollBack(); }
        $tx = $db->beginTransaction();
        try {
            $db->createCommand()->update('world_node',['plot_limit'=>65],['id'=>$ids['south-city']])->execute();
            try {
                $service->run();
                throw new RuntimeException('An unreviewed capacity change must stop issuance.');
            } catch (RuntimeException $error) {
                if ($error->getMessage()!=='Settlement capacity changed.') throw $error;
            }
        } finally { $tx->rollBack(); }
        $set('100');
        $db->createCommand()->update('economy_account',['amount'=>'1'],['id'=>$account('yuzhnorechye')['id']])->execute();
        $count = $query('economy_transfer')->count('*',$db);
        try {
            $service->run();
            throw new RuntimeException('An inconsistent country account must block both credits.');
        } catch (RuntimeException $error) {
            if ($error->getMessage()!=='Country ledger mismatch.') throw $error;
        }
        economyCheck($wallet()==='100.0000' && $account('severia')['amount']==='0.0002'
            && $query('economy_transfer')->count('*',$db)===$count, 'second country mismatch rolls back the first issuance and debit');
    } finally { $fixture->rollBack(); }
})($db);
