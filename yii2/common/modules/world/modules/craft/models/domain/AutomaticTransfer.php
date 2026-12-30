<?php
namespace common\modules\world\modules\craft\models\domain;

use common\modules\world\models\domain\WorldPresence;
use common\modules\world\modules\craft\domain\InventoryPlacement;
use common\modules\world\support\{CanonicalJson, GameError};
use yii\db\{Connection, Query};

/** One quoted command for one card or the contents of a reachable store. */
final class AutomaticTransfer
{
    private readonly Connection $db;
    private readonly CanonicalInventory $inventory;

    public function __construct(CraftStorage $store)
    {
        $this->db = $store->db;
        $this->inventory = new CanonicalInventory($store);
    }

    public static function nodes(Connection $db, int $user): array
    {
        $location = (new WorldPresence($db))->current($user);
        $node = (int)$location['node_id'];
        if (!$node || !empty($location['journey']) || !(new Query())->from('world_node')
            ->where(['id' => $node, 'owner_user_id' => $user, 'status' => 'active'])->exists($db)) return [];
        $nodes = WorkspaceScope::nodes($db, $node, true);
        return in_array($node, $nodes, true) ? $nodes : [];
    }

    public function preview(int $user, array $input): array
    {
        return $this->plan($user, $input)['quote'];
    }

    public function apply(int $user, array $input, array $terms): array
    {
        // Re-evaluate the exact distribution and reservations under the command locks.
        $plan = $this->plan($user, $input);
        if ($plan['quote']['terms']['plan_hash'] !== $terms['plan_hash']) {
            throw new GameError('SOURCE_CHANGED', 'Содержимое или доступ изменились. Повторите перенос.');
        }
        foreach ($plan['moves'] as [$id, $position, $quantity]) {
            $this->inventory->transfer($user, $id, $input['destination_storage_id'], $position, $quantity);
        }
        return [
            'mode' => $input['mode'], 'quantity' => $terms['quantity'], 'remaining_quantity' => $terms['remaining_quantity'],
            'changed_storage_ids' => [$input['source_storage_id'], $input['destination_storage_id']],
            'changed_node_ids' => [$plan['node']],
        ];
    }

    private function plan(int $user, array $input): array
    {
        $policy = new StorageAccessPolicy($this->db);
        $from = $input['source_storage_id'];
        $to = $input['destination_storage_id'];
        $source = $policy->storage($user, $from, true);
        $target = $policy->storage($user, $to, true);
        $stock = $source['kind'] === 'stockpile' ? $source : $target;
        $node = (int)$stock['node_id'];
        if (!in_array([$source['kind'], $target['kind']], [['stockpile', 'backpack'], ['backpack', 'stockpile']], true)
            || !in_array($node, self::nodes($this->db, $user), true)) {
            throw new GameError('REMOTE_STORAGE', 'Выберите доступный склад рядом с персонажем.', 403);
        }
        $items = $this->inventory->rows($from);
        if ($input['mode'] === 'stack') {
            $items = array_values(array_filter($items, static fn($row) => (int)$row['id'] === $input['inventory_id']));
        }
        if (!$items) throw new GameError('SOURCE_CHANGED', 'Нет вещей для переноса.');
        $revisions = [
            'storage:' . $from => (int)$source['revision'], 'storage:' . $to => (int)$target['revision'],
            'catalog' => (int)(new Query())->select('revision')->from('craft_meta')->where(['id' => 1])->scalar($this->db),
            'node:' . $node => (int)(new Query())->select('revision')->from('world_node')->where(['id' => $node])->scalar($this->db),
        ];
        if (isset($input['inventory_id'])) $revisions['inventory:' . $input['inventory_id']] = (int)$items[0]['revision'];
        $slots = array_column($this->inventory->rows($to), null, 'slot');
        $definitions = (new Query())->from('craft_item')->where(['id' => array_column($items, 'item_id')])->indexBy('id')->all($this->db);
        $reservations = new ProductionReservations($this->db);
        $equipment = new EquipmentInstances($this->db);
        $moves = $units = $limits = [];
        $total = $moved = 0;
        foreach ($items as $row) {
            $id = (int)$row['id'];
            $itemId = (int)$row['item_id'];
            $item = $definitions[$itemId];
            $total += (int)$row['item_quantity'];
            $free = (int)$row['item_quantity'] - $reservations->quantity($id);
            if ($equipment->tracked($item)) {
                $units[$id] = array_column($reservations->freeEquipment($equipment->units($id)), 'id');
                $free = min($free, count($units[$id]));
            }
            if ($free < 1) continue;
            $limits[$itemId] ??= $this->inventory->stackSize($target, $item);
            // Earlier rows in this batch may already have opened a compatible stack.
            ksort($slots, SORT_NUMERIC);
            $plan = InventoryPlacement::plan($slots, (int)$target['capacity'], $itemId, $free, $limits[$itemId]);
            foreach ($plan['grant'] as $grant) {
                $pos = $grant['position'];
                $slots[$pos] ??= ['id' => 0, 'slot' => $pos, 'item_id' => $itemId, 'item_quantity' => 0];
                $slots[$pos]['item_quantity'] += $grant['quantity'];
                $moved += $grant['quantity'];
                $moves[] = [$id, $pos, $grant['quantity']];
            }
        }
        if (!$moved) throw new GameError('NO_FIT', 'Нет места или все вещи заняты. Ничего не перемещено.');
        $terms = $input + [
            'quantity' => $moved, 'remaining_quantity' => $total - $moved,
            'plan_hash' => hash('sha256', CanonicalJson::encode([$moves, $units, $total, $target['capacity'], $source['capacity']])),
        ];
        return ['quote' => compact('terms', 'revisions'), 'moves' => $moves, 'node' => $node];
    }
}
