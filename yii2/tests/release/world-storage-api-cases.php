<?php

use common\modules\world\models\domain\{WorldComponent, WorldComposite, WorldVisitor};
use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage};
use yii\db\{Connection, Query};

/** Reconcile complete API responses by the two ends of the container link. */
final class FixtureStorageVisitor implements WorldVisitor
{
    public array $lots = [];

    public function visit(WorldComponent $storage): array
    {
        $view = $storage->record();
        $children = [];
        foreach ($storage->children() as $child) $children[$child->record()['storage']->id] = $child;
        $stock = [];
        $codes = (new Query())->select(['code', 'id'])->from('craft_item')->indexBy('id')->column();
        foreach ($view['items'] as $item) {
            economyCheck($item->item_code === $codes[$item->item_id], 'storage art follows definition, not inventory lot');
            if (isset($this->lots[$item->id])) throw new RuntimeException('Repeated inventory batch');
            $this->lots[$item->id] = [$view['storage']->id, $item->position, $view['location']?->node_id];
            $stock[$item->item_id] = ($stock[$item->item_id] ?? 0) + $item->quantity;
            if (!$item->inner_storage_id) continue;
            $child = $children[$item->inner_storage_id] ?? null;
            if (!$child || $child->record()['storage']->container_inventory_id !== $item->id) {
                throw new RuntimeException('Chest link lost');
            }
            foreach ($child->accept($this) as $id => $quantity) $stock[$id] = ($stock[$id] ?? 0) + $quantity;
        }
        return $stock;
    }
}

function storageQuote(string $path, array $input): object
{
    [$status, , $quote] = fixtureApiRequest('POST', "v1/world/$path-preview", 'craft-test', [], $input);
    if ($status !== 200) throw new RuntimeException("$path preview $status " . ($quote->code ?? ''));
    return $quote;
}

function storageConfirm(string $path, array $input, object $quote, string $key): array
{
    return fixtureApiRequest('POST', "v1/world/$path", 'craft-test', [], $input + [
        'request_key' => $key, 'quote_id' => $quote->quote_id, 'expected_revisions' => (array)$quote->expected_revisions,
    ]);
}

function checkStorageReads(Connection $db): void
{
    $tx = $db->beginTransaction();
    try {
        $node = static fn(string $code) => (int)(new Query())->select('id')->from('world_node')->where(['code' => $code])->scalar($db);
        $site = $node('fixture-site');
        $house = $node('fixture-house');
        $building = $node('fixture-warehouse');
        $warehouse = worldRead("nodes/$building/warehouse", 'craft-test');
        $id = $warehouse->storage_id;
        $headers = array_column(worldRead('storages', 'craft-test', ['node_id' => $site])->items, null, 'id');
        $empty = worldRead("storage/$id", 'craft-test');
        $expansion = storageQuote("nodes/$building/warehouse-expand", ['top_up' => true])->terms;
        economyCheck($headers[$id] == $empty->storage && $warehouse->node_id === $building && $warehouse->used === 0
            && $expansion->storage_id === $id && $expansion->finance_node_id === $warehouse->finance_node_id
            && $expansion->capacity_after === $warehouse->capacity + 1 && $expansion->price === $warehouse->next_price
            && $warehouse->capacity === $empty->storage->capacity && $empty->items === [] && $empty->_meta->totalCount === 0
            && $empty->location->node_id === $headers[$id]->node_id && $warehouse->next_price === '5.0000',
            'an empty warehouse links the building, physical storage and paying budget');
        $pack = array_values(array_filter($headers, static fn($row) => $row->kind === 'backpack'))[0];
        $state = worldRead("economy/storage/$pack->id", 'craft-test');
        $option = $state->options[0];
        $terms = storageQuote("economy/storage/$pack->id/expand", ['code' => $option->code])->terms;
        economyCheck($state->storage_id === $pack->id && $state->capacity === $pack->capacity
            && $terms->capacity_after === $state->capacity + $option->slots && $terms->price_cr === $option->price_cr,
            'permanent backpack capacity and price match the offered expansion on a pack without leases');
        foreach (["storage/$id", "economy/storage/$id", "nodes/$building/warehouse"] as $path) {
            [$status, , $body] = fixtureApiRequest('GET', "v1/world/$path", 'fresh-member');
            economyCheck(in_array($status, [403, 404], true) && !isset($body->capacity) && !isset($body->items), "private $path hides contents and pricing");
        }
        $water = (int)(new Query())->select('id')->from('craft_item')->where(['code' => 'classic-water'])->scalar($db);
        $db->createCommand()->update('world_node', ['visibility' => 'public'], ['id' => [$site, $house]])->execute();
        checkChestLocation($db, $house, $pack->id, $water);
        checkStoragePages($db, $id, $water);
    } finally {
        $tx->rollBack();
    }
}

