<?php
namespace common\services\referral;

use common\modules\world\support\Locks;
use yii\db\{Connection, Query};

final class Invitations
{
    public const TTL = 30 * 86400;
    // Successful commands are committed once with their game operation. Reads and heartbeats do not count.
    public const ACTIONS = ['world.join', 'world.build.create', 'world.crop.sow', 'world.crop.water',
        'world.crop.harvest', 'world.crop.dig', 'craft.completed'];

    public function __construct(private readonly Connection $db) {}

    /** Count one committed operation, regardless of retries, output units or repeated start receipts. */
    public function actions(int $id, ?int $now = null): Query
    {
        $types = ['or', ['type' => self::ACTIONS]];
        // Returning to an existing campsite with another request key also succeeds.
        // Only the operation that established membership is a first entry.
        if ($this->db->getTableSchema('world_economy_fact')) {
            $entries = (new Query())->select('first_operation_id')->from('world_economy_fact')
                ->where(['user_id' => $id, 'code' => 'city_joined']);
            $types[] = ['type' => 'world.start', 'id' => $entries];
        }
        if ($this->db->getTableSchema('game_outbox')) {
            $products = (new Query())->select('operation_id')->from('game_outbox')
                ->where(['user_id' => $id, 'event_type' => 'craft.completed']);
            $types[] = ['type' => 'craft.craft', 'id' => $products];
        }
        if ($this->db->getTableSchema('world_source_work') && $this->db->getTableSchema('game_command')) {
            $types[] = ['type' => 'world.source.complete', 'id' => $this->manualBatches($id)];
        }
        return (new Query())->from('game_operation')->where(['user_id' => $id])
            ->andWhere(['<=', 'created_at', $now ?? time()])->andWhere($types);
    }

    private function manualBatches(int $id): Query
    {
        // A delivery can be triggered by someone else's checkpoint. Match the player's
        // actual start receipt to the exact batch, not to the checkpoint caller.
        $receipt = (new Query())->select('c.id')->from(['c' => 'game_command'])
            ->where(['c.user_id' => $id, 'c.command_type' => 'world.mining.start'])
            ->andWhere('c.created_at BETWEEN w.created_at AND w.completed_at');
        $batches = (new Query())->select('w.operation_id')->from(['w' => 'world_source_work'])
            ->where(['w.user_id' => $id, 'w.status' => 'completed']);
        if ($this->db->driverName === 'pgsql') {
            $receipt->andWhere("c.result_json::jsonb->>'work_id' = w.id::text AND c.result_json::jsonb->>'node_id' = w.node_id::text");
            $batches->andWhere("w.definition_json::jsonb->>'automatic_progress' IS NULL");
        } else {
            $receipt->andWhere("json_extract(c.result_json, '$.work_id') = w.id AND json_extract(c.result_json, '$.node_id') = w.node_id");
            $batches->andWhere("json_extract(w.definition_json, '$.automatic_progress') IS NULL");
        }
        return $batches->andWhere(['exists', $receipt]);
    }

    public function eligible(int $id, bool $host, int $now): bool
    {
        $user = (new Query())->from('user')->where(['id' => $id, 'blocked_at' => null])->one($this->db);
        $member = (new Query())->from('referral_member')->where(['user_id' => $id])->one($this->db);
        if ((new Query())->from('referral_link')->where(['user_id'=>$id,'review'=>['hold','rejected']])->exists($this->db)) return false;
        if (!$user || !(new \common\services\auth\TelegramBindings($this->db))->verified($id)) return false;
        if ($host && (!($member['enabled'] ?? true) || (int)$user['created_at'] <= 0 || (int)$user['created_at'] > $now - 3 * 86400)) return false;
        return (new Query())->from('world_membership')->where(['user_id' => $id])->exists($this->db)
            && (new Query())->from('game_actor')->where(['user_id' => $id,'kind' => 'player'])->exists($this->db)
            && $this->actions($id, $now)->andWhere(['>=', 'created_at', $host ? $now - self::TTL : 0])->exists($this->db);
    }

    public function visit(string $login, ?string $prior, bool $choose): ?array
    {
        $user = (new Query())->from('user')->where(['username' => $login])->one($this->db);
        if (!$user || !$this->eligible((int)$user['id'], true, time())) return null;
        $first = $choose ? null : $this->resolve($prior);
        if ($first && $this->eligible((int)$first['owner_id'], true, time())) {
            return ['token' => $prior, 'username' => $first['username'], 'expires_at' => (int)$first['expires_at']];
        }
        $token = bin2hex(random_bytes(32));
        $expires = time() + self::TTL;
        $this->db->createCommand()->insert('referral_visit', ['token_hash' => hash('sha256',$token),
            'owner_id' => $user['id'], 'expires_at' => $expires])->execute();
        return ['token' => $token, 'username' => $user['username'], 'expires_at' => $expires];
    }

    private function resolve(?string $token): ?array
    {
        if (!$token || !preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
        return (new Query())->select(['v.*','u.username'])->from(['v'=>'referral_visit'])
            ->innerJoin(['u'=>'user'],'u.id=v.owner_id')->where(['v.token_hash'=>hash('sha256',$token)])
            ->andWhere(['>', 'v.expires_at', time()])->one($this->db) ?: null;
    }

    /** Called only by new-account writers in their transaction. A visit can enroll one account. */
    public function attach(int $newUser, ?string $token): void
    {
        if (!$token || !$this->db->getTableSchema('referral_visit')) return;
        if (!$this->db->getTransaction()) throw new \LogicException('New account transaction required.');
        $locks = new Locks($this->db);
        $person = $locks->row('persone',['user_id'=>$newUser]);
        if (!$person || (int)$person['refovod']>0) return;
        $visit = $locks->row('referral_visit',['token_hash'=>hash('sha256',$token)]);
        if (!$visit || (int)$visit['expires_at'] <= time()) return;
        $owner = (int)$visit['owner_id'];
        if (!$this->eligible($owner,true,time())) return;
        $seen = [$newUser => true];
        $cursor = $owner;
        $ancestor = null;
        while ($cursor) {
            if (isset($seen[$cursor])) return;
            $seen[$cursor] = true;
            $parents = (new Query())->select('refovod')->from('persone')->where(['user_id'=>$cursor])->limit(2)->column($this->db);
            if (count($parents)!==1) return;
            $cursor = max(0,(int)$parents[0]);
            if (count($seen) === 2) $ancestor = $cursor ?: null;
        }
        $this->db->createCommand()->insert('referral_link',['user_id'=>$newUser,'owner_id'=>$owner,
            'ancestor_id'=>$ancestor,'registered_at'=>time()])->execute();
        $this->db->createCommand()->update('persone',['refovod'=>$owner],['user_id'=>$newUser])->execute();
        $this->db->createCommand()->delete('referral_visit',['token_hash'=>$visit['token_hash']])->execute();
    }

    public function preference(int $user, bool $enabled): void
    {
        $this->db->createCommand()->upsert('referral_member',['user_id'=>$user,'enabled'=>(int)$enabled],['enabled'=>(int)$enabled])->execute();
    }
}
