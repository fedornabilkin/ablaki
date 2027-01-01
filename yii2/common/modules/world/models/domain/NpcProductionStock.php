<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\modules\craft\domain\InventoryPlacement;
use common\modules\world\modules\craft\models\domain\ProductionReservations;
use yii\db\{Connection, Expression, Query};

/** Read-only forecast for one decision under the worker's owner and world locks. */
final class NpcProductionStock
{
    private const LOCAL_RESERVE = 12;
    private const FREE_SLOTS = 1;
    private ?array $items = null;
    private array $available = [];
    private array $marketGap = [];
    private array $storages = [];
    private array $minis = [];
    private array $rows = [];
    private array $localTargets = [];

    public function __construct(private Connection $db, private array $npc) {}

    /** Only reachable physical operator stock, excluding the market, promises and reserved units. */
    public function surplus(string $code, array $lots, int $needed): array
    {
        if ($this->items === null) $this->load();
        $free = [];
        foreach ($this->rows as $rows) {
            foreach ($rows as $row) {
                if (($row['code'] ?? null) !== $code || !isset($row['id'])) continue;
                $free[$row['id']] = (int)$row['item_quantity'] - (int)($row['reserved'] ?? 0);
            }
        }
        $available = [];
        foreach ($lots as $lot) {
            $lot['available'] = min($lot['available'],$free[$lot['id']] ?? 0);
            if ($lot['available'] > 0) $available[] = $lot;
        }
        $floor = ($this->localTargets[$code] ?? self::LOCAL_RESERVE) + ($this->marketGap[$code] ?? 0);
        return array_sum(array_column($available,'available')) >= $floor+$needed ? $available : [];
    }

    /** A new source batch is pinned to this mini-store. Harvests use the garden's normal destination. */
    public function target(int $node, array $output, bool $harvest = false, bool $shared = false): ?int
    {
        if ($this->items === null) $this->load();
        foreach ($output as $code => $quantity) {
            $target = ($this->localTargets[$code] ?? self::LOCAL_RESERVE) + ($this->marketGap[$code] ?? 0);
            if (($this->available[$code] ?? 0) >= $target) return null;
        }
        foreach ($this->destinations($node, $harvest, $shared) as $id) {
            $after = $this->place($id, $output, $harvest);
            if ($after === null) continue;
            if (count($after) + self::FREE_SLOTS <= $this->storages[$id]['capacity']) return $id;
            // A harvest chooses the first store that fits. It cannot be directed to a different store.
            if ($harvest) return null;
        }
        return null;
    }

    private function destinations(int $node, bool $harvest, bool $shared): array
    {
        $ids = $this->minis[$node] ?? [];
        if ($harvest && !$shared && $ids) return [min($ids)];
        return $ids;
    }

    /** Simulate the real stack and lot rules for all outputs together without writing inventory. */
    private function place(int $id, array $output, bool $separateLots): ?array
    {
        $rows = $this->rows[$id] ?? [];
        foreach ($output as $code => $quantity) {
            $item = $this->items[$code] ?? null;
            if (!$item) return null;
            $stack = min((int)$item['stack_size'], MiniStorage::STACK_LIMIT);
            $plan = InventoryPlacement::plan($rows, (int)$this->storages[$id]['capacity'], (int)$item['id'], $quantity, $stack, !$separateLots);
            if ($plan['missing_quantity']) return null;
            foreach ($plan['grant'] as $grant) {
                $slot = $grant['position'];
                $rows[$slot] ??= ['id'=>0, 'slot'=>$slot, 'item_id'=>$item['id'], 'item_quantity'=>0];
                $rows[$slot]['item_quantity'] += $grant['quantity'];
            }
        }
        return $rows;
    }

    private function incoming(array $output, array $destinations, bool $harvest): void
    {
        foreach ($output as $code => $quantity) $this->available[$code] = ($this->available[$code] ?? 0) + $quantity;
        foreach ($destinations as $id) {
            $after = $this->place($id, $output, $harvest);
            if ($after === null) continue;
            $this->rows[$id] = $after;
            return;
        }
        // A promised delivery already needs more space than is currently available.
        foreach ($destinations as $id) $this->storages[$id]['capacity'] = 0;
    }

    private function load(): void
    {
        $db = $this->db;
        $world = (int)$this->npc['world_id'];
        $bot = (int)$this->npc['bot_user_id'];
        $revision = EconomyRuntime::current($db);
        $this->localTargets = $revision['profile']['automation']['npc_local_stock'] ?? [];
        $this->items = (new Query())->select(['id','code','stack_size'])->from('craft_item')->where(['active'=>1])->indexBy('code')->all($db);
        $this->loadMarketGap($revision, $bot);
        $this->loadLocalStock($world, $bot);
        $this->loadIncoming($bot);
    }