function checkStoragePages(Connection $db, int $id, int $water): void
{
    $db->createCommand()->update('craft_storage', ['capacity' => 105], ['id' => $id])->execute();
    $rows = [];
    foreach (range(2, 102) as $slot) $rows[] = [9001, $id, $water, 1, $slot];
    $db->createCommand()->batchInsert('craft_inventory', ['user_id', 'storage_id', 'item_id', 'item_quantity', 'slot'], $rows)->execute();
    $first = worldRead("storage/$id", 'craft-test');
    $second = worldRead("storage/$id", 'craft-test', ['page' => 2]);
    economyCheck($first->storage == $second->storage && $first->_meta->currentPage === 1 && $second->_meta->currentPage === 2
        && $second->_meta->pageCount === 2 && $second->_meta->totalCount === 101 && count($first->items) === 100
        && array_column(array_merge($first->items, $second->items), 'position') === range(2, 102),
        'storage pages keep the original positions and empty cells');
}

function checkChestLocation(Connection $db, int $house, int $pack, int $water): void
{
    $item = (new Query())->from('craft_item')->where(['code' => 'classic-chest'])->one($db);
    (new CanonicalInventory(new CraftStorage($db)))->change(9001, $item, 1);
    $backpack = worldRead("storage/$pack", 'craft-test');
    $chest = array_column($backpack->items, null, 'item_id')[$item['id']];
    $inner = $chest->inner_storage_id;
    $db->createCommand()->insert('craft_inventory', ['user_id' => 9001, 'storage_id' => $inner, 'container_id' => $chest->id,
        'item_id' => $water, 'item_quantity' => 3, 'slot' => 2])->execute();
    $inside = worldRead("storage/$inner", 'craft-test');
    $visitor = new FixtureStorageVisitor();
    $stock = (new WorldComposite((array)$backpack, [new WorldComposite((array)$inside)]))->accept($visitor);
    $initial = array_sum(array_map(fn($i) => $i->item_id === $water ? $i->quantity : 0, $backpack->items));
    economyCheck($inside->location === null && $stock[$water] === $initial + 3 && $visitor->lots[$inside->items[0]->id] === [$inner, 2, null],
        'the portable chest contributes each lot once and preserves its slot');
    $options = worldRead("nodes/$house/placement-options", 'craft-test');
    $input = (array)array_column($options->items, null, 'id')[$chest->id]->input;
    $placement = $input['destination_storage_id'];
    $place = (new Query())->from('world_node')->where(['id' => $house])->one($db);
    $index = $input['position'] - 1;
    $cell = ['x' => $place['map_origin_x'] + $index % $place['map_width'], 'y' => $place['map_origin_y'] + intdiv($index, $place['map_width'])];
    $filtered = worldRead("nodes/$house/placement-options", 'craft-test', $cell);
    $foreign = worldRead("nodes/$house/placement-options", 'fresh-member', $cell);
    economyCheck((array)array_column($filtered->items, null, 'id')[$chest->id]->input === $input
        && !array_filter($foreign->items, fn($i) => $i->available || $i->input !== null || $i->quantity),
        'a cell offers the same action to its owner and no private inventory to a visitor');
    $quote = storageQuote('storage/transfer', $input);
    [$status] = storageConfirm('storage/transfer', $input, $quote, 'fixture-place-chest');
    $moved = worldRead("storage/$inner", 'craft-test');
    $outer = worldRead("storage/$placement", 'craft-test');
    $after = worldRead("nodes/$house/placement-options", 'craft-test', $cell);
    economyCheck($status === 200 && $moved->location->node_id === $house && $outer->location == $moved->location
        && $moved->items == $inside->items && count($outer->slots) > count($outer->items)
        && !in_array($chest->id, array_column(array_filter($after->items, fn($i) => $i->available), 'id'), true),
        'placing a chest changes its location and removes the old placement action');
    $db->createCommand()->update('craft_container', ['durability' => 0], ['id' => $chest->id])->execute();
    $workspace = worldRead('workspace', 'craft-test', ['node_id' => $house]);
    $header = array_column($workspace->storages, null, 'id')[$inner];
    $have = [];
    foreach ($workspace->recipes as $recipe) foreach ($recipe->materials as $material) {
        if ($material->item_id === $water) $have[] = $material->have;
    }
    economyCheck((array)$header === (array)$moved->storage + ['output_allowed' => false]
        && array_unique($have) === [$stock[$water]], 'workspace counts backpack and damaged chest once and disallows output to it');
    checkStorageRecovery($db, $house, $chest->id, $inner, $inside->items);
    $db->createCommand()->update('world_node', ['condition' => 1], ['id' => $house])->execute();
    $restored = worldRead('workspace', 'craft-test', ['node_id' => $house]);
    economyCheck(!in_array($inner, array_column($restored->storages, 'id'), true),
        'a chest in recovery is not available to the workshop after the building is repaired');
}

