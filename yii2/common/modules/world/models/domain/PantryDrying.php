<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\{CanonicalInventory,CraftInventory,CraftStorage};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\{Connection,Query};

/** Only proven, already settled purchases carried to the kitchen. No tariff or new payment here. */
final class PantryDrying
{
    public function __construct(private Connection $db, private int $world, private int $user) {}

    public function reserve(array $units, bool $community=false, ?int &$freeStock=null): ?string
    {
        $db=$this->db;
        $city=(int)(new Query())->select('city_node_id')->from('world_npc_policy')
            ->where(['world_id'=>$this->world,'enabled'=>1])->scalar($db);
        if (!$city || !NpcMarket::at($city,true)->exists($db)) return 'MARKET_CLOSED';
        $scope=static fn()=>(new Query())->select('descendant_id')->from('world_node_closure')->where(['ancestor_id'=>$city]);
        $sources=array_unique(array_column($units,'source_node'));
        if ((int)$scope()->andWhere(['descendant_id'=>$sources])->count('*',$db)!==count($sources)) return 'DISTANT_SOURCE';
        $residents=(int)(new Query())->from('world_membership')
            ->where(['world_id'=>$this->world,'starter_site_id'=>$scope()])->count('*',$db);
        if (!$residents) return 'NO_DISTRICT';
        // Keep the district's working stock OUTSIDE this already purchased backpack.
        // Only fresh, uncommitted lots at the operator's public, active points count.
        $stock=NpcInfrastructure::saleStorages()->select(['i.id','i.item_quantity','s.node_id'])
            ->innerJoin(['i'=>'craft_inventory'],'i.storage_id=s.id AND i.user_id=s.owner_user_id')
            ->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')
            ->innerJoin(['l'=>'world_harvest_lot'],'l.inventory_id=i.id')
            ->andWhere(['s.node_id'=>$scope(),'d.code'=>'world-carrot','d.active'=>1])
            ->andWhere(['>','i.item_quantity',0])->andWhere(['>','l.harvested_at',time()-GardenHarvest::FRESH_SECONDS])
            ->andWhere(['<=','l.harvested_at',time()])
            ->andWhere(['not exists',(new Query())->from('inventory_reservation r')
                ->where('r.inventory_id=i.id AND r.released_at IS NULL')]);
        if ($db->getTableSchema('world_canteen_trip')) {
            $stock->andWhere(['not exists',(new Query())->from('world_canteen_trip t')->where('t.active_inventory=i.id')]);
        }
        $stock->andWhere(['not exists',(new Query())->from(['v'=>'world_node_closure'])
            ->innerJoin(['a'=>'world_node'],'a.id=v.ancestor_id')->where('v.descendant_id=s.node_id')
            ->andWhere(['or',['<>','a.status','active'],['<','a.condition',1]])]);
        $free=(int)$stock->sum('i.item_quantity',$db);
        $freeStock=$free;
        return $free>=($community ? 2*$residents : intdiv(8*$residents+4,5)) ? null : 'FRESH_RESERVE';
    }

    private function earnings(Money $cost, Money $meal): array
    {
        $db=$this->db;
        $last=(new Query())->from('world_pantry_job')->where(['world_id'=>$this->world,
            'user_id'=>$this->user,'intent'=>'dry','state'=>'done'])->orderBy('id DESC')->one($db);
        // A single cursor per cook. No bonus, return, own investment or pantry resale.
        $income=(new Query())->select(['latest'=>'MAX(t.id)','earned'=>'SUM(t.amount)'])->from(['t'=>'economy_transfer'])
            ->innerJoin(['a'=>'economy_account'],'a.id=t.source_account_id')
            ->innerJoin(['s'=>'economy_subject'],'s.id=a.subject_id')
            ->innerJoin(['n'=>'world_node'],'n.id=s.node_id')
            ->where(['t.destination_user_id'=>$this->user,'n.root_id'=>$this->world,
                't.kind'=>['resource_wage','construction_wage','repair_wage']])
            ->andWhere(['>','t.id',(int)($last['last_income']??0)])->one($db);
        $free=Money::parse((string)((new Query())->select('credit')->from('persone')
            ->where(['user_id'=>$this->user])->scalar($db) ?: '0'));
        if ($free->isNegative()) return ['problem'=>'PROTECTED_CASH'];
        // The purchase is already paid. Reconstruct pre-payment headroom for the
        // existing protection test only. No balance is credited by this calculation.
        $prior=$free->add($cost);
        $credit=DryingPlan::accrue($cost,$prior,Money::parse((string)($last['allowance']??'0')),
            Money::parse((string)($income['earned']??'0')),(int)($last['carry']??0));
        $reason=DryingPlan::moneyProblem($cost,$meal,$prior,$credit['allowance'],Money::parse('0'));
        if ($reason) return ['problem'=>$reason];
        return ['allowance'=>$credit['allowance']->subtract($cost)->decimal(),'carry'=>$credit['carry'],
            'last_income'=>(int)($income['latest']??$last['last_income']??0)];
    }

    public function quote(int $space, string $meal): array
    {
        $db=$this->db;
        $store=new CraftStorage($db);
        $pack=(new CanonicalInventory($store))->backpack($this->user);
        $id=(int)($pack['id']??0);
        $units=$id ? PaidCropJournal::current($db,$this->world,$this->user,$id) : [];
        $info=['roots'=>count($units)];
        if (count($units)!==DryingPlan::ROOTS) return $info+['problem'=>'SOURCE_SHORT'];
        if ($space<DryingPlan::PORTIONS) return $info+['problem'=>'NO_SPACE'];
        $item=(new Query())->from('craft_item')->where(['code'=>'world-carrot','active'=>1])->one($db);
        $limit=min((int)$pack['capacity'],(new CraftInventory($store))->capacity($this->user)['active_slots']);
        $groups=array_count_values(array_column($units,'active_inventory'));
        if (!$item || (int)(new Query())->from('craft_inventory')->where(['storage_id'=>$id,'item_id'=>$item['id'],
            'user_id'=>$this->user,'id'=>array_keys($groups)])->andWhere(['between','slot',1,$limit])->count('*',$db)!==count($groups)) {
            return $info+['problem'=>'INACTIVE_SLOT'];
        }
        $cost=Money::parse('0');
        foreach ($units as $unit) $cost=$cost->add(Money::parse((string)$unit['cost_cr']));
        $info['price']=$cost->decimal();
        if ($reason=$this->reserve($units)) return $info+['problem'=>$reason];
        $funding=$this->earnings($cost,Money::parse($meal));
        if (isset($funding['problem'])) return $info+$funding;
        $terms=hash('sha256',json_encode(['dry-v1',$id,$units,$meal,EconomyRuntime::current($db)['digest']],JSON_THROW_ON_ERROR));
        return $info+compact('terms','units','groups','item','funding','id');
    }

    public function spend(array $quote, string $op): void
    {
        $db=$this->db;
        $stock=new CraftStorage($db);
        $stock->operationId=$op;
        foreach ($quote['groups'] as $inventory=>$count) $stock->move($this->user,$quote['item'],-$count,$inventory);
        $ids=array_column($quote['units'],'id');
        if ((int)(new Query())->from('world_paid_root_unit')->where(['id'=>$ids,'closed_as'=>'removed',
            'active_inventory'=>null])->count('*',$db)!==count($ids)) {
            throw new GameError('PANTRY_CHANGED','Состав стопки изменился. Проверьте сырьё.',409);
        }
        $db->createCommand()->batchInsert('world_pantry_input',['receipt','root_id'],
            array_map(static fn($id)=>[$op,$id],$ids))->execute();
    }
}
