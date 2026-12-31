<?php
/** Inside world-character-automation.php, after a delivered batch and renewal of the same job. */
use common\modules\world\models\domain\WorldSources;
use common\modules\world\modules\economy\value\Money;
use common\services\user\UserActivity;
use WorldInteractionFixture\Clock;
use yii\db\Query;

(static function () use ($db,$key,$freshUser,$balance,$stock,$tick,$target,$water,$op,$inventory,$hire,$rules,$world,$terms) {
    $shiftStart = Clock::$at;
    $node = (int)$water->id;
    $active = (new Query())->from('world_source_work')->where(['active_key'=>$freshUser.':'.$node])->one($db);
    $batch = json_decode($active['definition_json'], true, flags: JSON_THROW_ON_ERROR);
    $account = ['id'=>$batch['employment']['budget_id']];
    $hold = ['id'=>$batch['employment']['commitment_id']];
    $held = static fn()=>(new Query())->from('economy_spending_commitment')->where($hold)->one($db);
    $salary = Money::parse($batch['employment']['reward_cr']);
    $cash = Money::parse($balance());
    $delivered = $batch['output']['classic-water'];
    $unavailable = static fn()=>WorldSources::state($node,$freshUser)['employment'];
    foreach (['storage_full','storage_missing','budget','manual','tool'] as $problem) {
        $branch=$db->beginTransaction();
        try {
            // The food suite uses the same user and advances its clock past this shift.
            $db->createCommand()->delete('world_health_event',['and',$key,['>=','created_at',Clock::$at-86400]])->execute();
            if ($problem==='budget') {
                $db->createCommand()->update('economy_account',['amount'=>new \yii\db\Expression('[[reserved]]')],$account)->execute();
            } elseif ($problem==='storage_full') {
                $item=(new Query())->from('craft_item')->where(['code'=>'classic-water'])->one($db);
                $limit=$inventory->stackSize($target,$item);
                $db->createCommand()->update('craft_storage',['capacity'=>1],['id'=>$target['id']])->execute();
                $db->createCommand()->update('craft_inventory',['item_quantity'=>$limit],['storage_id'=>$target['id'],'slot'=>1])->execute();
            } elseif ($problem==='storage_missing') {
                $db->createCommand()->update('world_node',['condition'=>0],['id'=>$target['node_id']])->execute();
            } elseif ($problem==='tool') {
                $db->createCommand()->update('world_source_work',['definition_json'=>json_encode(array_replace($batch,['tools'=>['classic-axe']]))],['id'=>$active['id']])->execute();
            } else {
                UserActivity::touch($db,$freshUser,Clock::$at+1);
            }
            $before=$stock('classic-water');
            $reserve=$held();
            if (str_starts_with($problem,'storage_')) {
                $read=$unavailable();
                economyCheck(!$read['available'] && $read['reason'] && !$read['storages'], "$problem: accepted work is unavailable on the read side, without a private storage list");
                economyReject(fn()=>WorldSources::start($node,$freshUser,$op,'gather-water',null,null,true),
                    $problem==='storage_full'?'EMPLOYER_STORAGE_FULL':'EMPLOYER_STORAGE_REQUIRED');
            }
            Clock::$at+=180;
            $firstTick=$tick();
            $tick();
            if ($problem==='budget') {
                Clock::$at+=180;
                $fallback=$tick();
                $released=array_filter($fallback['diary'],static fn($e)=>$e['kind']==='released' && $e['node_id']===$node && ($e['facts']['reason']??null)==='insufficient_budget');
                economyCheck(count($released)===1 && !$fallback['job_node'] && $fallback['phase']==='repair'
                    && $firstTick['phase']==='travel' && $held()['closed_at'] && $before+$delivered===$stock('classic-water')
                    && $cash->add($salary)->compare(Money::parse($balance()))===0,
                    'the last funded batch is delivered once, with one budget release reason and travel before alternative repair');
                continue;
            }
            economyCheck($before===$stock('classic-water') && $cash->compare(Money::parse($balance()))===0 && $reserve===$held()
                && $firstTick['job_node']===$node && (int)(new Query())->select('hire_id')->from('world_automation')->where($key)->scalar($db)===(int)$hire,
                "$problem: no undelivered wages, duplicate production, lost reservation or lost hire");
            if ($problem==='manual') {
                Clock::$at=$shiftStart+$rules['absence_seconds'];
                economyCheck($firstTick['phase']==='manual' && $tick()['phase']==='manual','closing the tab does not bypass the manual grace period');
                Clock::$at+=31;
                economyCheck($tick()['phase']==='source' && $stock('classic-water')===$before, 'the same assignment resumes without crediting time under manual control');
            } elseif ($problem==='tool') {
                economyCheck($firstTick['phase']==='missing_tool','a missing tool pauses the accepted job');
            } else {
                Clock::$at+=30;
                $waiting=$tick();
                $notices=array_filter($waiting['diary'],static fn($e)=>$e['kind']==='needs_help' && ($e['facts']['reason']??null)===$problem);
                economyCheck($waiting['phase']==='blocked' && count($notices)===1,"$problem: one specific notice during repeated waits");
                if ($problem==='storage_missing') $db->createCommand()->update('world_node',['condition'=>1],['id'=>$target['node_id']])->execute();
                else $db->createCommand()->update('craft_storage',['capacity'=>$target['capacity']],['id'=>$target['id']])->execute();
                Clock::$at+=30;
                economyCheck($unavailable()['available'] && $tick()['phase']==='source' && $reserve===$held(), "$problem: capacity restored, same paid batch resumes");
                Clock::$at+=180;
                $tick(); $tick();
                economyCheck($stock('classic-water')===$before+$delivered && $cash->add($salary)->compare(Money::parse($balance()))===0, "$problem: one actual delivery and wage on recovery");
            }
        } finally { $branch->rollBack(); Clock::$at=$shiftStart; }
    }

    if (getenv('ABL_TEST_OFFLINE_DAYS') === '1') require __DIR__.'/shift-days.php';
})();
