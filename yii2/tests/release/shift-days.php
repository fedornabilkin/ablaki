<?php
/** Optional long simulation. Only loaded inside the disposable automation fixture. */
use common\modules\world\models\domain\CharacterAutomation;
use common\modules\world\modules\economy\value\Money;
use WorldInteractionFixture\Clock;
use yii\db\Query;

$branch = $db->beginTransaction();
try {
    $db->createCommand()->delete('world_health_event',['and',$key,['>=','created_at',Clock::$at-86400]])->execute();
    $worker = new CharacterAutomation($db);
    $prev = null;
    $counts = [];
    $initialStock = $stock('classic-water');
    $node = (int)$water->id;
    $budget = static fn()=>Money::parse((string)(new Query())->select('amount')->from('economy_account')->where(['id'=>$terms['employment']['budget_id']])->scalar($db));
    $initialBudget = $budget();
    $paid = Money::parse('0');
    $batches = 0;
    $delivery = 0;
    $activity = (new Query())->from('world_automation')->where($key);
    $steps = (new Query())->from('world_source_work')->where(['user_id'=>$freshUser,'node_id'=>$node,'status'=>'completed']);
    $run = ['world'=>$world,'user'=>$freshUser];
    $lease = ['owner_user_id'=>$freshUser];
    for ($i=0; $i<=864; $i++) {
        Clock::$at = $shiftStart + $i*300;
        if ($i % 288 === 0) $worker = new CharacterAutomation($db);
        $previousCash = $balance();
        $previousStock = $stock('classic-water');
        $worker->perform($run,$lease);
        $s=$activity->one($db);
        $p=$s['phase'];
        $counts[$p]=1+($counts[$p]??0);
        if ($prev!==$p) {
            echo gmdate('j H:i',Clock::$at+10800)," ",$p," cr=",$balance()," stock=",$stock('classic-water'),"\n";
            $prev=$p;
            $worker->perform($run,$lease);
            if ($s!==$activity->one($db)) throw new RuntimeException('Repeated tick changed state.');
        }
        if ($stock('classic-water')!==$previousStock) {
            $row = (clone $steps)->andWhere(['completed_at'=>Clock::$at])->one($db);
            $result=json_decode($row['definition_json'],true,flags:JSON_THROW_ON_ERROR);
            $wage=Money::parse($result['employment']['reward_cr']);
            $output=$result['output']['classic-water'];
            if (Money::parse($previousCash)->add($wage)->compare(Money::parse($balance()))!==0
                || $previousStock+$output!==$stock('classic-water') || $prev==='rest') throw new RuntimeException('Shift delivery mismatch.');
            $batches++;
            $paid=$paid->add($wage);
            $delivery+=$output;
        }
    }
    $settled = (clone $steps)->andWhere(['>','completed_at',$shiftStart])->count('*',$db);
    $log = (new Query())->from('world_automation_log')->where($key+['kind'=>'source_completed','node_id'=>$node])->andWhere(['>','created_at',$shiftStart]);
    economyCheck($batches>0 && $batches===(int)$settled && $batches===(int)$log->count('*',$db)
        && $stock('classic-water')===$initialStock+$delivery && $budget()->add($paid)->compare($initialBudget)===0,
        "72h: $batches matching jobs and private receipts, $delivery water delivered, ".$paid->decimal()." Cr from employer");
    economyCheck(!array_diff(['gather','rest','lunch','travel','repair','source'],array_keys($counts))
        && !(new Query())->from('world_player_day')->where($key+['kind'=>['visit','manual']])->exists($db),
        'three unattended day/night cycles including return, lunch, work and repair');
    echo json_encode($counts),"\n";
} finally { $branch->rollBack(); Clock::$at=$shiftStart; }
