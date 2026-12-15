<?php

use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection, Query};

/** The house is a physical descendant of the city and a separate financial child of the garden. */
function checkBudgetGrants(Connection $db, int $city, int $house, int $garden): void
{
    $tx = $db->beginTransaction();
    try {
        $hierarchy = new EconomyHierarchy($db);
        $source = $hierarchy->accounts($city)['budget'];
        $target = $hierarchy->accounts($house)['budget'];
        $update = static fn(string $table, $id, array $fields) => $db->createCommand()->update($table, $fields, ['id' => $id])->execute();
        $update('economy_account', $source['id'], ['reserved' => '2.0000']);
        $path = "v1/world/nodes/$city/budget-grant";
        $post = static fn(string $path, array $body) => fixtureApiRequest('POST', $path, 'craft-test', [], $body);
        $input = ['destination_node_id' => $house, 'amount' => '1.0001', 'purpose' => 'На развитие'];
        $direct = array_replace($input, ['amount' => '2', 'request_key' => 'fixture-direct-grant']);
        $preview = static function () use ($post, $path, $input) {
            [$status, , $quote] = $post("$path-preview", $input);
            if ($status !== 200) throw new RuntimeException("Budget grant preview failed: $status " . ($quote->code ?? ''));
            return $quote;
        };
        $confirm = static fn(object $quote, string $key) => $input + [
            'request_key' => $key, 'quote_id' => $quote->quote_id, 'expected_revisions' => (array)$quote->expected_revisions,
        ];
        $state = static fn() => (new Query())->select(['id', 'amount', 'reserved', 'revision'])->from('economy_account')
            ->where(['id' => [$source['id'], $target['id']]])->orderBy('id')->all($db);
        $count = static fn(string $table, array $where = []) => (int)(new Query())->from($table)->where($where)->count('*', $db);
        $before = $state();
        $grants = $count('economy_budget_grant');
        $quote = $preview();
        $terms = $quote->terms;
        $revisions = (array)$quote->expected_revisions;
        economyCheck($terms->source_node_id === $city && $terms->destination_node_id === $house
            && $terms->source_budget_id === (int)$source['id'] && $terms->destination_budget_id === (int)$target['id']
            && $terms->amount === '1.0001' && $terms->currency === 'Cr' && $terms->purpose === $input['purpose']
            && $terms->source_after === '8.9999' && $terms->source_available_after === '6.9999' && $terms->destination_after === '4.0001'
            && isset($revisions["node:$city"], $revisions["node:$house"])
            && $revisions['account:' . $source['id']] === (int)$source['revision']
            && $revisions['account:' . $target['id']] === (int)$target['revision'], 'grant terms identify both budgets and exclude the reserve');
        [$status, , $external] = $post("v1/world/nodes/$garden/budget-grant-preview", $input);
        economyCheck($status === 200 && $external->terms->source_node_id === $garden
            && $external->terms->destination_node_id === $house, 'a financial child outside the physical branch remains eligible');

        $update('game_quote', $quote->quote_id, ['expires_at' => time() - 1]);
        [$status, , $error] = $post($path, $confirm($quote, 'fixture-expired-grant'));
        economyCheck($status === 409 && $error->code === 'QUOTE_EXPIRED', 'expired grant never falls back to a direct transfer');
        $quote = $preview();
        foreach ([$house, $city] as $node) {
            $update('world_node', $node, ['owner_user_id' => 9004]);
            foreach ([$confirm($quote, 'fixture-owner-changed'), $direct] as $body) {
                [$status, , $error] = $post($path, $body);
                economyCheck(in_array($status, [403, 404], true) && !isset($error->amount) && !isset($error->destination_budget_after),
                    'both grant modes recheck ownership without exposing balances');
            }
            $update('world_node', $node, ['owner_user_id' => 9001]);
        }
        foreach ([
            [$input + ['request_key' => 'fixture-fractional-direct'], 422, 'INVALID_AMOUNT'],
            [$direct + ['quote_id' => $quote->quote_id], 422, 'INVALID_COMMAND'],
            [array_replace($direct, ['amount' => '9']), 409, 'INSUFFICIENT_BUDGET'],
        ] as [$body, $expected, $reason]) {
            [$status, , $error] = $post($path, $body);
            economyCheck($status === $expected && $error->code === $reason, "grant refusal: $reason");
        }
        economyCheck($before === $state() && $count('economy_budget_grant') === $grants, 'refused grants leave revisions and credits intact');

        $quotes = $count('game_quote');
        foreach ([[$confirm($quote, 'fixture-quoted-grant'), '1.0001', '6.9999', '4.0001'], [$direct, '2.0000', '4.9999', '6.0001']] as [$body, $amount, $free, $after]) {
            [$status, , $receipt] = $post($path, $body);
            economyCheck($status === 200 && $receipt->changed_node_ids === [$city, $house] && $receipt->amount === $amount
                && $receipt->source_available_after === $free && $receipt->destination_budget_after === $after
                && $receipt->currency === 'Cr' && $receipt->request_key === $body['request_key'], 'grant receipt matches source, recipient and balances');
            $paid = $state();
            $event = ['operation_id' => $receipt->operation_id, 'event_type' => 'world.economy.granted'];
            $notifications = $count('game_notification');
            if (isset($body['quote_id'])) $update('game_quote', $quote->quote_id, ['expires_at' => time() - 1]);
            [$retry, , $same] = $post($path, $body);
            [$conflict, , $error] = $post($path, array_replace($body, ['purpose' => 'Иное назначение']));
            economyCheck($retry === 200 && (array)$same === (array)$receipt && $conflict === 409 && $error->code === 'REQUEST_KEY_REUSED'
                && $paid === $state() && $notifications === $count('game_notification') && $count('game_outbox', $event) === 1
                && $count('economy_budget_grant', ['id' => $receipt->grant_id, 'transfer_id' => $receipt->transfer_id, 'purpose' => $input['purpose']]) === 1
                && $count('economy_transfer', ['operation_id' => $receipt->operation_id, 'kind' => 'budget_grant']) === 1,
                'each grant keeps one transfer, event and receipt across retries');
        }
        $from = $hierarchy->accounts($city)['budget'];
        $to = $hierarchy->accounts($house)['budget'];
        economyCheck($quotes === $count('game_quote') && $count('economy_budget_grant') === $grants + 2
            && Money::parse((string)$from['amount'])->decimal() === '6.9999' && Money::parse((string)$from['reserved'])->decimal() === '2.0000'
            && Money::parse((string)$to['amount'])->decimal() === '6.0001', 'direct grant needs no quote and conserves the total with reserves');
    } finally {
        $tx->rollBack();
    }
}
