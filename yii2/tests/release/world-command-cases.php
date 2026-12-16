<?php

use yii\db\{Connection, Query};

/** Exercise the real URL rules, bearer identities, serializer, replay table and outbox. */
final class WorldCommandCases
{
    private int $sequence = 0;
    private const GROUPS = [
        36 => 'builds',
        51 => 'beds',
        61 => 'trade',
        66 => 'orders',
        71 => 'housing',
        81 => 'inventory',
        86 => 'capacity',
        91 => 'progression',
        96 => 'supplies',
        101 => 'exploration',
        106 => 'finance',
    ];
    private const LEGACY = [
        41 => 'buildings',
        46 => 'construction',
        56 => 'gardens',
        71 => 'housing',
        76 => 'shelters',
        86 => 'capacity',
    ];

    public function __construct(public readonly Connection $db, public readonly int $site, public readonly ?int $forest = null) {}

    public function run(?int $only = null): void
    {
        foreach (($this->forest === null ? self::LEGACY : self::GROUPS) as $number => $file) {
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

    public function fund(int $node, int $user = 9004, string $amount = '10'): void
    {
        \common\modules\world\models\Command::run($user, 'fixture-budget-fund-' . ++$this->sequence,
            'fixture.fund', [], fn($op) => (new \common\modules\world\modules\economy\models\domain\BudgetFunding($this->db))
                ->contribute($user, $node, \common\modules\world\modules\economy\value\Money::parse($amount), 'На развитие', $op));
    }

    public function supply(string $code, int $quantity = 1, int $user = 9001): int
    {
        $item = (new Query())->from('craft_item')->where(['code' => $code])->one($this->db);
        (new \common\modules\world\modules\craft\models\domain\CraftStorage($this->db))->move($user, $item, $quantity);
        return (int)$item['id'];
    }

    public function id(string $code): int
    {
        return (int)(new Query())->select('id')->from('world_node')->where(['code' => $code])->scalar($this->db);
    }

    public function publishProfile(): void
    {
        $profile = \common\modules\world\models\domain\EconomyProfile::load();
        $publisher = new \common\modules\world\models\domain\EconomyProfilePublisher($this->db);
        $publisher->publish($profile, $publisher->preview($profile)['digest'], 9001, 'API acceptance fixture');
    }

    public function manager(string $name = 'world-manage'): void
    {
        $auth = Yii::$app->authManager;
        $permission = $auth->getPermission($name);
        if (!$permission) {
            $permission = $auth->createPermission($name);
            $auth->add($permission);
        }
        if (!$auth->getAssignment($name, 9001)) $auth->assign($permission, 9001);
    }

    public function pack(int $user = 9004): int
    {
        return (int)(new Query())->select('id')->from('craft_storage')->where(['kind' => 'backpack', 'owner_user_id' => $user])->scalar($this->db);
    }

    public function city(): int
    {
        return (int)(new Query())->select('parent_id')->from('world_node')->where(['id' => $this->site])->scalar($this->db);
    }

    public function houseOffer(array $options = []): int
    {
        $city = $this->city();
        $this->db->createCommand()->update('world_node', ['owner_user_id' => 9001], ['id' => $city])->execute();
        $this->quoted("nodes/$city/premises-publish", $options + ['name' => 'Дом', 'kind' => 'house', 'area' => 2, 'slots' => 1, 'price' => '3.0000']);
        return (int)(new Query())->from('world_premises_offer')->where(['settlement_id' => $city, 'status' => 'published'])->max('id', $this->db);
    }

    public function buyHouse(array $options = []): object
    {
        // The PostgreSQL concurrency fixture leaves 10 Cr. Keep funds for the subsequent repair.
        $this->fund($this->site, 9001, '5');
        return $this->quoted("nodes/$this->site/premises-buy", ['offer_id' => $this->houseOffer($options)], 'craft-test');
    }
}
