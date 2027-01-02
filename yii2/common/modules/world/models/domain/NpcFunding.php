<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\modules\economy\models\domain\{BudgetFunding, BudgetSpending, EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\{CanonicalJson, Locks};
use yii\db\{Connection, Expression, Query};

/** Sale-backed funding authority, separate from the bot's existing wallet. Never mints credits. */
final class NpcFunding
{
    public function __construct(private readonly Connection $db) {}
    public function ready(): bool { return $this->db->schema->getTableSchema('world_npc_funding') !== null; }
    private function state(int $site): array
    {
        if(!$this->db->getTransaction()) throw new \LogicException('NPC funding requires the world transaction.');
        $locks = new Locks($this->db);
        // Every caller already holds the standard world command/worker locks.
        $state = $locks->row('world_npc_funding', ['site_id' => $site]);
        if (!$state) {
            $this->db->createCommand()->insert('world_npc_funding', ['site_id' => $site])->execute();
            $state = $locks->row('world_npc_funding', ['site_id' => $site]);
        }
        return $state;
    }
    public function record(array $policy, int $buyer, int $node, Money $received, string $operation, string $channel, ?int $at = null): void
    {
        if (!$this->ready() || $buyer === (int)$policy['bot_user_id'] || $received->isZero()) return;
        if ($received->isNegative() || !in_array($channel, ['source','warehouse','market'], true)) throw new \InvalidArgumentException('Invalid NPC sale.');
        $state = $this->state((int)$policy['site_node_id']);
        if ((new Query())->from('world_npc_revenue')->where(['operation_id'=>$operation,'channel'=>$channel])->exists($this->db)) return;
        $portion = $received->portion((int)$state['share_bps'], (int)$state['carry']);
        $this->db->createCommand()->insert('world_npc_revenue', ['site_id'=>$state['site_id'], 'buyer_id'=>$buyer, 'node_id'=>$node,
            'operation_id'=>$operation, 'channel'=>$channel, 'amount_cr'=>$received->decimal(), 'eligible_cr'=>$portion['amount']->decimal(),
            'share_bps'=>$state['share_bps'], 'created_at'=>$at ?? time()])->execute();
        $this->db->createCommand()->update('world_npc_funding', [
            'sales_cr'=>Money::parse((string)$state['sales_cr'])->add($received)->decimal(),
            'eligible_cr'=>Money::parse((string)$state['eligible_cr'])->add($portion['amount'])->decimal(),
            'carry'=>$portion['carry'], 'revision'=>new Expression('[[revision]]+1'),
        ], ['id'=>$state['id']])->execute();
    }
    public function refill(array $policy, array $nodes, string $operation, ?int $at = null): array
    {
        $now = $at ?? time(); $state = $this->state((int)$policy['site_node_id']);
        $previous = (new Query())->from('world_npc_funding_run')->where(['operation_id'=>$operation])->one($this->db);
        if ($previous) return $previous;
        if (!(int)$state['enabled'] || (int)$state['last_refill_at'] + max(3600,(int)$state['interval_seconds']) > $now) return ['reason'=>'not_due','amount_cr'=>'0.0000'];
        $day = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('Y-m-d');
        $spent = Money::parse($state['day_key'] === $day ? (string)$state['day_spent_cr'] : '0');
        $limit = Money::parse((string)$state['daily_limit_cr']);
        $remaining = $limit->compare($spent) > 0 ? $limit->subtract($spent) : Money::parse('0');
        $city=(new EconomyHierarchy($this->db))->accounts((int)$policy['city_node_id'])['budget']['id']??null;
        if ($city) {
            $start=(new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(0,0)->getTimestamp();
            $entry=(new Query())->from('economy_transfer')->where(['source_account_id'=>$city,'kind'=>'npc_entry_funding'])
                ->andWhere(['>=','created_at',$start])->sum('amount',$this->db);
            $remaining=self::maximum(Money::parse('0'),$remaining->subtract(Money::parse((string)($entry?:'0'))));
        }
        $eligible = Money::parse((string)$state['eligible_cr']);
        $wallet = Money::parse((string)((new Query())->select('credit')->from('persone')->where(['user_id'=>$policy['bot_user_id']])->scalar($this->db) ?: '0'));
        $allowed = self::maximum(Money::parse('0'),self::minimum($remaining, self::minimum($eligible, $wallet)));
        $total = Money::parse('0'); $allocations = []; $targets = [];
        $spending = new BudgetSpending($this->db); $hierarchy = new EconomyHierarchy($this->db);
        foreach ($nodes as $node) {
            if (!in_array(NpcInfrastructure::role($node), ['garden', 'source'], true) || !NodeAvailability::activePath($this->db,(int)$node['id'])) continue;
            $place = Node::findOne((int)$node['id']);
            $account = $hierarchy->provision((int)$node['id'], $operation)['budget'];
            $targets[] = ['id'=>(int)$node['id'], 'available'=>$spending->available((int)$account['id']),
                'wage'=>Money::parse(NpcInfrastructure::role($node) === 'garden' ? (EconomyRuntime::current($this->db)['profile']['crop']['dig_wage_cr'] ?? '1.0000') : HiredExtraction::rates($place)['reward_cr'])];
        }
        // The seller's actual eligible proceeds get first call on this same pool.
        // A mini-store belongs to one source. A pooled sale is assigned only for
        // an unambiguous local output. Tax and delivery never enter eligible_cr.
        $priority=$allowed->isZero() ? [] : $this->priorities($policy,$nodes,(int)$state['last_refill_at'],$now);
        // One payable batch per source first, then equal shares of the remaining allowance.
        usort($targets, static fn($a,$b) => $a['available']->compare($b['available']) ?: $a['id'] <=> $b['id']);
        foreach ([-1,0,1] as $pass) foreach ($targets as $index => &$target) {
            if ($pass===-1 && !isset($priority[$target['id']])) continue;
            $left = $allowed->subtract($total);
            if ($left->isZero()) break;
            $goal = $pass === 0 ? $target['wage'] : self::maximum($target['wage'], Money::parse((string)$state['target_cr']));
            if ($target['available']->compare($goal) >= 0) continue;
            $amount = self::minimum($goal->subtract($target['available']), $left);
            if ($pass===-1) $amount=self::minimum($amount,$priority[$target['id']]);
            if ($pass === 0 && $amount->compare($goal->subtract($target['available'])) < 0) continue;
            if ($pass === 1) $amount = self::minimum($amount, $left->ratioFloor(1, count($targets)-$index));
            if ($amount->isZero()) continue;
            (new BudgetFunding($this->db))->contribute((int)$policy['bot_user_id'], $target['id'], $amount, 'Почасовое пополнение NPC из выручки', $operation);
            if ($target['available']->compare($target['wage'])<0 && $target['available']->add($amount)->compare($target['wage'])>=0) {
                WorkSlot::vacancy($target['id'],'revenue:'.$operation);
            }
            $target['available'] = $target['available']->add($amount); $total = $total->add($amount);
            $allocations[$target['id']] = Money::parse($allocations[$target['id']] ?? '0')->add($amount)->decimal();
        }
        unset($target);
        $pending = $eligible->subtract($total);
        $reason = !$total->isZero() ? 'funded' : ($eligible->isZero() ? 'no_revenue' : ($remaining->isZero() ? 'daily_limit' : ($wallet->isZero() ? 'no_cash' : 'targets_funded')));
        $this->db->createCommand()->update('world_npc_funding', ['eligible_cr'=>$pending->decimal(), 'funded_cr'=>Money::parse((string)$state['funded_cr'])->add($total)->decimal(),
            'day_spent_cr'=>$spent->add($total)->decimal(), 'day_key'=>$day, 'last_refill_at'=>$now, 'revision'=>new Expression('[[revision]]+1')], ['id'=>$state['id']])->execute();
        $run = ['site_id'=>$state['site_id'], 'operation_id'=>$operation, 'amount_cr'=>$total->decimal(), 'remaining_cr'=>$pending->decimal(),
            'reason'=>$reason,'allocations_json'=>CanonicalJson::encode($allocations), 'created_at'=>$now];
        $this->db->createCommand()->insert('world_npc_funding_run',$run)->execute();
        return $run;
    }
    private function priorities(array $policy,array $nodes,int $after,int $now): array
    {
        $sales=(new Query())->from(['r'=>'world_npc_revenue'])
            ->leftJoin(['n'=>'world_node'],'n.id=r.node_id')
            ->where(['r.site_id'=>$policy['site_node_id']])->andWhere(['>','r.created_at',$after])
            ->andWhere(['<=','r.created_at',$now]);
        $direct=(clone $sales)->select(['origin'=>'n.parent_id','amount'=>'SUM(r.eligible_cr)'])
            ->andWhere(['r.channel'=>'source','n.node_type'=>'CHEST','n.owner_user_id'=>$policy['bot_user_id']])
            ->groupBy('n.parent_id')->all($this->db);
        $result=[];
        foreach ($direct as $row) $result[$row['origin']]=Money::parse((string)$row['amount']);
        $trades=[];
        if ($this->db->getTableSchema('inventory_movement')) {
            // One eligible receipt per sale, even if inventory emitted more than one movement.
            $trades=(clone $sales)->innerJoin(['m'=>'inventory_movement'],'m.operation_id=r.operation_id')
                ->innerJoin(['s'=>'craft_storage'],'s.id=m.source_storage_id AND s.node_id=n.id AND s.owner_user_id=n.owner_user_id')
                ->innerJoin(['i'=>'craft_item'],'i.id=m.item_id')
                ->andWhere(['r.channel'=>'warehouse','n.owner_user_id'=>$policy['bot_user_id'],'m.reason'=>'harvest.sold',
                    'm.destination_storage_id'=>null])->select(['code'=>'MIN(i.code)','amount'=>'r.eligible_cr'])
                ->groupBy(['r.operation_id','r.eligible_cr'])->having('COUNT(DISTINCT i.code)=1')->all($this->db);
        }
        if ($this->db->getTableSchema('world_market_trade')) $trades=array_merge($trades,$sales->innerJoin(['t'=>'world_market_trade'],'t.operation_id=r.operation_id AND t.user_id=r.buyer_id')
            ->innerJoin(['i'=>'craft_item'],'i.id=t.item_id')->andWhere(['r.channel'=>'market','t.direction'=>'buy'])
            ->select(['i.code','amount'=>'SUM(r.eligible_cr)'])->groupBy('i.code')->all($this->db));
        if (!$trades) return $result;
        $source=[];
        foreach ($nodes as $node) {
            if (NpcInfrastructure::role($node)==='garden' && $node['code']==='npc-bot-garden'
                && (int)$node['owner_user_id']===(int)$policy['bot_user_id'] && $this->db->getTableSchema('world_harvest_result')
                && (new Query())->from(['h'=>'world_harvest_result'])->innerJoin(['b'=>'world_crop_cycle'],'b.id=h.cycle_id')
                    ->innerJoin(['g'=>'world_bed'],'g.node_id=b.bed_id')->innerJoin(['i'=>'craft_item'],'i.id=h.item_id')
                    ->where(['g.garden_node_id'=>$node['id'],'i.code'=>'world-carrot'])->andWhere(['>','h.quantity',0])
                    ->andWhere(['<=','h.created_at',$now])->exists($this->db)) {
                $source['world-carrot'][$node['id']]=$source['world-carrot-seed'][$node['id']]=true;
            }
            if (NpcInfrastructure::role($node)!=='source') continue;
            foreach (WorldSources::options(Node::findOne($node['id'])) as $action) {
                foreach ($action['output'] as $code=>$quantity) $source[$code][$node['id']]=true;
            }
        }
        foreach ($trades as $row) {
            $ids=$source[$row['code']]??[];
            if (count($ids)!==1) continue;
            $id=array_key_first($ids);
            $result[$id]=($result[$id]??Money::parse('0'))->add(Money::parse((string)$row['amount']));
        }
        return $result;
    }

    private static function minimum(Money $a, Money $b): Money { return $a->compare($b) < 0 ? $a : $b; }
    private static function maximum(Money $a, Money $b): Money { return $a->compare($b) > 0 ? $a : $b; }
}
