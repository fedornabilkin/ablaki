<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Node,WorldTime};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory,CraftInventory,CraftStorage,ProductionReservations};
use common\modules\world\modules\economy\models\domain\{BudgetDisbursement,EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\{CommandBus,GameError};
use yii\db\{Connection,Query};
use yii\web\HttpException;

/** Local operator transport only. The carrier never acquires ownership.
 * A shipment encumbers the original stack. Acceptance moves it once and
 * pays the exact kitchen hold. Cancellation merely removes the encumbrance. */
final class CanteenTransport
{
    private const TABLE = 'world_canteen_trip';

    public function __construct(private readonly Connection $db) {}

    private function closed(): array
    {
        return ['closed_at'=>time(),'active_order'=>null,'active_worker'=>null,'active_inventory'=>null];
    }

    public function expire(int $world): void
    {
        $db = $this->db;
        if (!$db->getTableSchema(self::TABLE)) return;
        $open = (new Query())->select('id')->from('world_canteen_freight')->where(['world_id'=>$world,'state'=>'open']);
        $db->createCommand()->update(self::TABLE,$this->closed(),['and',['world_id'=>$world,'closed_at'=>null],
            ['or',['<=','deadline',time()],['not in','freight_id',$open]]])->execute();
    }

    private function eligible(int $world, int $worker, int $site): ?array
    {
        $db = $this->db;
        $ticket = (new Query())->from('world_canteen_freight')->where(['world_id'=>$world,'state'=>'open'])
            ->andWhere(['>','expires_game_at',WorldTime::gameAt($db,time(),$world)])->orderBy('id')->one($db);
        if (!$ticket || $ticket['roots']<1 || $ticket['roots']>5) return null;
        $kitchen = NpcCanteen::place($db);
        if (!$kitchen || (int)$kitchen['id']!==(int)$ticket['kitchen_id'] || (int)$kitchen['owner_user_id']===$worker
            || !NpcCanteen::catalog($db,(int)$kitchen['id'])) return null;
        $policy = (new Query())->from('world_npc_policy')->where(['world_id'=>$world,'enabled'=>1,
            'site_node_id'=>$kitchen['parent_id'],'bot_user_id'=>$kitchen['owner_user_id']])->one($db);
        if (!$policy || !(new Query())->from('world_node_closure')->where(['ancestor_id'=>$policy['city_node_id'],
            'descendant_id'=>$site])->exists($db)) return null;
        $account = (int)(new EconomyHierarchy($db))->accounts((int)$kitchen['id'])['budget']['id'];
        if (!(new Query())->from(['c'=>'economy_spending_commitment'])
            ->innerJoin(['s'=>'economy_transfer'],'s.operation_id=c.operation_id AND s.destination_account_id=c.account_id')
            ->where(['c.id'=>$ticket['commitment_id'],'c.account_id'=>$account,'c.closed_at'=>null,
                'c.remaining_amount'=>$ticket['rate_cr'],'s.kind'=>'meal_purchase','s.id'=>$ticket['source_transfer']])->exists($db)) return null;
        return [$ticket,$policy,$account];
    }

    private function endpoints(array $policy, array $ticket, int $worker, ?array $trip): ?array
    {
        $db = $this->db;
        $owner = (int)$policy['bot_user_id'];
        $q = (int)$ticket['roots'];
        $store = new CraftStorage($db);
        $inventory = new CanonicalInventory($store);
        $bag = $inventory->backpack($worker);
        $limit = $bag ? (int)(new CraftInventory($store))->capacity($worker)['active_slots'] : 0;
        if (!$limit || (int)(new Query())->from('craft_inventory')->where(['storage_id'=>$bag['id']])
            ->andWhere(['>','item_quantity',0])->count('*',$db) >= $limit) return null;
        $to = (new Query())->select(['s.id','s.node_id','s.capacity'])->from(['s'=>'craft_storage'])
            ->innerJoin(['n'=>'world_node'],'n.id=s.node_id AND n.owner_user_id=s.owner_user_id')
            ->where(['s.kind'=>'stockpile','s.status'=>'active','s.owner_user_id'=>$owner,
                'n.parent_id'=>$policy['site_node_id'],'n.code'=>'npc-bot-warehouse','n.status'=>'active'])
            ->orderBy('s.id')->one($db);
        if (!$to || !NodeAvailability::activePath($db,(int)$to['node_id'])) return null;
        $slots=(new Query())->select('slot')->from('craft_inventory')->where(['storage_id'=>$to['id']])
            ->andWhere(['>','item_quantity',0])->column($db);
        $used=array_flip($slots);
        $position=1;
        while (isset($used[$position])) $position++;
        if ($position>(int)$to['capacity']) return null;
        $source = (new Query())->select(['i.id','s.node_id','g.id AS garden','i.item_quantity','l.harvested_at','l.spoiled_at'])
            ->from(['i'=>'craft_inventory'])->innerJoin(['s'=>'craft_storage'],'s.id=i.storage_id AND i.user_id=s.owner_user_id')
            ->innerJoin(['n'=>'world_node'],'n.id=s.node_id AND n.owner_user_id=i.user_id')
            ->innerJoin(['g'=>'world_node'],'g.id=n.parent_id AND g.owner_user_id=i.user_id')
            ->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')
            ->innerJoin(['l'=>'world_harvest_lot'],'l.inventory_id=i.id')
            ->innerJoin(['r'=>'world_harvest_result'],'r.operation_id=l.operation_id AND r.storage_id=i.storage_id AND r.item_id=i.item_id')
            ->innerJoin(['c'=>'world_crop_cycle'],'c.id=r.cycle_id')
            ->where(['g.code'=>'npc-bot-garden','g.parent_id'=>$policy['site_node_id'],'g.status'=>'active','c.owner_user_id'=>$owner,
                'n.node_type'=>'CHEST','n.status'=>'active','s.status'=>'active','s.kind'=>'stockpile',
                'i.user_id'=>$owner,'d.code'=>'world-carrot','d.active'=>1])
            ->andWhere(['>=','i.item_quantity',$q])->orderBy(['l.harvested_at'=>SORT_ASC,'i.id'=>SORT_ASC]);
        if ($trip) $source->andWhere(['i.id'=>$trip['inventory_id'],'s.node_id'=>$trip['source_id']]);
        $from=$source->one($db);
        if (!$from || !NodeAvailability::activePath($db,(int)$from['node_id'])) return null;
        $nodes = [(int)$from['node_id'],(int)$from['garden'],(int)$policy['site_node_id'],(int)$to['node_id']];
        if ((int)Node::visibleTo($worker)->andWhere(['id'=>$nodes])->count()!==4) return null;
        $occupied = (new ProductionReservations($db))->quantity((int)$from['id']);
        if (($trip && (int)$trip['inventory_id']!==(int)$from['id']) || $occupied!==($trip ? $q : 0) || GardenHarvest::spoiled($from,(int)$from['item_quantity'],time())) return null;
        if (!$trip) {
            $lots = (new GardenHarvest($db,new WorldFlags($db,\Yii::$app->getModule('world'))))->supplyLots($owner,['world-carrot'],false);
            $available = (new NpcProductionStock($db,$policy))->surplus('world-carrot',$lots,$q);
            if (!in_array((int)$from['id'],array_column($available,'id'),true)) return null;
        }
        if ($trip && (int)$trip['depot_id']!==(int)$to['id']) return null;
        if (!$trip) $inventory->inspectTransfer($owner,(int)$from['id'],(int)$to['id'],$position,$q);
        return [$nodes,$from,$to,$position];
    }

    /** Called only after existing rest, nutrition, login, safety and work rules. */
    public function step(int $user,int $site,array $state,int $seen,string $op,int $boundary): ?array
    {
        $db = $this->db;
        if (!$db->getTransaction()) throw new \LogicException('Worker transaction required');
        if (!$db->getTableSchema(self::TABLE) || !empty($state['step_id']) || !empty($state['hire_id']) || !empty($state['job_node'])) return null;
        $world = (int)$state['world_id'];
        $trip = (new Query())->from(self::TABLE)->where(['active_worker'=>$user,'world_id'=>$world])->one($db) ?: null;
        try {
            $outcome = $db->transaction(function () use ($db,$world,$user,$site,$seen,$trip,$op,$boundary) {
                if ($trip && ($seen >= $trip['opened_at'] || time() >= $trip['deadline'])) return null;
                $terms = $this->eligible($world,$user,$site);
                if (!$terms) return null;
                [$ticket,$policy,$account] = $terms;
                $owner = (int)$policy['bot_user_id'];
                $order = (int)$ticket['id'];
                if ($trip) {
                    if ($order !== (int)$trip['freight_id'] || (int)$trip['owner_id'] !== $owner ||
                        (int)$trip['quantity'] !== (int)$ticket['roots']) return null;
                } elseif ((new Query())->from(self::TABLE)->where(['active_order'=>$order])->exists($db)
                    || (new Query())->from(self::TABLE)->where(['worker_id'=>$user,'freight_id'=>$order])->exists($db)) return null;
                $presence = new WorldPresence($db);
                if (!$presence->timed() || $presence->working($user,time())) return null;
                $here = $presence->current($user);
                if ($here['journey']) {
                    return $trip && (int)$trip['walk_revision']===(int)$here['revision']
                        && (int)$trip['target_node']===(int)$here['journey']['target_node_id']
                        ? ['travel',(int)$trip['target_node'],null] : null;
                }
                if (!$here['node_id'] || !isset($here['position'])) return null;
                $plan = $this->endpoints($policy,$ticket,$user,$trip);
                if (!$plan) return null;
                [$nodes,$from,$to,$position] = $plan;
                [$source,$garden,$yard,$depot]=$nodes;
                if (!$trip && $here['node_id']!==$source) {
                    $target = match($here['node_id']) {
                        $yard,$garden => $source,
                        default => $yard,
                    };
                    $leg=$presence->step($user,$target,$here);
                    return ['travel',$leg['journey']['target_node_id'] ?? $target,null];
                }
                $index=array_search($here['node_id'],$nodes,true);
                if ($index===false || ($trip && ((int)$trip['target_node']!==$here['node_id']
                    || (int)$trip['walk_revision']!==(int)$here['revision']))) return null;
                $presence->requireAt($user,$here['node_id']);
                if (isset($nodes[$index+1])) {
                    $target=$nodes[$index+1];
                    $deadline=$trip ? (int)$trip['deadline'] : min($boundary,time()+600,WorldTime::realAt($db,(int)$ticket['expires_game_at']));
                    $leg=$presence->step($user,$target,$here);
                    if (($leg['journey']['target_node_id'] ?? $leg['node_id'])!==$target ||
                        ($leg['journey']['arrives_at'] ?? time())+30 >= $deadline)
                        throw new GameError('TRIP_EXPIRES','На рейс не хватает времени.',409);
                    $values = ['target_node'=>$target,'walk_revision'=>$leg['revision']];
                    if (!$trip) {
                        $db->createCommand()->insert(self::TABLE,$values+[
                            'world_id'=>$world,'owner_id'=>$owner,'worker_id'=>$user,'active_worker'=>$user,
                            'freight_id'=>$order,'active_order'=>$order,'inventory_id'=>$from['id'],'active_inventory'=>$from['id'],
                            'quantity'=>$ticket['roots'],'source_id'=>$source,'depot_id'=>$to['id'],
                            'started_op'=>$op,'opened_at'=>time(),'deadline'=>$deadline,
                        ])->execute();
                    } elseif ($db->createCommand()->update(self::TABLE,$values,['active_worker'=>$user,'id'=>$trip['id']])->execute()!==1)
                        throw new \RuntimeException('Freight leg changed');
                    return ['travel',$target,null];
                }
                if (!$trip || $here['node_id']!==$depot) return null;
                // Clear the private lock only within this same savepoint. On any
                // failure both inventory and wage revert before the attempt closes.
                if ($db->createCommand()->update(self::TABLE,$this->closed()+['paid_op'=>$op],
                    ['id'=>$trip['id'],'active_worker'=>$user,'active_order'=>$order])->execute()!==1) throw new \RuntimeException('Trip already closed');
                $store = new CraftStorage($db);
                $store->operationId = $op;
                $receipt = (new CanonicalInventory($store))->transfer($owner,(int)$from['id'],(int)$to['id'],$position,(int)$ticket['roots']);
                $payment=(new BudgetDisbursement($db))->wage($account,$user,Money::parse($ticket['rate_cr']),$op,
                    'canteen-freight','Подвоз урожая для столовой',(int)$ticket['commitment_id']);
                if ($db->createCommand()->update('world_canteen_freight',['state'=>'paid','closed_at'=>time()],
                    ['id'=>$order,'state'=>'open'])->execute()!==1) throw new \RuntimeException('Expired freight');
                $db->createCommand()->update(self::TABLE,['receipt_id'=>$payment],['id'=>$trip['id']])->execute();
                (new CommandBus($db,new WorldFlags($db,\Yii::$app->getModule('world'))))->emit($op,$owner,'world.harvest.withdraw',
                    WorldChanges::affected([$source,$depot,(int)$ticket['kitchen_id']],$receipt['changed_storage_ids']));
                return ['deliver_crop',$depot,null,null,null,['earned_cr'=>$ticket['rate_cr'],'quantity'=>(int)$ticket['roots']]];
            });
        } catch (GameError|HttpException $e) {
            if (($e instanceof GameError ? $e->status : $e->statusCode) >= 500) throw $e;
            $outcome = null;
        }
        if (!$outcome && $trip) {
            $db->createCommand()->update(self::TABLE,$this->closed(),['id'=>$trip['id'],'active_worker'=>$user])->execute();
        }
        return $outcome;
    }
}
