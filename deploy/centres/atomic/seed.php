<?php
use yii\db\Query;
use common\modules\world\models\domain\SurveyLine;

// Synthetic aggregate layout only. Every row below is created inside a fresh disposable database.
$db->transaction(static function ($db) {
    $get=static fn($table,$criteria)=>(new Query())->from($table)->where($criteria)->one($db);
    $add=static function ($table,$fields) use ($db) {
        unset($fields['id']);
        $db->createCommand()->insert($table,$fields)->execute();
        return (int)$db->getLastInsertID();
    };
    $camp=$get('world_node',['id'=>49]);
    if ($camp['plot_kind']!=='campsite' || $get('world_node',['code'=>'yard-0']) ||
        $get('world_node',['id'=>51])['template_id']!=38) throw new RuntimeException('Unexpected fixture');
    $node=static function ($base,$parent,$code,$x,$y,$extra=[]) use ($db,$get,$add) {
        $p=$get('world_node',['id'=>$parent]);
        $row=$extra+['code'=>$code,'slug'=>$code,'name'=>$code,'status'=>'active','visibility'=>'public','revision'=>1,
            'position_x'=>$x,'position_y'=>$y,'depth'=>$p['depth']+1,'parent_id'=>$parent,'owner_user_id'=>$p['owner_user_id'],
            'map_width'=>5,'map_height'=>5,'map_origin_x'=>-2,'map_origin_y'=>-2,'footprint_json'=>null]+$get('world_node',['id'=>$base]);
        $id=$add('world_node',$row);
        $db->createCommand('INSERT INTO world_node_closure(ancestor_id,descendant_id,distance)
            SELECT ancestor_id,CAST(:id AS integer),distance+1 FROM world_node_closure WHERE descendant_id=:parent UNION ALL SELECT CAST(:id AS integer),CAST(:id AS integer),0',
            [':id'=>$id,':parent'=>$parent])->execute();
        return $id;
    };
    $cell=static function ($parent,$x,$y,$state='open',$paid=false,$survey=null) use ($add) {
        $add('world_map_cell',['parent_id'=>$parent,'x'=>$x,'y'=>$y,'state'=>$state,'price'=>$paid?'2.0000':'0.0000',
            'survey_json'=>$survey,'created_at'=>time()-1800,'updated_at'=>time()-1800]);
    };
    // Leave the original synthetic world intact. The exercise uses just the newly created subtree.
    $n=$paid=0;
    $sites=[[1,1],[1,-1],[-1,-1],[-1,1],[0,2]];
    $line=SurveyLine::entry(1,0);
    $slots=['classic-chest','classic-bench','classic-bed','classic-campfire'];
    foreach ($sites as $j=>[$sx,$sy]) {
        $user=($j%2)?9004:9001;
        $site=$node(49,4,'yard-'.$j,$sx,$sy,['owner_user_id'=>$user]);
        for ($k=0;$k<($j<2?16:($j===4?13:14));++$k) {
            $x=$k%5-2; $y=intdiv($k,5)-2;
            $owned=$k<($j===0?13:12);
            $cell($site,$x,$y,$owned?'open':'discovered',$owned && ++$paid<=40,json_encode(['entry'=>$line,'grid'=>$line]));
            if ($k>=($j===0?9:8)) continue;
            $i=$n++;
            $map=$node($i<2?11:51,$site,'court-'.$i,$x,$y);
            foreach ([-2,-1,0] as $a) $cell($map,$a,0);
            if ($i<10) $cell($map,2,2,'open',$i<5);
            if ($i<23) $cell($map,2,-2,'discovered');
            if (in_array($i,[0,14,16],true)) $cell($map,0,-1,'discovered');
            if ($i<14 || ($i>=18 && $i<22)) {
                $c=$node($i<2?54:52,$map,'child-'.$i,$i<14?0:-2,0,$i<2?['garden_node_id'=>$map,'unlocked'=>1]:[]);
                for ($v=-2;$v<=2;++$v) for ($u=-2;$u<=2;++$u) $cell($c,$u,$v);
            }
            if ($i<14 || $i>=18) continue;
            $code=$slots[$i-14];
            $def=$get('craft_item',['code'=>$code]);
            $store=$add('craft_storage',['kind'=>'placement','identity_key'=>'placement:node:'.$map,'node_id'=>$map,'owner_user_id'=>$user,'capacity'=>25]);
            for ($slot=1;$slot<=25;++$slot) $db->createCommand()->insert('world_slot',[
                'storage_id'=>$store,'position'=>$slot,'code'=>'interior-'.$slot,'slot_type'=>'equipment','size'=>1,
                'exposure_class'=>$code==='classic-bed'?'indoor':'outdoor','compatibility_json'=>'{}'])->execute();
            $inv=$add('craft_inventory',['storage_id'=>$store,'slot'=>13,'item_id'=>$def['id'],'item_quantity'=>1,'user_id'=>$user]);
            if ($code==='classic-chest') {
                $db->createCommand()->insert('craft_container',['id'=>$inv,'user_id'=>$user,'capacity'=>5,'durability'=>67,'max_durability'=>100])->execute();
                $box=$add('craft_storage',['kind'=>'chest','identity_key'=>'chest:'.$inv,'owner_user_id'=>$user,'container_inventory_id'=>$inv,'capacity'=>5]);
                $add('craft_inventory',['storage_id'=>$box,'slot'=>1,'container_id'=>$inv,'item_id'=>1,'item_quantity'=>1,'user_id'=>$user]);
            } else {
                $add('craft_equipment_instance',['inventory_id'=>$inv,'origin_inventory_id'=>$inv,'unit_ordinal'=>1,'item_id'=>$def['id']]);
            }
        }
    }
    check($n===41,'synthetic 5 camps, 41 yards and 18 interior maps');
});
