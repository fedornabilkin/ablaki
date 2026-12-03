<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage, ProductionReservations, StorageAccessPolicy};
use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

/** Periodic delivery moves unsold, unreserved raw materials from the bot’s storage network. */
final class MarketRestocking
{
    public function __construct(private readonly Connection $db) {}

    public function replenish(array $npc, string $operation): void
    {
        $revision = EconomyRuntime::current($this->db);
        $policy = $revision['raw_profile']['market'] ?? null;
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
        $sources = NpcInfrastructure::saleStorages()->andWhere(['p.world_id' => $npc['world_id'], 'p.bot_user_id' => $owner])
            ->andWhere(['n.id' => Node::visibleTo($owner)->select('id')])
            ->andWhere(['<>', 's.id', $market['storage_id']])->all($this->db);
        $storageIds = [];
        foreach ($sources as $source) {
            if (NodeAvailability::activePath($this->db, (int)$source['node_id'])) $storageIds[] = (int)$source['id'];
        }
        $items = (new NpcMarket($this->db))->catalogue($revision);
        $store = new CraftStorage($this->db); $store->operationId = $operation;
        $inventory = new CanonicalInventory($store);
        $target = (new StorageAccessPolicy($this->db))->storage($owner, (int)$market['storage_id'], true);
        $reservations = new ProductionReservations($this->db);
        $rows = (new Query())->from('craft_inventory')
            ->where(['storage_id' => $storageIds, 'user_id' => $owner, 'item_id' => array_keys($items)])
            ->andWhere(['>', 'item_quantity', 0])->orderBy('id')->all($this->db);
        $stock = (new Query())->select(['item_id', 'quantity' => 'SUM(item_quantity)'])->from('craft_inventory')
            ->where(['storage_id' => $target['id']])->groupBy('item_id')->all($this->db);
        $quantities = array_column($stock, 'quantity', 'item_id');
        $delivered = [];
        foreach ($rows as $row) {
            $item = $items[$row['item_id']];
            $stock = (int)($quantities[$item['id']] ?? 0);
            $amount = min($policy['stock_per_item'] - $stock, (int)$row['item_quantity'] - $reservations->quantity((int)$row['id']));
            if ($amount < 1) continue;
            $plan = $inventory->planCraft([], $target, [], [], $item, $amount);
            foreach ($plan['grant'] as $grant) {
                $quantity = (int)$grant['quantity'];
                $inventory->transfer($owner, (int)$row['id'], (int)$target['id'], (int)$grant['position'], $quantity);
                $delivered[$item['id']] ??= ['code' => $item['code'], 'name' => $item['name'], 'quantity' => 0];
                $delivered[$item['id']]['quantity'] += $quantity;
                $stock += $quantity;
            }
            $quantities[$item['id']] = $stock;
        }
        if ($delivered) WorldActivity::record($this->db, $operation, $owner, (int)$market['node_id'], 'world.market.restocked', ['items' => array_values($delivered)]);
        $this->db->createCommand()->update('world_npc_market', ['last_restock_at' => time()], ['id' => $market['id']])->execute();
    }
}
