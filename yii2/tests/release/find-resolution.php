<?php
use common\modules\world\models\domain\{WorldFinds, WorldGround};
use common\modules\world\support\JobQueue;
use yii\db\{Connection, Query};

/** Compare a real worker delivery with both ledgers, including a retry of the same claim. */
function checkFindDelivery(Connection $db, array $claim, int $node, array $position, ?string $expected = null): void
{
    $user = (int)$claim['owner_user_id'];
    $payload = json_decode($claim['payload_json'], true, 512, JSON_THROW_ON_ERROR);
    $item = (new Query())->from('craft_item')->where(['code' => $payload['code']])->one($db);
    $pack = (new WorldGround($db))->pack($user);
    $inBag = static fn() => (int)(new Query())->from('craft_inventory')
        ->where(['storage_id' => $pack['id'], 'item_id' => $item['id']])->sum('item_quantity', $db);
    $onGround = static fn() => (int)(new Query())->from(['g' => 'world_ground_item'])
        ->innerJoin(['i' => 'craft_inventory'], 'i.id=g.inventory_id')
        ->where(['g.node_id' => $node, 'g.voluntary' => null, 'i.item_id' => $item['id']] + $position)->sum('i.item_quantity', $db);
    $bag = $inBag();
    $land = $onGround();
    $last = (int)(new Query())->from('world_activity')->max('id', $db);
    $queue = new JobQueue($db);
    $resolve = [new WorldFinds($db), 'perform'];
    economyCheck($payload['node_id'] === $node && $payload['position'] == $position && $item
        && $queue->perform($claim, $resolve) && !$queue->perform($claim, $resolve), 'one delivery at the confirmed destination');
    $facts = (new Query())->from('world_activity')->where(['>', 'id', $last])->andWhere(['scope' => 'personal'])->all($db);
    $fact = json_decode($facts[0]['payload_json'] ?? '{}', true);
    $delta = [$inBag() - $bag, $onGround() - $land];
    $type = $delta === [1, 0] ? 'world.item.found' : 'world.item.left';
    economyCheck(in_array($delta, [[1,0],[0,1]], true) && (!$expected || $expected === $type)
        && count($facts) === 1 && (int)$facts[0]['user_id'] === $user && $fact['type'] === $type
        && $fact['node_id'] === $node && $fact['server_time'] === $payload['occurred_at']
        && $fact['items'] === [['code' => $item['code'], 'name' => $item['name'], 'quantity' => 1]],
        'exactly one item in bag or on ground and one matching personal fact: ' . $type);
}