    private function loadMarketGap(array $revision, int $bot): void
    {
        $db = $this->db;
        $market = $db->getTableSchema('world_npc_market') && isset($revision['raw_profile']['market'])
            ? NpcMarket::locations(true)->andWhere(['m.city_id'=>$this->npc['city_node_id'], 'm.bot_user_id'=>$bot])->one($db) : null;
        if ($market && NodeAvailability::activePath($db, (int)$market['node_id'])) {
            $onSale = (new Query())->select(['quantity'=>'SUM(item_quantity)','item_id'])->from('craft_inventory')
                ->where(['storage_id'=>$market['storage_id']])->groupBy('item_id')->indexBy('item_id')->column($db);
            foreach ((new NpcMarket($db))->catalogue($revision) as $item) {
                $this->marketGap[$item['code']] = max(0, $revision['raw_profile']['market']['stock_per_item'] - (int)($onSale[$item['id']] ?? 0));
            }
        }
    }

    private function loadLocalStock(int $world, int $bot): void
    {
        $db = $this->db;
        $offlineNodes = (new Query())->select('c.descendant_id')->from(['c'=>'world_node_closure'])
            ->innerJoin(['ancestor'=>'world_node'], 'ancestor.id=c.ancestor_id')
            ->where(['or', ['<>','ancestor.status','active'], ['<','ancestor.condition',1]]);
        $storageQuery = NpcInfrastructure::saleStorages()->addSelect(['n.parent_id','n.node_type'])
            ->andWhere(['p.world_id'=>$world, 's.owner_user_id'=>$bot])
            ->andWhere(['n.id'=>Node::visibleTo($bot)->select('id')])
            ->andWhere(['not in','n.id',$offlineNodes])
            ->orderBy(new Expression('ABS(n.position_x)+ABS(n.position_y), s.id'));
        if ($db->getTableSchema('world_npc_market')) {
            $counters = (new Query())->select('storage_id')->from('world_npc_market')->where(['bot_user_id'=>$bot]);
            $storageQuery->andWhere(['not in','s.id',$counters]);
        }
        $this->storages = $storageQuery->indexBy('id')->all($db);
        foreach ($this->storages as $id => $store) {
            if ($store['node_type'] === 'CHEST') $this->minis[$store['parent_id']][] = (int)$id;
        }
        $stock = (new Query())->select(['i.id','i.item_id','i.storage_id','i.slot','i.item_quantity','d.code'])
            ->from(['i'=>'craft_inventory'])->innerJoin(['d'=>'craft_item'],'d.id=i.item_id')
            ->where(['i.storage_id'=>array_keys($this->storages), 'i.user_id'=>$bot])->andWhere(['>','i.item_quantity',0]);
        if ((new ProductionReservations($db))->installed()) {
            $holds = (new Query())->select(['h.inventory_id','quantity'=>'SUM(h.quantity)'])->from(['h'=>'inventory_reservation'])
                ->innerJoin(['lot'=>'craft_inventory'],'lot.id=h.inventory_id')
                ->where(['h.released_at'=>null,'lot.storage_id'=>array_keys($this->storages)])->groupBy('h.inventory_id');
            $stock->leftJoin(['h'=>$holds],'h.inventory_id=i.id')->addSelect(['reserved'=>'h.quantity']);
        }
        foreach ($stock->all($db) as $row) {
            $code = $row['code'];
            $this->available[$code] = ($this->available[$code] ?? 0) + max(0, $row['item_quantity'] - (int)($row['reserved'] ?? 0));
            $this->rows[$row['storage_id']][$row['slot']] = $row;
        }
    }

    private function loadIncoming(int $bot): void
    {
        $db = $this->db;
        $batches = (new Query())->select(['node_id','target_storage_id','definition_json'])->from('world_source_work')
            ->where(['target_storage_id'=>array_keys($this->storages)])->andWhere(['not',['active_key'=>null]])->orderBy('id')->all($db);
        foreach ($batches as $batch) {
            $terms = json_decode($batch['definition_json'], true, 512, JSON_THROW_ON_ERROR);
            $dynamic = !empty($terms['employment']['auto_storage']) || ($terms['output_destination'] ?? null) === 'mini_storage';
            $destinations = $dynamic ? $this->destinations((int)$batch['node_id'], false, false) : [(int)$batch['target_storage_id']];
            $this->incoming($terms['output'], $destinations, false);
        }
        $crops = (new Query())->select(['b.garden_node_id','bed_code'=>'n.code','c.terms_json','c.ready_at','r.harvest_window_seconds',
            'r.yield_quantity','d.code'])->from(['c'=>'world_crop_cycle'])
            ->innerJoin(['b'=>'world_bed'],'b.node_id=c.bed_id')->innerJoin(['n'=>'world_node'],'n.id=c.bed_id')
            ->innerJoin(['g'=>'world_node'],'g.id=b.garden_node_id')
            ->innerJoin(['r'=>'world_crop_revision'],'r.id=c.crop_revision_id')->innerJoin(['d'=>'craft_item'],'d.id=r.yield_item_id')
            ->where(['c.closed_at'=>null,'g.owner_user_id'=>$bot,'b.garden_node_id'=>array_keys($this->minis)])->orderBy('c.id')->all($db);
        foreach ($crops as $crop) {
            $terms = json_decode($crop['terms_json'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
            if ($crop['ready_at'] + ($terms['harvest_window_seconds'] ?? $crop['harvest_window_seconds']) <= time()) continue;
            $this->incoming([$crop['code']=>(int)$crop['yield_quantity']],
                $this->destinations((int)$crop['garden_node_id'], true, $crop['bed_code'] === 'npc-bot-garden-bed'), true);
        }
    }
}
