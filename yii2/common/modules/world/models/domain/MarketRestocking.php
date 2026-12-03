<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage, ProductionReservations, StorageAccessPolicy};
use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

/** Periodic delivery leaves at least half the available stock for cheaper direct sales. */
final class MarketRestocking
{
    public function __construct(private readonly Connection $db) {}

    public function replenish(array $npc, array $nodes, string $operation): void
    {
        $policy = EconomyRuntime::current($this->db)['raw_profile']['market'] ?? null;
        if (!$policy || !$this->db->schema->getTableSchema('world_npc_market')) return;
        if (!$this->db->getTransaction()) throw new \LogicException('Market delivery requires a locked transaction.');
        try {
            $market = $this->db->transaction(fn() => (new NpcInfrastructure($this->db))->ensureMarket($npc, $operation));
        } catch (GameError $error) {
            if ($error->reason !== 'NPC_MAP_FULL') throw $error;
            \Yii::warning(['node_id' => $npc['city_node_id'], 'reason' => $error->reason], 'world.npc.market');
            return;
        }
        if (!$market || !NodeAvailability::activePath($this->db, (int)$market['node_id'])
            || !NpcMarket::locations(true)->andWhere(['m.id' => $market['id']])->exists($this->db)) return;
        $owner = (int)$npc['bot_user_id'];
        if ((int)$market['last_restock_at'] + $policy['refill_seconds'] > time()) return;
        $warehouses = [];
        foreach ($nodes as $node) if (NpcInfrastructure::role($node) === 'warehouse' && NodeAvailability::activePath($this->db, (int)$node['id'])) $warehouses[] = (int)$node['id'];
        $store = new CraftStorage($this->db); $store->operationId = $operation;
        $inventory = new CanonicalInventory($store); $access = new StorageAccessPolicy($this->db); $reservations = new ProductionReservations($this->db);
        $rows = (new Query())->select(['i.*', 'd.code'])->from(['i' => 'craft_inventory'])->innerJoin(['s' => 'craft_storage'], 's.id=i.storage_id')
            ->innerJoin(['d' => 'craft_item'], 'd.id=i.item_id')->where(['s.node_id' => $warehouses, 's.kind' => 'stockpile', 's.status' => 'active',
                's.owner_user_id' => $owner, 'i.user_id' => $owner, 'd.code' => EconomyRuntime::rawCodes($this->db), 'd.active' => 1, 'd.kind' => 'material', 'd.storage_kind' => 'none'])
            ->andWhere(['>', 'i.item_quantity', 1])->orderBy('i.id')->all($this->db);
        $delivered = [];
        foreach ($rows as $row) {
            $stock = (int)(new Query())->from('craft_inventory')->where(['storage_id' => $market['storage_id'], 'item_id' => $row['item_id']])->sum('item_quantity', $this->db);
            $amount = min($policy['stock_per_item'] - $stock, intdiv((int)$row['item_quantity'] - $reservations->quantity((int)$row['id']), 2));
            if ($amount < 1) continue;
            $target = $access->storage($owner, (int)$market['storage_id'], true);
            $item = (new Query())->from('craft_item')->where(['id' => $row['item_id']])->one($this->db);
            $plan = $inventory->planCraft([], $target, [], [], $item, $amount);
            foreach ($plan['grant'] as $grant) {
                $quantity = (int)$grant['quantity'];
                $inventory->transfer($owner, (int)$row['id'], (int)$target['id'], (int)$grant['position'], $quantity);
                $delivered[$item['id']] ??= ['code' => $item['code'], 'name' => $item['name'], 'quantity' => 0];
                $delivered[$item['id']]['quantity'] += $quantity;
            }
        }
        if ($delivered) WorldActivity::record($this->db, $operation, $owner, (int)$market['node_id'], 'world.market.restocked', ['items' => array_values($delivered)]);
        $this->db->createCommand()->update('world_npc_market', ['last_restock_at' => time()], ['id' => $market['id']])->execute();
    }
}