function checkStorageRecovery(Connection $db, int $house, int $chest, int $inner, array $items): void
{
    $list = static fn() => worldRead('storage/recovery', 'craft-test');
    economyCheck(!in_array($chest, array_column($list()->items, 'inventory_id'), true), 'wear alone is not destruction of the room');
    $db->createCommand()->update('world_node', ['condition' => 0], ['id' => $house])->execute();
    $input = ['inventory_id' => $chest];
    $pending = $list();
    economyCheck(array_column($pending->items, 'inventory_id') === [$chest] && $pending->items[0]->node_id === $house,
        'a destroyed room lists its chest without listing the contents separately');
    $db->createCommand()->insert('craft_storage', ['identity_key' => 'recovery:user:9001', 'kind' => 'recovery',
        'owner_user_id' => 9001, 'capacity' => 1])->execute();
    $recovery = (int)$db->getLastInsertID();
    $db->createCommand()->insert('craft_inventory', ['user_id' => 9001, 'storage_id' => $recovery,
        'item_id' => $items[0]->item_id, 'item_quantity' => 1, 'slot' => 1])->execute();
    $quote = storageQuote('storage/recovery', $input);
    [$status] = storageConfirm('storage/recover', $input, $quote, 'fixture-no-recovery-space');
    economyCheck($status === 409 && $list()->items == $pending->items && worldRead("storage/$inner", 'craft-test')->items == $items,
        'a full recovery storage leaves the chest and its contents intact');
    $db->createCommand()->update('craft_storage', ['capacity' => 2], ['id' => $recovery])->execute();
    $quote = storageQuote('storage/recovery', $input);
    [$status, , $receipt] = storageConfirm('storage/recover', $input, $quote, 'fixture-rescue-chest');
    [, , $retry] = storageConfirm('storage/recover', $input, $quote, 'fixture-rescue-chest');
    $stored = worldRead("storage/$receipt->recovery_storage_id", 'craft-test');
    $inside = worldRead("storage/$inner", 'craft-test');
    economyCheck($status === 200 && $retry == $receipt && $inside->location === null && $inside->items == $items
        && count($stored->items) === 2 && $stored->items[1]->inner_storage_id === $inner && $list()->items === [],
        'recovery keeps the original inner storage, quantity and lot even after retry');
}
