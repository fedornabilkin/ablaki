<?php
namespace common\modules\world\modules\progression\models\domain;

use common\modules\world\models\domain\WorldChanges;

use common\modules\world\modules\economy\models\domain\FinanceReadSnapshot;
use common\modules\world\models\domain\WorldAccessPolicy;
use common\modules\world\models\domain\WorldFlags;
use common\modules\world\support\CanonicalJson;
use common\modules\world\support\CommandBus;
use common\modules\world\support\GameError;
use common\modules\world\support\ListPage;
use common\modules\world\support\Locks;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;

class WorldAchievements
{
    private $db;
    private $flags;
    private $access;
    public function __construct(Connection $db, WorldFlags $flags, WorldAccessPolicy $access) { $this->db = $db; $this->flags = $flags; $this->access = $access; }
    public function input(array $body): array
    {
        if (!is_string($body['code'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{1,79}$/D', $body['code']) || !is_string($body['name'] ?? null) || trim($body['name']) === '' || mb_strlen($body['name'], 'UTF-8') > 120
            || !is_string($body['reason'] ?? null) || trim($body['reason']) === '' || mb_strlen($body['reason'], 'UTF-8') > 255) throw new GameError('INVALID_ACHIEVEMENT', 'Укажите код, название достижения и причину изменения.', 422);
        return ['code' => $body['code'], 'name' => trim($body['name']), 'reason' => trim($body['reason'])];
    }
    public function listing(int $user, int $page, string $search, string $status): array
    {
        if ($page < 1 || $page > 1000000 || mb_strlen($search, 'UTF-8') > 120 || !in_array($status, ['all', 'earned', 'missing'], true)) throw new GameError('INVALID_FILTER', 'Некорректный фильтр достижений.', 422);
        return (new FinanceReadSnapshot($this->db))->run(function () use ($user, $page, $search, $status) {
            $this->flags->requireFlag('world_read');
            $actor = (new Query())->select('id')->from('game_actor')->where(['user_id' => $user, 'kind' => 'player'])->scalar($this->db);
            $query = (new Query())->select(['a.id', 'a.code', 'a.name', 'e.earned_at'])->from(['a' => 'achievement'])->leftJoin(['e' => 'actor_achievement'], '[[e.achievement_id]]=[[a.id]] AND [[e.actor_id]]=:actor', [':actor' => $actor ? (int)$actor : 0]);
            if ($search !== '') {
                $match = $this->db->driverName === 'pgsql' ? 'ilike' : 'like';
                $query->andWhere(['or', [$match, 'a.code', $search], [$match, 'a.name', $search]]);
            }
            if ($status === 'earned') $query->andWhere(['not', ['e.earned_at' => null]]);
            if ($status === 'missing') $query->andWhere(['e.earned_at' => null]);
            $pagination = new ListPage($page);
            $total = (int)(clone $query)->count('*', $this->db); $items = [];
            foreach ($query->orderBy(['a.id' => SORT_DESC])->offset($pagination->offset())->limit(ListPage::SIZE)->all($this->db) as $row) $items[] = ['id' => (int)$row['id'], 'code' => $row['code'], 'name' => $row['name'], 'earned' => $row['earned_at'] !== null, 'earned_at' => $row['earned_at'] === null ? null : (int)$row['earned_at']];
            return ['items' => $items, '_meta' => $pagination->metadata($total)];
        });
    }
    private function prepare(array $input): array
    {
        $this->access->requireAdmin(); $this->flags->requireFlag('world_read'); $normalized = $this->input($input);
        $row = (new Query())->from('achievement')->where(['code' => $input['code']])->one($this->db);
        $registry = (new Query())->from('world_registry')->where(['id' => 1])->one($this->db);
        return ['revisions' => ['registry' => (int)$registry['content_revision']], 'terms' => $normalized + ['achievement_id' => $row ? (int)$row['id'] : null, 'name_before' => $row ? $row['name'] : null, 'earned_records_unchanged' => true]];
    }
    public function preview(int $user, array $input): array
    {
        return (new CommandBus($this->db, $this->flags))->preview($user, 'world.achievement.publish', $input, function () use ($input) { return $this->prepare($input); });
    }
    public function publish(int $user, array $input, string $key, string $quote, array $revisions): array
    {
        $bus = new CommandBus($this->db, $this->flags);
        return $bus->execute($user, $key, 'world.achievement.publish', $input, $quote, $revisions, function ($payload, $terms, $operation) use ($user, $bus) {
            if (CanonicalJson::encode($this->prepare($payload)['terms']) !== CanonicalJson::encode($terms)) throw new GameError('ACHIEVEMENT_CHANGED', 'Достижение изменилось. Повторите расчёт.');
            $id = self::saveDefinition($this->db, $terms);
            $result = ['achievement_id' => $id] + WorldChanges::affected([]); $bus->emit($operation, $user, 'world.achievement.published', $result); return $result;
        });
    }
    private static function saveDefinition(Connection $db, array $terms): int
    {
        $id = $terms['achievement_id'];
        if ($id === null) { $db->createCommand()->insert('achievement', ['code' => $terms['code'], 'name' => $terms['name']])->execute(); $id = (int)$db->getLastInsertID(); }
        elseif ($terms['name'] !== $terms['name_before'] && $db->createCommand()->update('achievement', ['name' => $terms['name']], ['id' => $id])->execute() !== 1) throw new \RuntimeException('Achievement update failed.');
        if ($db->createCommand()->update('world_registry', ['content_revision' => new Expression('[[content_revision]]+1')], ['id' => 1])->execute() !== 1) throw new \RuntimeException('Registry update failed.');
        return (int)$id;
    }

    /** Test release owns only the missing default. Never use a player or override an admin edit. */
    public static function installTestDefault(Connection $db): void
    {
        \common\modules\world\models\domain\TestWorldSetup::requireContext();
        if (FirstConstruction::definition($db)) return;
        $db->transaction(static function () use ($db) {
            (new Locks($db))->row('world_registry', ['id'=>1]);
            if (FirstConstruction::definition($db)) return;
            $id = self::saveDefinition($db, ['achievement_id'=>null, 'code'=>FirstConstruction::CODE, 'name'=>'Первая постройка']);
            $operation = bin2hex(random_bytes(16));
            $db->createCommand()->insert('game_operation', ['id'=>$operation, 'user_id'=>null,
                'type'=>'world.achievement.publish', 'created_at'=>time()])->execute();
            $db->createCommand()->insert('game_outbox', ['id'=>bin2hex(random_bytes(16)), 'operation_id'=>$operation,
                'user_id'=>null, 'event_type'=>'world.achievement.published', 'event_version'=>1, 'created_at'=>time(),
                'payload_json'=>CanonicalJson::encode(['achievement_id'=>$id] + WorldChanges::affected([]))])->execute();
        });
    }

    /** Internal reward API. The calling domain validates its objective; never route this from HTTP. */
    public function award(int $actor, int $achievement, string $eventId, string $operation): bool
    {
        if (!$this->db->getTransaction()) throw new \LogicException('Achievement award requires a domain transaction.');
        $locks = new Locks($this->db); $locks->row('world_registry', ['id' => 1]); $who = $locks->row('game_actor', ['id' => $actor]);
        $event = (new Query())->from('game_outbox')->where(['id' => $eventId, 'operation_id' => $operation])->one($this->db);
        $code = (new Query())->select('code')->from('achievement')->where(['id'=>$achievement])->scalar($this->db);
        if (!$who || !$event || !$code) throw new \LogicException('Missing achievement award evidence.');
        $payload = json_decode($event['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        if ($code === FirstConstruction::CODE) {
            if ($who['kind'] !== 'player' || !in_array((int)$who['user_id'], FirstConstruction::builders($this->db, $event, $achievement), true)) {
                throw new \LogicException('Unverified construction contribution.');
            }
        } elseif (isset($payload['actor_id']) ? $payload['actor_id'] !== $actor : ($who['kind'] !== 'player' || (int)$who['user_id'] !== (int)$event['user_id'])) throw new \LogicException('Achievement event actor mismatch.');
        $where = ['actor_id' => $actor, 'achievement_id' => $achievement];
        if ((new Query())->from('actor_achievement')->where($where)->exists($this->db)) return false;
        $this->db->createCommand()->insert('actor_achievement', $where + ['source_event_id' => $eventId, 'operation_id' => $operation, 'earned_at' => $code === FirstConstruction::CODE ? (int)$event['created_at'] : time()])->execute();
        if ($this->db->createCommand()->update('game_actor', ['revision' => new Expression('[[revision]]+1')], ['id' => $actor])->execute() !== 1) throw new \RuntimeException('Actor revision update failed.');
        return true;
    }
}
