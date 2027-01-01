<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Build, Node};
use common\modules\world\support\GameError;
use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftOperationJournal, CraftStorage};
use common\modules\world\support\JobQueue;
use yii\db\{Connection, Query};

final class WorldFinds
{
    public const JOB = 'world.find.resolve';
    private const CAMP = ['classic-water', 'classic-log', 'classic-herb'];
    private const CITY = ['classic-rope', 'classic-plank', 'classic-bottle'];

    public function __construct(private readonly Connection $db) {}

    public const EVENTS = ['world.item.found', 'world.item.left', 'world.item.lost'];

    /** Recheck a page at read time. A personal receipt never grants access to the place. */
    public function visiblePlaces(int $user, array $ids): array
    {
        if (!$ids || $user <= 0) return [];
        $nodes = Node::visibleTo($user)->select(['id', 'name', 'code'])
            ->andWhere(['id' => array_unique($ids), 'root_id' => EconomyRuntime::world($this->db), 'status' => 'active'])
            ->asArray()->all($this->db);
        $places = [];
        foreach ($nodes as $node) {
            if ($node['code'] === Casino::CODE) {
                try { (new Casino($this->db))->requireNodeEntry($user, $node['code']); }
                catch (GameError $denied) { continue; }
            }
            $places[(int)$node['id']] = $node['name'];
        }
        return $places;
    }

    private function policy(): ?array
    {
        if (!$this->db->getTableSchema('world_find_policy') || !(new CraftStorage($this->db))->isCanonical()) return null;
        return (new Query())->from('world_find_policy')->where(['id' => 1])->one($this->db) ?: null;
    }

    private function pool(?int $from, int $to): array
    {
        if (!$from) return [];
        $place = (new Query())->select(['n.plot_kind', 'n.settlement_kind'])->from(['a' => 'world_node_closure'])
            ->innerJoin(['b' => 'world_node_closure'], 'b.ancestor_id=a.ancestor_id')
            ->innerJoin(['n' => 'world_node'], 'n.id=a.ancestor_id')
            ->where(['a.descendant_id' => $from, 'b.descendant_id' => $to])
            ->andWhere(['or', ['n.plot_kind' => 'campsite'], ['n.settlement_kind' => 'city']])
            ->orderBy(['n.depth' => SORT_DESC])->one($this->db);
        if (!$place) return [];
        return $place['plot_kind'] === 'campsite' ? self::CAMP : self::CITY;
    }

    public function walk(int $user, array $current, array $route, int $now): void
    {
        if (!($policy = $this->policy())) return;
        $key = 'walk:' . $user . ':';
        if ($current['journey']) $this->db->createCommand()->update('game_job', ['status' => 'done', 'finished_at' => $now, 'lease_until' => null],
            ['type' => self::JOB, 'business_key' => $key . $current['revision'], 'status' => ['pending', 'running']])->execute();
        if (isset($route['cell'])) return; // A square is not an arrival at a new building.
        if (!$route['distance_mm'] || !$route['duration_seconds']) return;
        $node = $route['node_id'];
        $code = $this->draw($policy, $this->pool($current['node_id'], $node));
        $loss = null;
        if ($route['duration_seconds'] >= $policy['long_walk_seconds'] && random_int(1, 100) <= $policy['loss_percent']) {
            $ground = new WorldGround($this->db);
            $pack = $ground->pack($user);
            if ($this->full($pack)) {
                $choices = array_values(array_filter($ground->choices($pack), static fn($c) => $c['slot'] <= $pack['capacity']));
                if ($choices) $loss = $choices[array_rand($choices)];
            }
        }
        if ($code || $loss) (new JobQueue($this->db))->enqueue(self::JOB, $key . ($current['revision'] + 1),
            ['node_id' => $node, 'occurred_at' => $now + $route['duration_seconds'], 'position' => $route['position'], 'code' => $code, 'loss' => $loss ? array_intersect_key($loss, ['id' => true, 'revision' => true]) : null],
            $user, $now + $route['duration_seconds']);
    }

