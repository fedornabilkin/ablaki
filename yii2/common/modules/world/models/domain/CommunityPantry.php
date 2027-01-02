<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\{CanonicalInventory,CraftInventory,CraftStorage};
use common\modules\world\modules\economy\models\domain\BudgetRules;
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\{Connection,Query};

/** A standing order is quoted only against actual carried goods. Acceptance,
 * delivery and settlement share a single owner command, with no unpaid hold. */
final class CommunityPantry
{
    public function __construct(private Connection $db,private int $user,private int $node) {}

    private function order(CanteenFund $fund,int $world): ?array
    {
        $db=$this->db;
        $store=new CraftStorage($db);
        $bag=(new CanonicalInventory($store))->backpack($this->user);
        if (!$bag) return null;
        $id=(int)$bag['id'];
        $units=array_slice(PaidCropJournal::current($db,$world,$this->user,$id),0,2);
        // A pair remains one dated lot. Never renew a mixed or expired batch.
        if (count($units)!==2 || $units[0]['harvested_at']!==$units[1]['harvested_at']
            || (int)$units[0]['harvested_at']>time()) return null;
        $item=(new Query())->from('craft_item')->where(['code'=>'world-carrot','active'=>1])->one($db);
        $limit=min((int)$bag['capacity'],(new CraftInventory($store))->capacity($this->user)['active_slots']);
        $groups=array_count_values(array_column($units,'active_inventory'));
        if (!$item || (int)(new Query())->from('craft_inventory')->where(['storage_id'=>$id,'item_id'=>$item['id'],
            'user_id'=>$this->user,'id'=>array_keys($groups)])->andWhere(['between','slot',1,$limit])->count('*',$db)!==count($groups)) return null;
        $source=new PantryDrying($db,$world,$this->user);
        if ($source->reserve($units,true,$free)) return null;
        $city=(int)(new Query())->select('city_node_id')->from('world_npc_policy')
            ->where(['world_id'=>$world,'enabled'=>1])->scalar($db);
        $area=(new Query())->select('descendant_id')->from('world_node_closure')->where(['ancestor_id'=>$city]);
        if (!(clone $area)->andWhere(['descendant_id'=>$this->node])->exists($db)) return null;
        $people=(int)(new Query())->from('world_membership')->where(['world_id'=>$world,'starter_site_id'=>$area])->count('*',$db);
        $unit=EconomyRuntime::current($db)['profile']['items']['world-carrot']['sale_price_cr']??null;
        if (!$unit || !$people) return null;
        $unit=Money::parse($unit);
        // No markup for reselling. Pay at most the lower evidenced unit cost.
        foreach ($units as $row) {
            $paid=Money::parse((string)$row['cost_cr']);
            if ($paid->compare($unit)<0) $unit=$paid;
        }
        $stock=$fund->summary();
        if ($unit->isNegative() || $unit->isZero()) return null;
        if ($fund->plan($people)->purchase($free+2,2,24*$people-$stock['roots'],$unit)!==2) return null;
        $price=$unit->multiply(2)->decimal();
        $expires=(int)$units[0]['harvested_at']+GardenHarvest::FRESH_SECONDS;
        $token=$this->token($stock,'deliver',[$id,$units,$price,$people]);
        return compact('units','groups','item','id')+['slots'=>min(500000,12*$people),'view'=>['price'=>$price,'expires_at'=>$expires,'token'=>$token]];
    }

    private function token(array $stock,string $kind,array $terms): string
    {
        return hash('sha256',json_encode([$kind,$this->node,$this->user,array_diff_key($stock,['revision'=>true]),$terms],JSON_THROW_ON_ERROR));
    }

    private function quote(bool $write): ?array
    {
        $db=$this->db;
        if (!$db->getTableSchema(CanteenFund::ENTRY) || !BudgetRules::installed($db)) return null;
        $place=NpcCanteen::place($db);
        if (!$place || (int)$place['id']!==$this->node || !($fund=CanteenFund::open($db,$place))) return null;
        $fund->expire($write);
        $stock=$fund->summary();
        $own=(int)$place['owner_user_id']===$this->user;
        $order=$own || $stock['liquid']==='0.0000' ? null : $this->order($fund,(int)$place['root_id']);
        $pair=$stock['roots'] ? $fund->pairs()->andWhere(['>','expires_at',time()])->one($db) : null;
        $meal=null;
        if ($pair && !$own) {
            $meal=['price'=>$fund->plan(0)->serving()->decimal(),'expires_at'=>(int)$pair['expires_at'],
                'token'=>$this->token($stock,'serve',[$pair['id'],$pair['expires_at']])];
        }
        $view=['roots'=>$stock['roots'],'liquid'=>$stock['liquid'],'meal'=>$meal,'order'=>$order['view']??null];
        return compact('view','fund','pair','order','place');
    }

    public function menu(): ?array
    {
        return $this->quote(false)['view']??null;
    }

    /** Only from WorldPantry after the normal timed presence and catalog checks. */
    public function run(string $action,string $token,string $op): array
    {
        if (!$this->db->getTransaction()) throw new \LogicException('Missing pantry transaction.');
        $q=$this->quote(true);
        $delivery=$action==='deliver';
        $offer=$q['view'][$delivery?'order':'meal']??null;
        if (!$offer || !hash_equals($offer['token'],$token) || $offer['expires_at']<=time()) {
            throw new GameError('PANTRY_CHANGED','Запас, срок или цена изменились. Обновите условия.',409);
        }
        $result=['paid_cr'=>$offer['price']];
        if ($delivery) {
            (new PantryDrying($this->db,(int)$q['place']['root_id'],$this->user))->spend($q['order'],$op);
            $q['fund']->accept($this->user,$op,Money::parse($offer['price']),$offer['expires_at'],$q['order']['slots']);
            return $result+['quantity'=>2,'changed_storage_ids'=>[$q['order']['id']]];
        }
        $q['fund']->serve($this->user,$op,$q['pair']);
        return $result+WorldFood::dryMeal($this->db,$this->user,$this->node,$op);
    }
}
