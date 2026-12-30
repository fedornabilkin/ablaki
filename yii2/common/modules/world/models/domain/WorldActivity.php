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
    public const TYPES = ['world.source.completed', 'world.mining.completed', 'world.construction.started', ConstructionFinished::TYPE,
        'world.repair.started', 'world.building.repaired', 'world.crop.dig', 'world.crop.sow', 'world.crop.harvested',
        'world.build.hiring', 'world.repair.hiring', 'world.mine.stock-arrived', 'world.sale.listed', 'world.canteen.serving', 'world.dump.scavenged',
        'world.market.opened', 'world.market.restocked', 'world.market.bought', 'world.market.sold',
        'world.character.arrived', 'world.character.departed', 'world.character.activity', 'world.supply.gathered'];
    private const MODES = ['ranked', 'force', 'local', 'mute'];
    public function __construct(private readonly Connection $db) {}

    public static function context(Connection $db, int $id, string $displayMode = 'ranked'): array
    {
        if (!in_array($displayMode, self::MODES, true)) throw new \InvalidArgumentException('Invalid chronicle display mode.');
        $node = (new Query())->from('world_node')->where(['id' => $id])->one($db);
        if (!$node) throw new \LogicException('Activity node missing.');
        $path = (new Query())->select(['n.id', 'n.owner_user_id', 'n.visibility', 'c.distance'])->from(['c' => 'world_node_closure'])
            ->innerJoin(['n' => 'world_node'], 'n.id=c.ancestor_id')->where(['c.descendant_id' => $id])->indexBy('distance')->all($db);
        $owners = [];
        foreach ($path as $ancestor) {
            if ($ancestor['visibility'] === 'private') $owners[(int)$ancestor['owner_user_id']] = true;
        }
        // A private path with multiple owners has no common player audience.
        return WorldReference::eventNode($id, (int)$node['root_id'], (string)$node['name']) + [
            'display_mode' => $displayMode, 'owner_user_id' => $node['owner_user_id'] === null ? null : (int)$node['owner_user_id'],
            'source_parent' => $path[1]['id'] ?? null, 'source_grandparent' => $path[2]['id'] ?? null,
            'audience_user_id' => $owners ? (count($owners) === 1 ? array_key_first($owners) : 0) : null];
    }

    /** Source commands and inventory movements hold the write locks until commit. */
    public static function record(Connection $db, string $operation, ?int $user, int $node, string $type, array $facts, ?int $occurredAt = null, string $displayMode = 'ranked', ?int $diaryUser = null): void
    {
        if (!$db->getTransaction()) throw new \LogicException('Activity requires a source transaction.');
        $context = self::context($db, $node, $displayMode);
        if ($diaryUser !== null) $context['diary_user'] = $diaryUser;
        if ($context['audience_user_id'] !== null && in_array($type, ['world.build.hiring', 'world.repair.hiring', 'world.sale.listed', 'world.canteen.serving'], true)) return;
        $db->createCommand()->insert('game_outbox', [
            'id' => bin2hex(random_bytes(16)), 'operation_id' => $operation, 'user_id' => $user,
            'event_type' => $type, 'event_version' => 1, 'created_at' => $occurredAt ?? time(),
            'payload_json' => json_encode(['activity' => $context] + $facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ])->execute();
    }

    public static function actor(Connection $db, int $user): array
    {
        $name = (new Query())->select('username')->from('user')->where(['id'=>$user])->scalar($db);
        return ['id' => $user, 'name' => (string)$name];
    }

    public static function characterAction(Connection $db, string $operation, int $user, int $node, string $action, ?int $at = null): void
    {
        self::record($db, $operation, $user, $node, 'world.character.activity',
            ['action'=>$action, 'actor'=>self::actor($db, $user)], $at, diaryUser: $action === 'recovered' ? null : $user);
    }

    public function consume(array $payload, array $event): void
    {
        if (!in_array($event['event_type'], self::TYPES, true)) return;
        // Events without a publication-time audience snapshot cannot enter the chronicle.
        $context = $payload['activity'] ?? null;
        if (!is_array($context) || empty($context['node_id']) || !array_key_exists('audience_user_id', $context)) return;
        $mode = $context['display_mode'] ?? 'ranked';
        if (!in_array($mode, self::MODES, true)) return;
        $audience = $context['audience_user_id'];
        if ($mode === 'mute') {
            $owner = (int)($context['owner_user_id'] ?? 0);
            if (!$owner || ($audience !== null && (int)$audience !== $owner)) return;
            $audience = $owner;
        }
        $type = $event['event_type'];
        if ($type === ConstructionFinished::TYPE && (int)($event['event_version'] ?? 1) !== ConstructionFinished::VERSION) return;
        $data = $type === ConstructionFinished::TYPE
            ? ConstructionFinished::project($context, (int)$event['created_at'])
            : self::project($type, $payload, $context, (int)$event['created_at']);
        $this->append((string)$event['id'], 'object', $data, $audience, $context);
    }

    private static function project(string $type, array $payload, array $context, int $at): array
    {
        $materials = in_array($type, ['world.source.completed', 'world.mining.completed', 'world.dump.scavenged', 'world.market.restocked', 'world.market.bought', 'world.market.sold'], true) ? ($payload['items'] ?? []) : [];
        $data = ['version' => 1, 'type' => $type, 'server_time' => $at]
            + WorldReference::eventNode((int)$context['node_id'], (int)$context['world_id'], (string)$context['node_name'])
            + ['actor' => in_array($type, ['world.source.completed', 'world.dump.scavenged', 'world.market.bought', 'world.market.sold', 'world.character.arrived', 'world.character.departed', 'world.character.activity', 'world.supply.gathered',
                'world.crop.dig', 'world.crop.sow', 'world.crop.harvested'], true) && isset($payload['actor'])
                ? array_intersect_key($payload['actor'], ['id' => true, 'name' => true]) : null,
            'items' => array_map(static fn(array $item) => array_intersect_key($item, ['code' => true, 'name' => true, 'quantity' => true]), $materials)];
        if ($type === 'world.character.activity') $data['action'] = $payload['action'];
        if (in_array($type, ['world.build.hiring', 'world.repair.hiring'], true)) $data['labor_budget'] = $payload['labor_budget'];
        if (in_array($type, ['world.mine.stock-arrived', 'world.sale.listed', 'world.canteen.serving'], true)) {
            $data['resource'] = array_intersect_key($payload['resource'], ['name' => true, 'code' => true]);
        }
        if (in_array($type, ['world.sale.listed', 'world.canteen.serving'], true)) $data['unit_price'] = $payload['unit_price'];
        if ($type === 'world.canteen.serving') $data += array_intersect_key($payload, array_flip(['meal_code', 'starts_at', 'ends_at']));
        return $data;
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
        if ($this->hasModes()) $location['display_mode'] = $context['display_mode'] ?? 'ranked';
        elseif (($context['display_mode'] ?? 'ranked') !== 'ranked') throw new GameError('FEATURE_DISABLED','Требуется обновление журнала.',503);
        if (isset($this->db->getTableSchema('world_activity')->columns['diary_user'])) {
            $location += ['diary_user' => $context['diary_user'] ?? null, 'occurred_at' => $data['server_time'] ?? time(), 'source_parent' => $context['source_parent'] ?? null,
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

    /** Same transaction as the purchase. No cell, payer or amount in this channel. */
    public function mapPurchased(string $operation, int $node): void
    {
        if (!$this->db->getTableSchema('world_activity')) return;
        $context = self::context($this->db, $node);
        $this->append($operation, 'map', [
            'type'=>'world.map.changed', 'version'=>1, 'node_id'=>$node,
        ], $context['audience_user_id']);
    }

    /** The map revision is the last relevant publication cursor, not a command revision. */
    private function mapChange(int $user, int $node, int $after, int $through): array
    {
        if ($user <= 0 || $through <= $after) return [];
        // The parent was checked by readable(). New builds also require a visible
        // direct child, both at publication and now. Never forward a child's ID.
        $children = (new Query())->select('descendant_id')->from('world_node_closure')
            ->where(['ancestor_id'=>$node, 'distance'=>1]);
        $build = ['and', ['scope'=>'object', 'event_type'=>'world.construction.started', 'node_id'=>$children],
            ['node_id'=>Node::visibleTo($user)->select('id')]];
        if (isset($this->db->getTableSchema('world_activity')->columns['source_parent'])) {
            $build[] = ['source_parent'=>$node];
        }
        $revision = (new Query())->from('world_activity')
            ->where(['between', 'id', $after + 1, $through])
            ->andWhere(['or', ['user_id'=>null], ['user_id'=>$user]])
            ->andWhere(['or', ['scope'=>'map', 'node_id'=>$node], $build])
            ->max('id', $this->db);
        return $revision ? ['map_change'=>['version'=>1, 'map_id'=>$node, 'revision'=>(int)$revision]] : [];
    }

    public function inboxChanged(int $user): void
    {
        if ($this->db->getTableSchema('world_activity') !== null) {
            $this->append(bin2hex(random_bytes(16)), 'inbox', ['type' => 'notification.read'], $user);
        }
    }

    private function hasModes(): bool
    {
        return isset($this->db->getTableSchema('world_activity')->columns['display_mode']);
    }

    private function subtree(Node $place, int $user): Query
    {
        $rank = new Expression("CASE
            WHEN a.event_type IN ('world.build.hiring', 'world.repair.hiring') THEN 1
            WHEN a.event_type = 'world.construction.finished' AND origin.hierarchy_level <= 4 THEN 1
            WHEN a.event_type IN ('world.construction.started', 'world.construction.finished', 'world.mine.stock-arrived', 'world.sale.listed', 'world.canteen.serving', 'world.market.opened', 'world.market.restocked') THEN 2
            WHEN a.event_type IN ('world.source.completed', 'world.building.repaired', 'world.crop.harvested') THEN 3
            ELSE 4 END");
        $visibleNodes = Node::visibleTo($user)->select(['id', 'hierarchy_level', 'owner_user_id']);
        $subtree = (new Query())->select('descendant_id')->from('world_node_closure')
            ->where(['ancestor_id' => $place->id]);
        $hasModes = $this->hasModes();
        $mode = $hasModes ? 'a.display_mode' : new Expression("'ranked'");
        $ranked = (new Query())->select(['a.*', 'event_rank' => $rank, 'mode' => $mode])->from(['a' => 'world_activity'])
            ->innerJoin(['origin' => $visibleNodes], 'origin.id = a.node_id')
            ->where(['a.scope' => 'object', 'a.node_id' => $subtree])
            ->andWhere($user > 0 ? ['or', ['a.user_id' => null], ['a.user_id' => $user]] : ['a.user_id'=>null]);
        if ($hasModes) {
            $ranked->andWhere(['or', ['<>', 'a.display_mode', 'mute'], ['origin.owner_user_id' => $user, 'a.user_id' => $user]]);
        }
        return (new Query())->from(['ranked' => $ranked]);
    }

    private function present(array $row): array
    {
        $data = json_decode($row['payload_json'],true,512,JSON_THROW_ON_ERROR);
        if (isset($row['event_rank'])) $data['rank'] = (int)$row['event_rank'];
        if ($row['scope'] === 'object') $data['display_mode'] = $row['display_mode'] ?? 'ranked';
        $data['id'] = WorldReference::eventId($row['source_id'], $row['scope']);
        $data['cursor'] = (int)$row['id'];
        return $data;
    }

    private function spotlight(Query $subtree, int $node, int $rank, int $high): ?array
    {
        $candidates = (clone $subtree)->andWhere(['mode' => 'ranked'])->andWhere(['<>', 'node_id', $node])
            ->andWhere(['>', 'event_rank', $rank])->andWhere(['<=', 'id', $high]);
        $recent = (clone $candidates)->select(['id', 'source_id'])->orderBy(['id' => SORT_DESC])->limit(32)->all($this->db);
        // A stable random priority keeps the same story across reads, pagination and reconnects.
        $best = null;
        $selected = null;
        foreach ($recent as $row) {
            $score = hash('sha256', $node.':'.$row['source_id']);
            if ($best === null || strcmp($score, $best) < 0) {
                $best = $score;
                $selected = $row['id'];
            }
        }
        $row = $selected === null ? null : $candidates->andWhere(['id' => $selected])->one($this->db);
        return $row ? $this->present($row) : null;
    }

    public function history(int $user, string $scope, ?int $node, ?string $cursor = null, ?int $after = null): array
    {
        if (!in_array($scope, ['object', 'world', 'personal', 'chronicle'], true)) throw new GameError('INVALID_SCOPE', 'Некорректная область событий.', 422);
        $sample = null;
        if ($scope === 'chronicle') {
            $world = EconomyRuntime::world($this->db);
            $query = $this->subtree(Node::readable($world, 0), 0)
                ->andWhere(['world_id' => $world, 'mode' => ['ranked', 'force']]);
        } elseif ($scope === 'personal') {
            $scopes = ['scope'=>'personal'];
            if ($user > 0 && $this->hasModes()) {
                $ownedNodes = Node::visibleTo($user)->select('id')->andWhere(['owner_user_id' => $user]);
                $scopes = ['or', $scopes, ['scope' => 'object', 'display_mode' => 'mute', 'node_id' => $ownedNodes]];
            }
            $query = (new Query())->from('world_activity')->where(['user_id'=>$user])->andWhere($scopes);
        } else {
            if (!$node) throw new GameError('INVALID_SCOPE', 'Выберите объект.', 422);
            $place = Node::readable($node, $user);
            if ($scope === 'world' && (int)$place->hierarchy_level !== 1) throw new GameError('INVALID_SCOPE', 'Выберите мир.', 422);
            $level = (int)$place->hierarchy_level;
            $maxRank = $level <= 2 ? 1 : ($level <= 4 ? 2 : 3);
            $subtree = $this->subtree($place, $user);
            $include = ['or', ['node_id' => $node], ['mode' => 'force'],
                ['and', ['mode' => 'ranked'], ['<=', 'event_rank', $maxRank]]];
            // Already visible, ranked facts about this player's own movements and work.
            // Do not promote these events to the city, or to another player's feed.
            if ($user > 0 && $place->hasAttribute('node_type') && $place->node_type === 'PLOT' && $place->hasAttribute('plot_kind') && $place->plot_kind === 'campsite') {
                $field = fn(string $key) => new Expression(match ($this->db->driverName) {
                    'pgsql' => "payload_json::jsonb #>> '{".str_replace('.', ',', $key)."}'",
                    'sqlite' => "CAST(json_extract(payload_json, '$.$key') AS TEXT)",
                    default => "JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.$key'))",
                });
                $include[] = ['and', ['mode'=>'ranked'], ['=', $field('actor.id'), (string)$user],
                    ['or', ['event_type'=>['world.character.arrived','world.character.departed']],
                        ['and', ['event_type'=>'world.character.activity'], ['or', ['=', $field('action'), 'build'], ['=', $field('action'), 'repair']]]]];
            }
            $query = (clone $subtree)->andWhere($include);
        }
        $high = (int)(new Query())->select('value')->from('world_activity_clock')->where(['id' => 1])->scalar($this->db);
        $before = $high + 1; $snapshot = $high;
        if (isset($level) && $level <= 3 && $cursor === null) $sample = $this->spotlight($subtree,$node,$maxRank,$high);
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
            if ($after && $after < $high) {
                $oldest = (new Query())->select('created_at')->from('world_activity')->where(['id' => $after])->scalar($this->db);
                $reset = $oldest === false || (int)$oldest < time() - 86400;
            }
            $query->andWhere(['>', 'id', $after])->orderBy(['id' => SORT_ASC]);
        } else $query->andWhere(['<', 'id', $before])->orderBy(['id' => SORT_DESC]);
        $rows = $reset || $after === $snapshot ? [] : $query->limit(31)->all($this->db);
        $more = count($rows) > 30; $rows = array_slice($rows, 0, 30);
        $items = array_map([$this,'present'],$rows);
        if ($scope === 'personal' && $rows) {
            $finds = array_filter($rows, static fn($row) => in_array($row['event_type'], WorldFinds::EVENTS, true));
            $places = (new WorldFinds($this->db))->visiblePlaces($user, array_column($finds, 'node_id'));
            foreach ($finds as $index => $row) {
                $id = (int)$row['node_id'];
                $allowed = isset($places[$id]) && ($items[$index]['node_id'] ?? null) === $id;
                $items[$index]['map_node_id'] = $allowed ? $id : null;
                $items[$index]['node_name'] = $allowed ? $places[$id] : '';
                // Older clients require a positive node_id even for a text-only event.
                if (!$allowed) $items[$index]['node_id'] = (int)$row['world_id'];
            }
        }
        if ($scope === 'chronicle' && $rows) {
            $targets = (new PublicAtlas($this->db))->storyTargets($world, array_column($rows, 'node_id'));
            foreach ($items as $index => $story) {
                $origin = (int)$rows[$index]['node_id'];
                // A public fact is not a grant to navigate to its source.
                $allowed = isset($targets[$origin]) && ($story['node_id'] ?? null) === $origin;
                $items[$index]['map_node_id'] = $allowed ? $origin : null;
                // Released tabs require a positive node_id even for plain text.
                // Scope it to the readable world, never the hidden origin.
                // Only map_node_id grants a link. Stored events are untouched.
                if (!$allowed) $items[$index]['node_id'] = $world;
            }
        }
        $last = $rows ? (int)end($rows)['id'] : $high;
        $through = $after !== null && $more ? $last : $high;
        $signal = !$reset && $after !== null && in_array($scope, ['object','world'], true)
            ? $this->mapChange($user, $node, $after, $through) : [];
        return $signal + ['items' => $items, 'spotlight'=>$sample, 'next_cursor' => $after === null && $more ? "$snapshot:$last" : null,
            'cursor' => $through, 'reset' => $reset,
            'stream_enabled' => getenv($scope === 'personal' ? 'WORLD_NOTIFICATION_STREAM' : 'WORLD_ACTIVITY_STREAM') === '1',
            'server_time' => time()];
    }
}
