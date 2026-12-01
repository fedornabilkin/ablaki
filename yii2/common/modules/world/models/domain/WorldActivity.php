<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\support\GameError;
use common\modules\world\support\Locks;
use common\modules\world\support\RealtimeWake;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;

/** Committed projections; the clock lock serializes publication, not source gameplay. */
class WorldActivity
{
    public const TYPES = ['world.source.completed', 'world.mining.completed', 'world.construction.started', 'world.construction.finished',
        'world.repair.started', 'world.building.repaired', 'world.crop.dig', 'world.crop.sow', 'world.crop.harvested',
        'world.build.hiring', 'world.repair.hiring', 'world.mine.stock-arrived', 'world.sale.listed', 'world.canteen.serving', 'world.dump.scavenged',
        'world.character.arrived', 'world.character.departed'];
    public function __construct(private readonly Connection $db) {}

    public static function context(Connection $db, int $id): array
    {
        $node = (new Query())->from('world_node')->where(['id' => $id])->one($db);
        if (!$node) throw new \LogicException('Activity node missing.');
        $path = (new Query())->select(['n.id', 'n.owner_user_id', 'n.visibility', 'c.distance'])->from(['c' => 'world_node_closure'])
            ->innerJoin(['n' => 'world_node'], 'n.id=c.ancestor_id')->where(['c.descendant_id' => $id])->indexBy('distance')->all($db);
        $owners = [];
        foreach ($path as $ancestor) {
            if ($ancestor['visibility'] === 'private') $owners[(int)$ancestor['owner_user_id']] = true;
        }
        // A private path with multiple owners has no common player audience.
        return ['node_id' => $id, 'world_id' => (int)$node['root_id'], 'node_name' => (string)$node['name'],
            'source_parent' => $path[1]['id'] ?? null, 'source_grandparent' => $path[2]['id'] ?? null,
            'audience_user_id' => $owners ? (count($owners) === 1 ? array_key_first($owners) : 0) : null];
    }

