<?php
use yii\db\{Connection,Query};
use common\modules\world\support\GameError;
use common\modules\world\models\domain\{WorldTree,SurveyLine,CampSurveyGrants};
use common\modules\world\modules\craft\models\domain\{EquipmentPlacementPolicy,StorageAccessPolicy};

/** Item slots have a separate identity and constraints. No simulation of a paid transfer. */
final class SlotProjection
{
    public function __construct(private Connection $db) {}

    private function rows(string $table,array $where): array
    {
        return (new Query())->from($table)->where($where)->all($this->db);
    }

    public function inspect(array $camp,array $node): array
    {
        $id=(int)$node['id'];
        $owner=(int)$node['owner_user_id'];
        if (!$owner || $owner!=$camp['owner_user_id'] || $node['status']!=='active') return ['why'=>'owner'];
        $stores=$this->rows('craft_storage',['node_id'=>$id,'kind'=>'placement','status'=>'active']);
        if (count($stores)!==1) return ['why'=>'storage'];
        $s=$stores[0];
        $inventory=$this->rows('craft_inventory',['storage_id'=>$s['id'],'slot'=>13]);
        if (count($inventory)!==1 || $inventory[0]['user_id']!=$owner || $s['owner_user_id']!=$owner || $inventory[0]['item_quantity']!=1) return ['why'=>'quantity_or_owner'];
        $i=$inventory[0];
        $item=$this->rows('craft_item',['id'=>$i['item_id']])[0];
        $access=new StorageAccessPolicy($this->db);
        $policy=new EquipmentPlacementPolicy($this->db);
        $slots=array_column($this->rows('world_slot',['storage_id'=>$s['id'],'status'=>'active']),null,'position');
        if (!isset($slots[13])) return ['why'=>'source_slot'];
        try {
            $access->storage($owner,(int)$s['id'],true);
            (new WorldTree($this->db))->assertFreePosition($id,0,0,null,false);
            $policy->assertAllowed($item,$s,$slots[13],false);
        } catch (GameError|\yii\web\HttpException $error) { return ['why'=>'access']; }
        $units=array_column($this->rows('craft_equipment_instance',['inventory_id'=>$i['id'],'status'=>'active']),'id');
        if ($this->rows('inventory_reservation',['inventory_id'=>$i['id'],'released_at'=>null])
            || $this->rows('equipment_reservation',['instance_id'=>$units,'released_at'=>null])
            || $this->rows('equipment_reservation_guard',['instance_id'=>$units])
            || $this->rows('world_shelter_deployment',['active_instance_id'=>$units])) return ['why'=>'reserved'];
        $containers=$this->rows('craft_storage',['container_inventory_id'=>$i['id'],'status'=>'active']);
        foreach ($containers as $inner) if ($inner['owner_user_id']!=$owner) return ['why'=>'contents'];
        $kind=$item['storage_kind']==='chest'?'chest':($this->rows('craft_station',['item_id'=>$item['id'],'active'=>1])?'station':'furniture');
        $parents=[];
        foreach ($this->rows('world_map_cell',['parent_id'=>$camp['id']]) as $c) $parents[$c['x'].':'.$c['y']]=$c;
        $source=$parents[$node['position_x'].':'.$node['position_y']]??null;
        $cells=[]; $grid=SurveyLine::EMPTY;
        foreach ($this->rows('world_map_cell',['parent_id'=>$id]) as $c) {
            $cells[$c['x'].':'.$c['y']]=$c;
            $grid[SurveyLine::index($c['x'],$c['y'])]=$c['state']==='open'?'2':'1';
        }
        if (($source['state']??null)!=='open' || ($cells['0:0']['state']??null)!=='open') return ['why'=>'source'];
        $strip=CampSurveyGrants::forCell($source,$parents,CampSurveyGrants::read($source['survey_json'],SurveyLine::EMPTY),$grid,$node);
        $used=array_column($this->rows('craft_inventory',['storage_id'=>$s['id']]),'slot');
        $tree=new WorldTree($this->db);
        $best=null;
        foreach ($slots as $pos=>$slot) {
            if ($pos<1 || $pos>min(25,$s['capacity']) || in_array($pos,$used) || $pos===13
                || $slot['exposure_class']!==$slots[13]['exposure_class'] || in_array($pos-1,$strip,true)) continue;
            $x=($pos-1)%5-2; $y=intdiv($pos-1,5)-2;
            $old=$cells[$x.':'.$y]??null;
            if ($old && ($old['survey_json']!==null || ($old['state']!=='open' && ($old['state']!=='discovered' || (float)$old['price']>0)))) continue;
            $gift=($old['state']??null)!=='open';
            try {
                $tree->assertFreePosition($id,$x,$y);
                // Closed destination is only a projection. A real release must recheck after the free grant.
                $policy->assertAllowed($item,$s,$slot,!$gift);
            } catch (GameError|\yii\web\HttpException $error) { continue; }
            $score=[$x*$x+$y*$y,(int)$gift,$y,$x];
            if (!$best || $best['score']>$score) $best=['score'=>$score,'slot'=>$pos,'kind'=>$kind,
                'prior'=>$old['state']??'unexplored','contents'=>(int)(bool)$containers];
        }
        return $best??['why'=>'no_slot'];
    }
}
