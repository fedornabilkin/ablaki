<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage, StorageAccessPolicy};
use common\modules\world\support\GameError;
use common\modules\world\support\RealtimeWake;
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

    public function here(int $user): array
    {
        $presence = new WorldPresence($this->db);
        $current = $presence->current($user);
        if (!$presence->timed() || !$current['node_id'] || $current['journey'] || !$current['position']) {
            throw new GameError('GROUND_MOVING', 'Сначала дождитесь прибытия.', 409);
        }
        $node = $current['node_id'];
        $place = (new WorldQuery($this->db, new WorldAccessPolicy($user)))->record($node);
        if ($place['status'] !== 'active' || !$this->db->schema->getTableSchema('world_ground_item')?->getColumn('voluntary')) {
            throw new GameError('GROUND_UNAVAILABLE', 'Здесь пока нельзя оставлять вещи.', 409);
        }
        $pack = $this->store->isCanonical() ? $this->inventory->backpack($user) : null;
        return ['node_id'=>$node, 'name'=>$place['name'], 'presence_revision'=>$current['revision'],
            'position'=>$current['position'], 'backpack'=>$pack ? $this->choices($pack) : []];
    }

    /** Internal gate only. All ground writes already advance the canonical storage revision. */
    public static function versions(Connection $db, array $nodes): array
    {
        if (!$nodes) return [];
        $versions = array_fill_keys($nodes, 0);
        $keys = array_map(static fn(int $id) => 'ground:node:' . $id, $nodes);
        $rows = (new Query())->select(['node_id', 'revision'])->from('craft_storage')
            ->where(['kind' => 'ground', 'identity_key' => $keys])->all($db);
        foreach ($rows as $row) $versions[(int)$row['node_id']] = (int)$row['revision'];
        return $versions;
    }

    /** Private pipe only. Read the watermark first so a racing commit always triggers another check. */
    public function watch(int $user, int $node, int $after): array
    {
        $version = self::versions($this->db, [$node])[$node];
        $page = $this->page($user, $node, $after, true);
        return ['version' => $version, 'marker' => hash('sha256', json_encode($page, JSON_THROW_ON_ERROR))];
    }

    public function state(int $user, int $node, int $after = 0): array
    {
        return $this->page($user, $node, $after, false);
    }

    private function page(int $user, int $node, int $after, bool $watch): array
    {
        $place = (new WorldQuery($this->db, new WorldAccessPolicy($user)))->record($node);
        $dump = $place['code'] === 'npc-public-dump' && $place['plot_kind'] === 'dump';
        $state = ['dump' => $dump, 'items' => [], 'backpack' => [], 'next_after' => null];
        if (!$this->db->getTableSchema('world_ground_item') || !$this->store->isCanonical()) {
            if ($watch) throw new GameError('GROUND_UNAVAILABLE', '', 403);
            return $state;
        }
        $presence = new WorldPresence($this->db);
        $presence->requireAt($user, $node);
        $position = $presence->current($user)['position'] ?? null;
        if ($watch && (!$position || !$presence->timed())) throw new GameError('GROUND_UNAVAILABLE', '', 403);
        if (!$position) return $state;
        $state['items'] = (new Query())->select(['id' => 'g.inventory_id', 'g.x_mm', 'g.y_mm', 'd.name', 'quantity' => 'i.item_quantity', 'i.revision'])
            ->from(['g' => 'world_ground_item'])->innerJoin(['i' => 'craft_inventory'], 'i.id=g.inventory_id')
            ->innerJoin(['d' => 'craft_item'], 'd.id=i.item_id')->where(['g.node_id'=>$node, 'g.world_id'=>$position['world_id'], 'g.x_mm'=>$position['x_mm'], 'g.y_mm'=>$position['y_mm']])->andWhere(['>', 'g.inventory_id', $after])
            ->orderBy('g.inventory_id')->limit(101)->all($this->db);
        if (count($state['items']) > 100) {
            array_pop($state['items']);
            $state['next_after'] = (int)end($state['items'])['id'];
        }
        foreach ($state['items'] as $i => $row) {
            $state['items'][$i] = ['id' => (int)$row['id'], 'x_mm' => (int)$row['x_mm'], 'y_mm' => (int)$row['y_mm']]
                + ResourceView::lot($row['name'], (int)$row['quantity']) + ['revision' => (int)$row['revision']];
        }
        // A different physical position under the same node is a separate audience.
        if ($watch) return [$position, $state['items'], $state['next_after'], $dump];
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
                + ResourceView::lot($item['name'], $quantity) + ['slot' => (int)$row['slot'], 'item_id'=>(int)$row['item_id']];
        }
        return $choices;
    }

    public function interact(int $user, int $node, int $id, int $revision, int $quantity, bool $drop, ?array $location = null): array
    {
        if (!$this->db->getTableSchema('world_ground_item') || !$this->store->isCanonical()) throw new GameError('GROUND_UNAVAILABLE', 'Предметы на земле пока недоступны.', 503);
        $place = (new WorldQuery($this->db, new WorldAccessPolicy($user)))->record($node);
        $presence = new WorldPresence($this->db);
        $current = $presence->current($user);
        $position = $current['position'] ?? null;
        if ($location && ($current['node_id'] !== $node || $current['revision'] !== $location['presence_revision']
            || $position != $location['position'])) {
            throw new GameError('GROUND_MOVED', 'Место изменилось. Проверьте его и подтвердите заново.', 409);
        }
        $presence->requireAt($user, $node);
        if (!$position) throw new GameError('GROUND_MOVED', 'Дождитесь прибытия.', 409);
        $dump = $place['code'] === 'npc-public-dump' && $place['plot_kind'] === 'dump';
        if ($place['status'] !== 'active' || ($drop && !$dump && !$location)) throw new GameError('DUMP_REQUIRED', 'Выбросить предмет можно на общественной свалке.', 409);
        $this->inventory->initialize($user);
        $row = (new Query())->from('craft_inventory')->where(['id' => $id, 'revision' => $revision])->andWhere(['>=', 'item_quantity', $quantity])->one($this->db);
        if (!$row || $quantity < 1) throw new GameError('GROUND_CHANGED', $drop
            ? 'Размер стопки изменился. Обновите список.'
            : 'Предмет уже подобрали или его количество изменилось. Проверьте список.', 409);
        $item = $this->item((int)$row['item_id']);
        if ($drop) {
            if ($location && !$this->db->schema->getTableSchema('world_ground_item')->getColumn('voluntary')) {
                throw new GameError('GROUND_UNAVAILABLE', 'Выброс пока недоступен.', 409);
            }
            $this->drop($user, $node, $position, $row, $item, $quantity, $location !== null);
        } else {
            if (!(new Query())->from('world_ground_item')->where(['inventory_id' => $id, 'node_id' => $node] + $position)->exists($this->db))
                throw new GameError('GROUND_CHANGED', 'Здесь уже нет этого предмета.', 409);
            $pack = $this->pack($user);
            $plan = $this->inventory->planCraft([], $pack, [], [], $item, $quantity);
            if (!$plan['output_fits']) throw new GameError('BACKPACK_FULL', 'В рюкзаке не хватает места.', 409);
            foreach ($plan['grant'] as $grant) {
                $merge = $grant['inventory_id'] ? (new Query())->from('craft_inventory')->where(['id' => $grant['inventory_id']])->one($this->db) : null;
                $this->inventory->moveGround($user, $row, $item, $pack, $grant['position'], $grant['quantity'], $merge ?: null);
                $row['item_quantity'] -= $grant['quantity'];
            }
            RealtimeWake::afterCommit($this->db, true);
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

    public function drop(int $user, int $node, array $position, array $row, array $item, int $quantity, bool $voluntary = false): void
    {
        [$storage, $slot] = $this->groundSlot($node);
        $out = $this->inventory->moveGround($user, $row, $item, $storage, $slot, $quantity);
        $this->db->createCommand()->insert('world_ground_item', ['inventory_id' => $out['id'], 'node_id' => $node, 'created_at' => time()] + $position + ($voluntary ? ['voluntary'=>1] : []))->execute();
        RealtimeWake::afterCommit($this->db, true);
    }

    public function leaveFind(int $user, int $node, array $position, array $item): void
    {
        [$storage, $slot] = $this->groundSlot($node);
        $id = $this->inventory->newGroundFind($user, $storage, $slot, $item);
        $this->db->createCommand()->insert('world_ground_item', ['inventory_id' => $id, 'node_id' => $node, 'created_at' => time()] + $position)->execute();
        RealtimeWake::afterCommit($this->db, true);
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
