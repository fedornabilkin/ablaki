<?php

use common\modules\world\models\{Command, Node, NodeFactory, NodeTemplate};
use common\modules\world\models\domain\HiredExtraction;
use common\modules\world\modules\craft\models\domain\CraftStorage;
use common\modules\world\modules\economy\models\domain\{BudgetFunding, EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection, Query};

function checkMiningHeartbeat(Connection $db, int $forest): void
{
    $tx = $db->beginTransaction();
    try {
        $build = static function (Node $parent, string $template) use ($db): Node {
            $node = NodeFactory::create(NodeTemplate::requireOne(['code' => $template]), $parent, 9001,
                $template, 'heartbeat-' . $template, null, 'constructing');
            $db->createCommand()->update('world_node', ['status' => 'active', 'condition' => $node->max_condition], ['id' => $node->id])->execute();
            $node->refresh();
            return $node;
        };
        $mine = $build(Node::requireOne(['code' => 'fixture-site']), 'mine');
        $id = (int)$mine->id;
        $mini = $build($mine, 'mini-storage-level-' . ($mine->hierarchy_level + 1));
        $db->createCommand()->insert('craft_storage', ['identity_key' => 'stockpile:heartbeat', 'kind' => 'stockpile',
            'node_id' => $mini->id, 'owner_user_id' => 9001, 'capacity' => 5])->execute();
        $stock = (int)$db->getLastInsertID();
        $item = static fn(string $code) => (new Query())->from('craft_item')->where(['code' => $code])->one($db);
        (new CraftStorage($db))->move(9004, $item('world-stone-pickaxe'), 1);
        Command::run(9004, 'fixture-mine-fund', 'fixture.mine-fund', [], static fn($op) =>
            (new BudgetFunding($db))->contribute(9004, $id, Money::parse('2'), 'На добычу', $op));
        HiredExtraction::configure(Node::requireOne($id), 9001, true, '2', $stock);
        $path = "v1/world/objects/$id/mining";
        $pulse = static fn(string $key, array $body = [], string $token = 'fresh-member') =>
            fixtureApiRequest('POST', "$path/heartbeat", $token, [], $body, ['Idempotency-Key' => $key]);
        $key = 'fixture-mining-pulse';
        [$status, , $error] = $pulse($key);
        economyCheck($status === 409 && $error->code === 'TRAVEL_REQUIRED', 'a remote worker cannot advance mining');
        $db->createCommand()->batchInsert('world_presence', ['user_id', 'node_id', 'revision', 'seen_at'],
            [[9004, $id, 1, time()], [9001, $id, 1, time()]])->execute();
        economyCheck($pulse($key)[0] === 404, 'being present does not grant access to a private parent');
        $db->createCommand()->update('world_node', ['visibility' => 'public'], ['id' => $mine->parent_id])->execute();
        checkMineCommands($db, $id, $stock);
        [$status, , $start] = fixtureApiRequest('POST', "$path/start", 'fresh-member', [],
            ['action_code' => 'mine-stone', 'request_key' => 'fixture-mining-start']);
        economyCheck($status === 200 && $start->working && $start->employment->accepted_reward_cr === '2.0000'
            && $start->output_storage_id === $stock, 'the hired batch reserves payment and uses the employer stockpile');
        [$status, , $active] = $pulse($key);
        economyCheck($status === 200 && $active->node_id === $id && $active->work_id === $start->work_id
            && $active->working && $active->workers === 1 && count($active->live_work) === 1 && $active->changed_node_ids === [],
            'a rejected key can be used after arrival and the live receipt keeps the accepted work');
        foreach ([['action_code' => 'mine-stone'], ['output_storage_id' => $stock], ['output_destination' => 'backpack']] as $changed) {
            [$status, , $error] = $pulse($key, $changed);
            economyCheck($status === 409 && $error->code === 'REQUEST_KEY_REUSED', 'the mining key binds each accepted body field');
        }
        [$status, , $error] = fixtureApiRequest('POST', "v1/world/objects/$forest/mining/heartbeat", 'fresh-member', [], ['request_key' => $key]);
        economyCheck($status === 409 && $error->code === 'REQUEST_KEY_REUSED', 'the mining key also binds the object');

        $work = (new Query())->from('world_source_work')->where(['id' => $start->work_id]);
        $definition = json_decode($work->one($db)['definition_json'], true, 512, JSON_THROW_ON_ERROR);
        $db->createCommand()->update('world_source_work', ['worked_seconds' => $start->required_seconds], ['id' => $start->work_id])->execute();
        $db->createCommand()->update('world_node', ['condition' => 0], ['id' => $mini->id])->execute();
        [$status, , $pending] = $pulse('fixture-pending-delivery');
        economyCheck($status === 200 && !$pending->working && $pending->pending_quantity === 1 && $pending->blocked_code
            && $pending->quota->remaining === $active->quota->remaining, 'blocked delivery keeps the finished batch and does not spend quota');
        $db->createCommand()->update('world_node', ['condition' => $mini->max_condition], ['id' => $mini->id])->execute();
        $finishKey = 'fixture-complete-mine';
        [$status, , $done] = $pulse($finishKey);
        economyCheck($status === 200 && !$done->working && $done->pending_quantity === 0 && $done->work_id === null
            && $done->produced_quantity === $active->produced_quantity + 1 && $done->quota->remaining === $active->quota->remaining - 1,
            'a new heartbeat delivers the pending batch once');
        $receipt = (new Query())->select('result_json')->from('game_command')->where(['user_id' => 9004, 'request_key' => $finishKey])->scalar($db);
        $notifications = (new Query())->from('game_notification');
        $before = $notifications->count('*', $db);
        $inventory = (new Query())->from('craft_inventory')->where(['storage_id' => $stock])->orderBy('id');
        $delivered = $inventory->all($db);
        $db->createCommand()->update('world_presence', ['node_id' => $forest, 'revision' => 2], ['user_id' => 9004])->execute();
        foreach ([$key => $active, 'fixture-pending-delivery' => $pending, $finishKey => $done] as $retryKey => $expected) {
            [$status, , $replay] = fixtureApiRequest('POST', "$path/heartbeat", 'fresh-member', [], ['request_key' => $retryKey]);
            economyCheck($status === 200 && json_encode($expected) === json_encode($replay),
                'a lost reply replays its own snapshot after delivery and departure');
        }
        $delivery = $work->one($db)['operation_id'];
        $budget = (new EconomyHierarchy($db))->accounts($id)['budget'];
        $wages = (new Query())->from('economy_transfer')->where(['source_account_id' => $budget['id'], 'kind' => 'resource_wage'])->all($db);
        economyCheck(json_decode($receipt, true) === json_decode(json_encode($done), true)
            && $delivered === $inventory->all($db) && array_sum(array_column($delivered, 'item_quantity')) === array_sum($definition['output'])
            && count($wages) === 1 && $wages[0]['operation_id'] === $delivery && Money::parse((string)$wages[0]['amount'])->decimal() === '2.0000'
            && Money::parse((string)$budget['reserved'])->isZero() && Money::parse((string)$budget['amount'])->isZero()
            && (int)(new Query())->from('game_outbox')->where(['operation_id' => $delivery, 'event_type' => 'world.source.completed'])->count('*', $db) === 1
            && $notifications->count('*', $db) === $before, 'replays preserve inventory revisions, one wage, one completion and the notification count');
        [$status, , $owner] = $pulse($finishKey, [], 'craft-test');
        economyCheck($status === 200 && $owner->employment->owner && !$done->employment->owner
            && $owner->operation_id !== $done->operation_id, 'the same request key belongs to a different player at the same mine');

        // An older mine can have unaccounted seconds even when batch extraction is available.
        $db->createCommand()->update('world_node', ['settings_json' => '{"production_enabled":true}'], ['id' => $id])->execute();
        $db->createCommand()->update('world_node', ['settings_json' => '{"extraction":{"item_code":"classic-stone","seconds_per_unit":60}}'],
            ['id' => $mini->id])->execute();
        $db->createCommand()->insert('world_mining_state', ['node_id' => $id, 'item_id' => $item('classic-stone')['id'],
            'seconds_per_unit' => 60, 'worked_seconds' => 1, 'produced_quantity' => 0])->execute();
        $expired = time() - 120;
        $db->createCommand()->insert('world_mining_worker', ['node_id' => $id, 'user_id' => 9001,
            'last_seen_at' => $expired, 'accounted_at' => $expired])->execute();
        $oldKey = 'fixture-legacy-pulse';
        [$status, , $legacy] = $pulse($oldKey, [], 'craft-test');
        economyCheck($status === 200 && !$legacy->working && $legacy->live_work === [] && $legacy->worked_seconds === 61
            && $legacy->produced_quantity === 1 && $legacy->pending_quantity === 0 && !isset($legacy->actions),
            'legacy mining caps offline work at sixty seconds and keeps the remaining second');
        [$status, , $read] = fixtureApiRequest('GET', $path, 'craft-test');
        $fields = (array)$legacy;
        unset($fields['changed_node_ids'], $fields['operation_id'], $fields['server_time'], $read->server_time);
        ksort($fields);
        $values = (array)$read;
        ksort($values);
        economyCheck($status === 200 && $fields === $values, 'GET and the legacy heartbeat present the same state');
        [$status, , $again] = $pulse($oldKey, [], 'craft-test');
        economyCheck($status === 200 && json_encode($again) === json_encode($legacy)
            && (int)(new Query())->from('game_outbox')->where(['operation_id' => $legacy->operation_id, 'event_type' => 'world.mining.completed'])
                ->count('*', $db) === 1, 'a legacy receipt replays even after expiry removed the worker');
    } finally {
        $tx->rollBack();
    }
}