    private function full(array $pack): bool
    {
        return (int)(new Query())->from('craft_inventory')->where(['storage_id' => $pack['id']])
            ->andWhere(['between', 'slot', 1, (int)$pack['capacity']])->andWhere(['>', 'item_quantity', 0])->count('*', $this->db) >= (int)$pack['capacity'];
    }

    public function construction(Build $build): void
    {
        if (!($policy = $this->policy())) return;
        $node = (int)$build->parent_id;
        foreach ($build->getWork()->andWhere(['>', 'seconds', 0])->select('user_id')->distinct()->column() as $user) {
            if ($code = $this->draw($policy, self::CITY)) (new JobQueue($this->db))->enqueue(self::JOB, 'build:' . $build->id . ':' . $user,
                ['node_id' => $node, 'occurred_at' => time(), 'position' => (new WorldWalk($this->db))->anchor($node), 'code' => $code, 'loss' => null], (int)$user);
        }
    }

    private function draw(array $policy, array $pool): ?string
    {
        if (!$pool || random_int(1, 100) > $policy['find_percent']) return null;
        $codes = (new Query())->select('code')->from('craft_item')->where(['code' => $pool, 'active' => 1, 'destroyable' => 1])->column($this->db);
        return $codes ? $codes[array_rand($codes)] : null;
    }

    public function perform(array $payload, array $job): void
    {
        $node = (int)$payload['node_id'];
        if (!(new Query())->from('world_node')->where(['id' => $node, 'root_id' => EconomyRuntime::world($this->db), 'status' => 'active'])->exists($this->db)) return;
        $user = (int)$job['owner_user_id'];
        $store = new CraftStorage($this->db);
        $store->workspaceNodeId = $node;
        $operation = (new CraftOperationJournal($store))->operation($user, self::JOB);
        $ground = new WorldGround($this->db, $operation);
        $pack = $ground->pack($user);
        $inventory = new CanonicalInventory($store);
        $at = (int)($payload['occurred_at'] ?? time());
        if ($payload['loss'] && $this->full($pack)) {
            $row = (new Query())->from('craft_inventory')->where($payload['loss'] + ['storage_id' => $pack['id'], 'user_id' => $user])->one($this->db);
            if ($row && (int)$row['slot'] <= (int)$pack['capacity']) {
                $item = (new Query())->from('craft_item')->where(['id' => $row['item_id']])->one($this->db);
                if ($item && $inventory->groundAvailability([$row], [$item['id'] => $item])[$row['id']] > 0) {
                    $ground->drop($user, $node, $payload['position'], $row, $item, 1);
                    $this->journal($user, $node, 'world.item.lost', $item, $at);
                }
            }
        }
        if (!$payload['code']) return;
        $item = (new Query())->from('craft_item')->where(['code' => $payload['code'], 'active' => 1, 'destroyable' => 1])->one($this->db);
        if (!$item) return;
        $plan = $inventory->planCraft([], $pack, [], [], $item, 1);
        if ($plan['output_fits']) {
            $inventory->applyCraft($user, $plan, $pack, [], $item, 'world.find');
            $this->journal($user, $node, 'world.item.found', $item, $at);
        } else {
            $ground->leaveFind($user, $node, $payload['position'], $item);
            $this->journal($user, $node, 'world.item.left', $item, $at);
        }
    }

    private function journal(int $user, int $node, string $type, array $item, int $at): void
    {
        $context = WorldActivity::context($this->db, $node);
        (new WorldActivity($this->db))->append(bin2hex(random_bytes(16)), 'personal', [
            'version' => 1, 'type' => $type, 'server_time' => $at, 'node_id' => $node, 'world_id' => $context['world_id'],
            'node_name' => $context['node_name'], 'actor' => null, 'items' => [['code' => $item['code'], 'name' => $item['name'], 'quantity' => 1]],
        ], $user);
    }
}
