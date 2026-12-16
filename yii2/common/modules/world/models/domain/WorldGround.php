<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage, StorageAccessPolicy};
use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

final class WorldGround
{
    private CraftStorage $store;
    private CanonicalInventory $inventory;

    public function __construct(private readonly Connection $db, ?string $operation = null)
    {
        $this->store = new CraftStorage($db);
        $this->store->operationId = $operation;
        $this->inventory = new CanonicalInventory($this->store);
    }

    public function state(int $user, int $node, int $after = 0): array
    {
        $place = (new WorldQuery($this->db, new WorldAccessPolicy($user)))->record($node);
        $dump = $place['code'] === 'npc-public-dump' && $place['plot_kind'] === 'dump';
        $state = ['dump' => $dump, 'items' => [], 'backpack' => [], 'next_after' => null];
        if (!$this->db->getTableSchema('world_ground_item') || !$this->store->isCanonical()) return $state;
        (new WorldPresence($this->db))->requireAt($user, $node);
        $state['items'] = (new Query())->select(['id' => 'g.inventory_id', 'g.x_mm', 'g.y_mm', 'd.name', 'quantity' => 'i.item_quantity', 'i.revision'])
            ->from(['g' => 'world_ground_item'])->innerJoin(['i' => 'craft_inventory'], 'i.id=g.inventory_id')
            ->innerJoin(['d' => 'craft_item'], 'd.id=i.item_id')->where(['g.node_id' => $node])->andWhere(['>', 'g.inventory_id', $after])
            ->orderBy('g.inventory_id')->limit(101)->all($this->db);
        if (count($state['items']) > 100) {
            array_pop($state['items']);
            $state['next_after'] = (int)end($state['items'])['id'];
        }
        foreach ($state['items'] as $i => $row) {
            $state['items'][$i] = ['id' => (int)$row['id'], 'x_mm' => (int)$row['x_mm'], 'y_mm' => (int)$row['y_mm']]
                + ResourceView::lot($row['name'], (int)$row['quantity']) + ['revision' => (int)$row['revision']];
        }
        if ($dump && ($pack = $this->inventory->backpack($user))) $state['backpack'] = $this->choices($pack);
        return $state;
    }

    /** Each choice is a real available stack; never enumerate inner or installed storage. */
    public function choices(array $pack): array
    {
        $choices = [];
        $rows = $this->inventory->rows((int)$pack['id']);
        $items = (new Query())->from('craft_item')->where(['id' => array_column($rows, 'item_id')])->indexBy('id')->all($this->db);
        $available = $this->inventory->groundAvailability($rows, $items);
        foreach ($rows as $row) {
            $item = $items[$row['item_id']];
            $quantity = $available[$row['id']];
            if ($quantity > 0) $choices[] = ['id' => (int)$row['id'], 'revision' => (int)$row['revision']]
                + ResourceView::lot($item['name'], $quantity) + ['slot' => (int)$row['slot']];
        }
        return $choices;
    }

    public function interact(int $user, int $node, int $id, int $revision, int $quantity, bool $drop): array
    {
        if (!$this->db->getTableSchema('world_ground_item') || !$this->store->isCanonical()) throw new GameError('GROUND_UNAVAILABLE', 'Предметы на земле пока недоступны.', 503);
        $place = (new WorldQuery($this->db, new WorldAccessPolicy($user)))->record($node);
        (new WorldPresence($this->db))->requireAt($user, $node);
        $dump = $place['code'] === 'npc-public-dump' && $place['plot_kind'] === 'dump';
        if ($place['status'] !== 'active' || ($drop && !$dump)) throw new GameError('DUMP_REQUIRED', 'Выбросить предмет можно на общественной свалке.', 409);
        $this->inventory->initialize($user);
        $row = (new Query())->from('craft_inventory')->where(['id' => $id, 'revision' => $revision])->andWhere(['>=', 'item_quantity', $quantity])->one($this->db);
        if (!$row || $quantity < 1) throw new GameError('GROUND_CHANGED', 'Размер стопки изменился. Обновите список.', 409);
        $item = $this->item((int)$row['item_id']);
        if ($drop) {
            $this->drop($user, $node, (new WorldWalk($this->db))->anchor($node), $row, $item, $quantity);
        } else {
            if (!(new Query())->from('world_ground_item')->where(['inventory_id' => $id, 'node_id' => $node])->exists($this->db))
                throw new GameError('GROUND_CHANGED', 'Здесь уже нет этого предмета.', 409);
            $pack = $this->pack($user);
            $plan = $this->inventory->planCraft([], $pack, [], [], $item, $quantity);
            if (!$plan['output_fits']) throw new GameError('BACKPACK_FULL', 'В рюкзаке не хватает места.', 409);
            foreach ($plan['grant'] as $grant) {
                $merge = $grant['inventory_id'] ? (new Query())->from('craft_inventory')->where(['id' => $grant['inventory_id']])->one($this->db) : null;
                $this->inventory->moveGround($user, $row, $item, $pack, $grant['position'], $grant['quantity'], $merge ?: null);
                $row['item_quantity'] -= $grant['quantity'];
            }
            if (!$row['item_quantity']) $this->db->createCommand()->delete('world_ground_item', ['inventory_id' => $id])->execute();
            if ($dump) {
                $name = (new Query())->select('username')->from('user')->where(['id' => $user])->scalar($this->db);
                WorldActivity::record($this->db, $this->store->operationId, $user, $node, 'world.dump.scavenged', [
                    'actor' => ['id' => $user, 'name' => $name], 'items' => [['code' => $item['code'], 'name' => $item['name'], 'quantity' => $quantity]]]);
            }
        }
        return ['quantity' => $quantity] + WorldChanges::affected([$node]);
    }

    public function pack(int $user): array
    {
        $this->inventory->initialize($user);
        return (new StorageAccessPolicy($this->db))->storage($user, (int)$this->inventory->backpack($user)['id'], true);
    }

    public function drop(int $user, int $node, array $position, array $row, array $item, int $quantity): void
    {
        [$storage, $slot] = $this->groundSlot($node);
        $out = $this->inventory->moveGround($user, $row, $item, $storage, $slot, $quantity);
        $this->db->createCommand()->insert('world_ground_item', ['inventory_id' => $out['id'], 'node_id' => $node, 'created_at' => time()] + $position)->execute();
    }

    public function leaveFind(int $user, int $node, array $position, array $item): void
    {
        [$storage, $slot] = $this->groundSlot($node);
        $id = $this->inventory->newGroundFind($user, $storage, $slot, $item);
        $this->db->createCommand()->insert('world_ground_item', ['inventory_id' => $id, 'node_id' => $node, 'created_at' => time()] + $position)->execute();
    }

    private function groundSlot(int $node): array
    {
        $key = ['identity_key' => 'ground:node:' . $node, 'kind' => 'ground', 'node_id' => $node];
        $storage = (new Query())->from('craft_storage')->where($key)->one($this->db);
        if (!$storage) {
            $this->db->createCommand()->insert('craft_storage', $key + ['capacity' => 2147483647])->execute();
            $storage = $key + ['id' => (int)$this->db->getLastInsertID()];
        }
        $slot = 1 + (int)(new Query())->from('craft_inventory')->where(['storage_id' => $storage['id']])->max('slot', $this->db);
        return [$storage, $slot];
    }

    private function item(int $id): array
    {
        return (new Query())->from('craft_item')->where(['id' => $id])->one($this->db);
    }
}