    /** Source commands and inventory movements hold the write locks until commit. */
    public static function record(Connection $db, string $operation, ?int $user, int $node, string $type, array $facts, ?int $occurredAt = null): void
    {
        if (!$db->getTransaction()) throw new \LogicException('Activity requires a source transaction.');
        $context = self::context($db, $node);
        if ($context['audience_user_id'] !== null && in_array($type, ['world.build.hiring', 'world.repair.hiring', 'world.sale.listed', 'world.canteen.serving'], true)) return;
        $db->createCommand()->insert('game_outbox', [
            'id' => bin2hex(random_bytes(16)), 'operation_id' => $operation, 'user_id' => $user,
            'event_type' => $type, 'event_version' => 1, 'created_at' => $occurredAt ?? time(),
            'payload_json' => json_encode(['activity' => $context] + $facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ])->execute();
    }

    public function consume(array $payload, array $event): void
    {
        if (!in_array($event['event_type'], self::TYPES, true)) return;
        // Events without a publication-time audience snapshot cannot enter the chronicle.
        $context = $payload['activity'] ?? null;
        if (!is_array($context) || empty($context['node_id']) || !array_key_exists('audience_user_id', $context)) return;
        $type = $event['event_type'];
        $materials = in_array($type, ['world.source.completed', 'world.mining.completed', 'world.dump.scavenged'], true) ? ($payload['items'] ?? []) : [];
        $data = ['version' => 1, 'type' => $type, 'server_time' => (int)$event['created_at'],
            'node_id' => (int)$context['node_id'], 'world_id' => (int)$context['world_id'],
            'node_name' => (string)$context['node_name'],
            'actor' => in_array($type, ['world.source.completed', 'world.dump.scavenged', 'world.character.arrived', 'world.character.departed'], true) && isset($payload['actor'])
                ? array_intersect_key($payload['actor'], ['id' => true, 'name' => true]) : null,
            'items' => array_map(static fn(array $item) => array_intersect_key($item, ['code' => true, 'name' => true, 'quantity' => true]), $materials)];
        if (in_array($type, ['world.build.hiring', 'world.repair.hiring'], true)) $data['labor_budget'] = $payload['labor_budget'];
        if (in_array($type, ['world.mine.stock-arrived', 'world.sale.listed', 'world.canteen.serving'], true)) {
            $data['resource'] = array_intersect_key($payload['resource'], ['name' => true, 'code' => true]);
        }
        if (in_array($type, ['world.sale.listed', 'world.canteen.serving'], true)) $data['unit_price'] = $payload['unit_price'];
        if ($type === 'world.canteen.serving') $data += array_intersect_key($payload, array_flip(['meal_code', 'starts_at', 'ends_at']));
        $this->append((string)$event['id'], 'object', $data, $context['audience_user_id'], $context);
    }

    public function append(string $source, string $scope, array $data, ?int $user, array $context = []): void
    {
        if (!$this->db->getTransaction()) throw new \LogicException('Activity requires a transaction.');
        $clock = (new Locks($this->db))->row('world_activity_clock', ['id' => 1]);
        if (!$clock) throw new \LogicException('Activity migration required.');
        if ((new Query())->from('world_activity')->where(['source_id' => $source, 'scope' => $scope])->exists($this->db)) return;
        $id = (int)$clock['value'] + 1;
        $this->db->createCommand()->update('world_activity_clock', ['value' => $id], ['id' => 1])->execute();
        $location = [];
        if (isset($this->db->getTableSchema('world_activity')->columns['diary_user'])) {
            $location = ['diary_user' => $context['diary_user'] ?? null, 'occurred_at' => $data['server_time'] ?? time(), 'source_parent' => $context['source_parent'] ?? null,
                'source_grandparent' => $context['source_grandparent'] ?? null];
        }
        $this->db->createCommand()->insert('world_activity', $location + [
            'id' => $id, 'source_id' => $source, 'scope' => $scope, 'user_id' => $user,
            'world_id' => $data['world_id'] ?? null, 'node_id' => $data['node_id'] ?? null,
            'event_type' => $data['type'], 'payload_json' => json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => time(),
        ])->execute();
        RealtimeWake::afterCommit($this->db);
    }

    public function inboxChanged(int $user): void
    {
        if ($this->db->getTableSchema('world_activity') !== null) {
            $this->append(bin2hex(random_bytes(16)), 'inbox', ['type' => 'notification.read'], $user);
        }
    }

    private function objectHistoryQuery(Node $place, int $user): Query
    {
        $maxChildRank = match ((int)$place->hierarchy_level) {
            1, 2 => 1,
            3, 4 => 2,
            default => 3,
        };
        $rank = new Expression("CASE
            WHEN a.event_type IN ('world.build.hiring', 'world.repair.hiring') THEN 1
            WHEN a.event_type = 'world.construction.finished' AND origin.hierarchy_level <= 4 THEN 1
            WHEN a.event_type IN ('world.construction.started', 'world.construction.finished', 'world.mine.stock-arrived', 'world.sale.listed', 'world.canteen.serving') THEN 2
            WHEN a.event_type IN ('world.source.completed', 'world.building.repaired', 'world.crop.harvested') THEN 3
            ELSE 4 END");
        $visibleNodes = Node::visibleTo($user)->select(['id', 'hierarchy_level']);
        $subtree = (new Query())->select('descendant_id')->from('world_node_closure')
            ->where(['ancestor_id' => $place->id]);
        $ranked = (new Query())->select(['a.*', 'event_rank' => $rank])->from(['a' => 'world_activity'])
            ->innerJoin(['origin' => $visibleNodes], 'origin.id = a.node_id')
            ->where(['a.scope' => 'object', 'a.node_id' => $subtree])
            ->andWhere(['or', ['a.user_id' => null], ['a.user_id' => $user]]);

        return (new Query())->from(['ranked' => $ranked])
            ->where(['or', ['node_id' => $place->id], ['<=', 'event_rank', $maxChildRank]]);
    }

    public function history(int $user, string $scope, ?int $node, ?string $cursor = null, ?int $after = null): array
    {
        if (!in_array($scope, ['object', 'world', 'personal'], true)) throw new GameError('INVALID_SCOPE', 'Некорректная область событий.', 422);
        if ($scope === 'personal') {
            $query = (new Query())->from('world_activity')->where(['scope' => 'personal', 'user_id' => $user]);
        } else {
            if (!$node) throw new GameError('INVALID_SCOPE', 'Выберите объект.', 422);
            $place = Node::readable($node, $user);
            if ($scope === 'world' && (int)$place->hierarchy_level !== 1) throw new GameError('INVALID_SCOPE', 'Выберите мир.', 422);
            $query = $this->objectHistoryQuery($place, $user);
        }
        $high = (int)(new Query())->select('value')->from('world_activity_clock')->where(['id' => 1])->scalar($this->db);
        $before = $high + 1; $snapshot = $high;
        if ($cursor !== null) {
            if (!preg_match('/^([0-9]+):([0-9]+)$/D', $cursor, $m) || strlen($cursor) > 33) throw new GameError('INVALID_CURSOR', 'Некорректный курсор.', 422);
            $snapshot = (int)$m[1]; $before = (int)$m[2];
            if ($snapshot > $high || $before > $snapshot + 1) throw new GameError('INVALID_CURSOR', 'Некорректный курсор.', 422);
        }
        $query->andWhere(['<=', 'id', $snapshot]);
        $reset = false;
        if ($after !== null) {
            $reset = $after > $high;
            // Replay window is 24 hours, separate from retained REST history.
            $oldest = (new Query())->select('created_at')->from('world_activity')->where(['id' => $after])->scalar($this->db);
            if ($after && $after < $high && ($oldest === false || (int)$oldest < time() - 86400)) $reset = true;
            $query->andWhere(['>', 'id', $reset ? $high : $after])->orderBy(['id' => SORT_ASC]);
        } else $query->andWhere(['<', 'id', $before])->orderBy(['id' => SORT_DESC]);
        $rows = $query->limit(31)->all($this->db); $more = count($rows) > 30; $rows = array_slice($rows, 0, 30);
        $items = [];
        foreach ($rows as $row) {
            $data = json_decode($row['payload_json'], true, 512, JSON_THROW_ON_ERROR);
            if (isset($row['event_rank'])) $data['rank'] = (int)$row['event_rank'];
            $data['id'] = $row['source_id'] . ':' . $row['scope']; $data['cursor'] = (int)$row['id'];
            $items[] = $data;
        }
        $last = $rows ? (int)end($rows)['id'] : $high;
        return ['items' => $items, 'next_cursor' => $after === null && $more ? "$snapshot:$last" : null,
            'cursor' => $after !== null && $more ? $last : $high, 'reset' => $reset,
            'stream_enabled' => getenv($scope === 'personal' ? 'WORLD_NOTIFICATION_STREAM' : 'WORLD_ACTIVITY_STREAM') === '1',
            'server_time' => time()];
    }
}
