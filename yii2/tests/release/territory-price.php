<?php
use common\modules\world\models\domain\{SurveyLine, TerritoryPrice, WorldMapCells};
use yii\db\Query;

(static function ($api,$point,$read,$strip,$token) {
    $db = $api->db;
    $site = $api->site;
    $where = ['parent_id'=>$site]+$point;
    $path = "nodes/$site/map-buy";
    $bulk = ['cells'=>[$point],'top_up'=>true];
    $one = ['path'=>[$point],'cells'=>[['x'=>-2,'y'=>-2]],'top_up'=>true];
    $offer = static fn()=> $strip($read(9004))['offer'];
    $price = $offer();
    economyCheck($price['known']===3 && $api->request("$path-preview",$bulk,$token,422)->code==='TERRITORY_INCOMPLETE','no early purchase');
    $grid = str_replace('0','1',SurveyLine::entry(1,0));
    $load = static function ($data) use ($db,$where) {
        $db->createCommand()->update('world_map_cell',['survey_json'=>json_encode($data)],$where)->execute();
    };
    $repair = new \common\modules\world\models\domain\TerritoryUpgrade($db);
    $readRow = static fn()=>(new Query())->from('world_map_cell')->where($where)->one($db);
    $id = (int)$readRow()['id'];
    $trial = $db->beginTransaction();
    try {
        $load(['grid'=>$grid]);
        economyCheck($repair->preview($id)['status']==='incomplete','only 25 owned shares qualify');
        $load(['grid'=>SurveyLine::OWNED,'transactions'=>[['price'=>'0.0800']]]);
        $plan = $repair->preview($id);
        economyCheck($plan['status']==='promote' && $readRow()===$plan['row'],'preview is read only');
        $race = $db->beginTransaction();
        $db->createCommand()->update('world_map_cell',['state'=>'open','price'=>'1.0000'],$where)->execute();
        try { $repair->apply($plan); throw new LogicException('lost purchase'); }
        catch (RuntimeException $error) { economyCheck($error->getMessage()==='Stale plan' && $readRow()['price']==='1.0000','concurrent payment preserved'); }
        $race->rollBack();
        $repair->apply($plan);
        $after = $readRow();
        $repair->apply($repair->preview($id));
        economyCheck($after['state']==='open' && $after===$readRow() && $after['survey_json']===$plan['row']['survey_json']
            && $after['price']===$plan['row']['price'] && $after['operation_id']===$plan['row']['operation_id'],'promotion preserves history on replay');
    } finally { $trial->rollBack(); }
    foreach (['whole','parts','historic'] as $mode) {
        $tx = $db->beginTransaction();
        try {
            $load(['grid'=>$grid,'entry'=>SurveyLine::entry(1,0)]);
            $rest = [];
            foreach (str_split($grid) as $i=>$state) if ($state==='1' && $i) $rest[] = ['x'=>$i%5-2,'y'=>intdiv($i,5)-2];
            $preview = $api->request("$path-preview",$bulk,$token);
            economyCheck($price['remaining']===$preview->terms->price,'display and server agree');
            if ($mode==='historic') {
                $load(['grid'=>substr_replace($grid,'2',0,1),'transactions'=>[['price'=>'99.0000']]]);
                economyCheck($offer()['remaining']==='0.0000','no debt after a high historic price');
                $r = $api->quoted($path,$bulk,$token);
                economyCheck($r->amount==='0.0000','no negative payment, debit or issuance');
            } else {
                $r = $api->quoted($path,$one,$token);
                economyCheck($r->amount===$price['parts'][0],'one share charged at its quoted price');
                $body = $bulk+['request_key'=>'race-territory-quote-01','quote_id'=>$preview->quote_id,'expected_revisions'=>(array)$preview->expected_revisions];
                $api->request($path,$body,$token,409);
                $new = $mode==='parts' ? ['cells'=>$rest]+$one : $bulk;
                $s = $api->quoted($path,$new,$token);
                $money = \common\modules\world\modules\economy\value\Money::class;
                economyCheck($money::parse($r->amount)->add($money::parse($s->amount))->decimal()===$price['remaining'],'partial and full payments agree');
            }
            $row = (new Query())->from('world_map_cell')->where($where)->one($db);
            economyCheck($row['state']==='open' && $strip($read(9004))['grid']===SurveyLine::OWNED
                && count($strip($read(9004))['below'])===25,'all 25 shares open the parent and 625 interiors');
            $api->request("$path-preview",$bulk,$token,422);
        } finally { $tx->rollBack(); }
    }
    // Continue the established legacy scenario as an already purchased plot.
    $db->createCommand()->update('world_map_cell',['state'=>'open','price'=>'2.0000'],$where)->execute();
})($api,$point,$read,$strip,$token);
