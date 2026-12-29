<?php
use common\modules\world\models\domain\SurveyLine;
use yii\db\Query;

(static function () use ($db,$siteId,$freshUser,$key,$start,$world,$manualPickup,$freshStock,$tick) {
    $tx = $db->beginTransaction();
    $previous = getenv('WORLD_TERRITORY_DEMO');
    $mode = getenv('WORLD_TEST_MODE');
    try {
        putenv("WORLD_TERRITORY_DEMO=$freshUser:$siteId");
        putenv('WORLD_TEST_MODE=1');
        require_once dirname(__DIR__,2).'/console/world-migrations/m261229_080000_camp_survey.php';
        (new m261229_080000_camp_survey(['db'=>$db,'compact'=>true]))->up();
        $db->schema->refresh();
        $manualPickup();
        // Empty job market in this disposable settlement.
        $db->createCommand()->update('world_node',['template_id'=>null],['status'=>'active'])->execute();
        $db->createCommand()->delete('world_presence',['user_id'=>$freshUser])->execute();
        $db->createCommand()->insert('world_presence',['user_id'=>$freshUser,'node_id'=>$siteId,'revision'=>1,'seen_at'=>$start])->execute();
        $db->createCommand()->update('world_source_work',['active_key'=>null],['user_id'=>$freshUser])->execute();
        $db->createCommand()->update('world_node',['template_id'=>null,'condition'=>new yii\db\Expression('max_condition')],['parent_id'=>$siteId])->execute();
        $db->createCommand()->update('world_player_health',['hp'=>100],$key)->execute();
        $db->createCommand()->delete('world_health_event',$key)->execute();
        $freshStock->move($freshUser,(new Query())->from('craft_item')->where(['code'=>'world-travel-ration'])->one($db),2);
        $db->createCommand()->delete('world_automation',$key)->execute();
        $db->createCommand()->insert('world_automation',$key+['until_at'=>$start+1200,'tick_at'=>$start-1])->execute();
        $db->createCommand()->insert('world_map_cell',['parent_id'=>$siteId,'x'=>1,'y'=>1,'state'=>'discovered',
            'created_at'=>$start,'updated_at'=>$start,'survey_json'=>json_encode(['grid'=>SurveyLine::entry(1,0)])])->execute();
        $result=$tick();
        economyCheck($result['phase']==='yard_explore','idle worker chooses a single survey, got '.$result['phase']);
        $count = static fn()=>(new Query())->from('game_command')->where(['user_id'=>$freshUser])->andWhere(['like','request_key','yard_demo_'])->count('*',$db);
        $db->createCommand()->update('world_automation',['due_at'=>0],$key)->execute();
        $tick();
        economyCheck($count()==1,'immediate repeat does not spend a second action');
    } finally {
        putenv($previous===false?'WORLD_TERRITORY_DEMO':'WORLD_TERRITORY_DEMO='.$previous);
        putenv($mode===false?'WORLD_TEST_MODE':'WORLD_TEST_MODE='.$mode);
        $tx->rollBack();
        $db->schema->refresh();
    }
})();
