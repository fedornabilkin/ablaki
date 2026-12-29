<?php
use common\modules\world\models\domain\{WorldMapCells,WorldAccessPolicy,WorldFlags,SurveyLine};
use yii\db\Query;

(static function ($db,$site,$user) {
    $map = new WorldMapCells($db,new WorldFlags($db,Yii::$app->getModule('world')),new WorldAccessPolicy($user));
    $table = 'world_map_cell';
    foreach ([true,false] as $same) {
        $point = ['x'=>($same ? 1 : -1),'y'=>0];
        $grid = str_replace('0','1',SurveyLine::entry($point['x'],0));
        $where = ['parent_id'=>$site]+$point;
        if ((new Query())->from($table)->where($where)->exists($db)) throw new RuntimeException('Race fixture expects an unoccupied plot');
        $db->createCommand()->insert($table,$where+['state'=>'discovered','created_at'=>time(),'updated_at'=>time(),
            'survey_json'=>json_encode(['grid'=>$grid])])->execute();
        $input = $map->input($site,['top_up'=>true,'cells'=>[$point]]);
        $orders = [];
        for ($i=0;$i<6;$i++) {
            if (!$same || !$i) $quote = $map->preview($user,$input,'buy');
            $orders[]=['input'=>$input,'user_id'=>$user,'quote_id'=>$quote['quote_id'],'expected_revisions'=>(array)$quote['expected_revisions']];
        }
        $fees = static fn()=>(int)(new Query())->from('economy_transfer')->where(['kind'=>'mandatory_fee'])->count('*',$db);
        $before = $fees();
        $result = economyRace('territory',$same,[],$orders);
        $ok = array_filter($result,fn($r)=>$r['status']==='ok');
        $cell = (new Query())->from($table)->where($where)->one($db);
        $op = array_values(array_unique(array_column($ok,'operation_id')));
        economyCheck(count($ok)===($same?6:1) && $op===[$cell['operation_id']] && $cell['state']==='open'
            && $cell['price']===$quote['terms']['price'] && $cell['price']>'0.0000'
            && $fees()===$before+1 && (new Query())->from('economy_transfer')->where(['operation_id'=>$op[0],
                'kind'=>'mandatory_fee','amount'=>$cell['price']])->count('*',$db)==1
            && (new Query())->from('game_outbox')->where(['operation_id'=>$op[0],'event_type'=>'world.map.buy'])->count('*',$db)==1,
            $same ? 'six simultaneous retries return the same purchase' : 'six competing quotes settle exactly once');
    }
})($db,$siteId,$freshUser);
