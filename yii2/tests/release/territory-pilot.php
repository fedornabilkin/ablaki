<?php
use common\modules\world\models\domain\{TerritoryPilot,WorldFlags};
use yii\db\Query;

(static function ($api,$site,$token) {
    $db = $api->db;
    $transaction = $db->beginTransaction();
    $previous = getenv('WORLD_TERRITORY_DEMO');
    $mode = getenv('WORLD_TEST_MODE');
    try {
        $pilot = new TerritoryPilot($db);
        $flags = new WorldFlags($db,Yii::$app->getModule('world'));
        $now = time();
        putenv('WORLD_TERRITORY_DEMO');
        economyCheck(!$pilot->tick(9004,$site,$flags,$now),'no autonomous development by default');
        putenv("WORLD_TERRITORY_DEMO=9004:$site");
        putenv('WORLD_TEST_MODE=1');
        economyCheck(!$pilot->tick(9001,$site,$flags,$now),'another identity cannot use demo rights');
        $db->createCommand()->delete('world_presence',['user_id'=>9004])->execute();
        $db->createCommand()->insert('world_presence',['user_id'=>9004,'node_id'=>$site,'revision'=>1,'seen_at'=>$now])->execute();
        $active = (new Query())->from('world_source_work')->where(['user_id'=>9004])->andWhere(['not',['active_key'=>null]]);
        if ($active->exists($db)) {
            economyCheck(!$pilot->tick(9004,$site,$flags,$now),'active gathering preempts territory work');
            $db->createCommand()->update('world_source_work',['active_key'=>null],['user_id'=>9004])->execute();
        }
        $profession = (int)(new Query())->select('id')->from('profession')->where(['code'=>'explorer','status'=>'published'])->scalar($db);
        $api->quoted("professions/$profession/enroll",[],$token);
        $actor = (int)(new Query())->select('id')->from('game_actor')->where(['user_id'=>9004,'kind'=>'player'])->scalar($db);
        $db->createCommand()->update('actor_profession',['level'=>2],['actor_id'=>$actor,'profession_id'=>$profession])->execute();
        // Repurpose the synthetic forest as an older untemplated building for the first-placement case.
        $db->createCommand()->update('world_node',['template_id'=>null],['parent_id'=>$site,'status'=>'active','position_x'=>0,'position_y'=>0])->execute();
        $api->fund($site,9004,'55');
        $wallet = static fn()=>(new Query())->select('credit')->from('persone')->where(['user_id'=>9004])->scalar($db);
        $before = $wallet();
        $commands = static fn()=>(new Query())->from('game_command')->where(['user_id'=>9004])->count('*',$db);
        $n = $commands();
        foreach (array_merge(array_fill(0,23,'yard_explore'),['yard_buy','yard_place']) as $i=>$phase) {
            $at = $now+300*$i;
            if ($phase==='yard_buy') {
                $trial = $db->beginTransaction();
                try {
                    $account = (new \common\modules\world\modules\economy\models\domain\EconomyHierarchy($db))->accounts($site)['budget'];
                    $db->createCommand()->update('economy_account',['reserved'=>$account['amount']],['id'=>$account['id']])->execute();
                    $count = $commands();
                    economyCheck($pilot->tick(9004,$site,$flags,$at)==='yard_wait' && $wallet()===$before && $commands()===$count,
                        'reserved credits do not finance expansion, no personal fallback or command on failure');
                } finally { $trial->rollBack(); }
            }
            $result=$pilot->tick(9004,$site,$flags,$at);
            if ($result!==$phase) throw new RuntimeException("Unexpected demo step $i: ".($result??'idle'));
            if ($pilot->tick(9004,$site,$flags,$at)!==null) throw new RuntimeException('Duplicate demo step.');
        }
        economyCheck($wallet()===$before && $commands()==$n+25,'demo: one camp survey, 22 child surveys, purchase and placement without wallet top-up');
        economyCheck(!$pilot->tick(9004,$site,$flags,$now+9000) && (new Query())->from('world_build')
            ->where(['parent_id'=>$site,'status'=>'building'])->count('*',$db)==1,'active construction prevents duplicate projects');
    } finally {
        putenv($previous===false?'WORLD_TERRITORY_DEMO':'WORLD_TERRITORY_DEMO='.$previous);
        putenv($mode===false?'WORLD_TEST_MODE':'WORLD_TEST_MODE='.$mode);
        $transaction->rollBack();
    }
})($api,$site,$token);
