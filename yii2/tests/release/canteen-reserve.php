<?php
use common\modules\world\models\domain\CanteenReserveSource;
use common\modules\world\modules\economy\value\Money;
use yii\db\Query;

(static function () use ($db,$receipt,$id,$wallet) {
    $zero=Money::parse('0');
    $source=new CanteenReserveSource($db);
    $transfer=(int)$receipt['transfer_id'];
    $operation=$receipt['sale_op'];
    $review=static fn()=>$source->review($transfer,$operation,$zero,$zero,0);
    $trial=$db->beginTransaction();
    try {
        $db->createCommand()->update('economy_account',['amount'=>'1000.0000'],['id'=>$id])->execute();
        $read=static fn()=>[$wallet(),(new Query())->from('economy_account')->where(['id'=>$id])->one($db),
            (new Query())->from('economy_transfer')->count('*',$db),
            (new Query())->from('economy_spending_commitment')->count('*',$db)];
        $before=$read();
        $first=$review();
        economyCheck($first && $first['net']==='7.2000' && $first['replacement']==='5.0000'
            && $first['carriage']==='1.5000' && $first['upper_bound']==='0.0720'
            && $first['available']==='998.5000','only new meal proceeds qualify after input and freight costs');
        economyCheck($first===$review() && $before===$read(),'repeating a shadow check leaves accounts and commitments unchanged');
        economyCheck(!$source->review($transfer,str_repeat('x',32),$zero,$zero,0)
            && !$source->review($transfer+1,$operation,$zero,$zero,0),'a different transfer or operation grants nothing');
        $db->createCommand()->update('economy_account',['amount'=>'1.5000'],['id'=>$id])->execute();
        economyCheck($review()['upper_bound']==='0.0000','no spendable money behind an existing hold');
        $db->createCommand()->update('economy_transfer',['kind'=>'crop_purchase'],['id'=>$transfer])->execute();
        economyCheck($review()===null,'sale of other goods cannot fund the public reserve');
    } finally { $trial->rollBack(); }
})();
