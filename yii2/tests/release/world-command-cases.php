<?php

use yii\db\{Connection, Query};

/** Exercise the real URL rules, bearer identities, serializer, replay table and outbox. */
final class WorldCommandCases
{
    private int $sequence = 0;
    private const GROUPS = [36 => 'builds'];

    public function __construct(public readonly Connection $db, public readonly int $site, public readonly int $forest) {}

    public function run(?int $only = null): void
    {
        foreach (self::GROUPS as $number => $file) {
            if ($only !== null && $only !== $number) continue;
            $tx = $this->db->beginTransaction();
            try {
                $check = require __DIR__ . "/commands/$file.php";
                $check($this);
            } finally {
                $tx->rollBack();
            }
        }
    }

    public function request(string $path, array $input, string $token = 'fresh-member', int $expected = 200, ?string $key = null): object
    {
        [$status, , $result] = fixtureApiRequest('POST', "v1/world/$path", $token, [], $input,
            $key === null ? [] : ['Idempotency-Key' => $key]);
        if ($status !== $expected) {
            throw new RuntimeException("POST $path expected $expected, got $status " . json_encode($result, JSON_UNESCAPED_UNICODE));
        }
        return $result;
    }

    public function direct(string $path, array $input = [], string $token = 'fresh-member'): object
    {
        $key = 'fixture-command-direct-' . ++$this->sequence;
        $first = $this->request($path, $input, $token, 200, $key);
        $this->replay($first, $path, $input + ['request_key' => $key], $token);
        return $first;
    }

    public function quoted(string $path, array $input = [], string $token = 'craft-test', ?string $preview = null): object
    {
        $quote = $this->request($preview ?? "$path-preview", $input, $token);
        $key = 'fixture-command-quote-' . ++$this->sequence;
        economyCheck(is_object($quote->expected_revisions) && is_object($quote->terms)
            && $quote->expires_at > $quote->server_time, "$path returns a live quote with revisions");
        $body = $input + ['request_key' => $key, 'quote_id' => $quote->quote_id, 'expected_revisions' => (array)$quote->expected_revisions];
        $stale = ['expected_revisions' => ['node:1' => -1]] + $body;
        economyCheck($this->request($path, $stale, $token, 409)->code === 'REVISION_CHANGED', "$path rejects changed revisions");
        $first = $this->request($path, $body, $token);
        economyCheck($first->request_key === $key && $first->contract_version === 1
            && $first->operation_id === (new Query())->select('operation_id')->from('game_quote')->where(['id' => $quote->quote_id])->scalar($this->db),
            "$path consumes the original quote");
        $this->replay($first, $path, $body, $token);
        economyCheck($this->request($path, $stale, $token, 409)->code === 'REQUEST_KEY_REUSED', "$path binds the key to the accepted quote");
        return $first;
    }

    private function replay(object $first, string $path, array $body, string $token): void
    {
        $events = (new Query())->from('game_outbox');
        $count = $events->count('*', $this->db);
        $again = $this->request($path, $body, $token);
        economyCheck(preg_match('/^[0-9a-f]{32}$/D', $first->operation_id) === 1 && is_array($first->changed_node_ids)
            && json_encode($again, JSON_THROW_ON_ERROR) === json_encode($first, JSON_THROW_ON_ERROR)
            && $count === $events->count('*', $this->db), "$path replays the original JSON without a second event");
    }
}
