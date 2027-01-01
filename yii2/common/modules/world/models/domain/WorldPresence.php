<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\{GameError, JobQueue, ListPage, Locks, RealtimeWake};
use common\services\user\PublicProfile;
use yii\db\{Connection, Expression, Query};

/** A character's physical location persists after the player's socket disconnects. */
final class WorldPresence
{
    public const ARRIVAL_JOB = 'world.presence.arrive';
    public const TTL = 90;
    public function __construct(private readonly Connection $db) {}
    public function ready(): bool { return $this->db->getTableSchema('world_presence') !== null; }
    public function timed(): bool { return isset($this->db->getTableSchema('world_presence')->columns['walk_speed_mm_s']); }

    public function current(int $user, ?int $now = null): array
    {
        $row = $this->ready() && $user > 0 ? (new Query())->from('world_presence')->where(['user_id' => $user])->one($this->db) : null;
        return $this->location($user, $row ?: null, $now ?? time());
    }

    private function location(int $user, ?array $row, int $now): array
    {
        if (!$this->timed()) return WorldReference::location($row ? (int)$row['node_id'] : null, (int)($row['revision'] ?? 0));
        $initial = null;
        if (!$row && $user > 0) {
            $initial = (new Query())->select(new Expression('COALESCE(m.starter_site_id, r.active_world_id)'))->from(['r' => 'world_registry'])
                ->leftJoin(['m' => 'world_membership'], 'm.world_id=r.active_world_id AND m.user_id=:user', [':user' => $user])
                ->where(['r.id' => 1])->scalar($this->db);
        }
        return (new WorldWalk($this->db))->location($row, $initial ? (int)$initial : null, $now);
    }

    public function withNames(int $user, array $current): array
    {
        $target = $current['journey']['target_node_id'] ?? null;
        $names = (new WorldAccessPolicy($user))->nodeNames($this->db,[$current['node_id'],$target]);
        $current['node_name'] = $names[$current['node_id']] ?? null;
        if ($target) $current['journey']['target_node_name'] = $names[$target] ?? null;
        return $current;
    }

    /** A single source for counters and the list opened from a counter. */
    private function locations(): Query
    {
        $now = time();
        $locations = (new Query())->select(['node_id', 'user_id'])->from('world_presence');
        if ($this->timed()) {
            $locations->andWhere(['or', ['walk_arrives_at' => null], ['<=', 'walk_arrives_at', $now]]);
            // Until the first visit a member occupies their campsite, just as in current().
            if ($this->db->getTableSchema('world_membership')) {
                $initial = (new Query())->select(['m.starter_site_id', 'm.user_id'])->from(['m' => 'world_membership'])
                    ->innerJoin(['r' => 'world_registry'], 'r.id=1 AND r.active_world_id=m.world_id')
                    ->leftJoin(['p' => 'world_presence'], 'p.user_id=m.user_id')->where(['p.user_id' => null]);
                $locations->union($initial, true);
            }
        }
        return $locations;
    }

    public function occupancy(): Query
    {
        return (new Query())->select(['node_id', 'count' => new Expression('COUNT(*)')])->from(['locations' => $this->locations()])
            ->groupBy('node_id')->orderBy('node_id');
    }

    private function visibleBranch(array $ids, WorldAccessPolicy $policy): Query
    {
        $descendants = (new Query())->select('descendant_id')->from('world_node_closure')->where(['ancestor_id' => $ids]);
        return $policy->filter((new Query())->from(['n' => 'world_node']))->andWhere(['n.id' => $descendants]);
    }

    public function counts(array $ids, WorldAccessPolicy $policy): array
    {
        if (!$ids || !$this->ready()) return [];
        $rows = $this->visibleBranch($ids, $policy)->select(['n.id', 'n.parent_id', 'direct_count' => 'p.count'])
            ->leftJoin(['p' => $this->occupancy()], 'p.node_id=n.id')->all($this->db);
        $roots = array_intersect($ids, array_column($rows, 'id'));
        $visitor = new CharacterCountVisitor();
        $result = [];
        foreach (WorldComposite::trees($rows, $roots) as $id => $tree) $result[$id] = $tree->accept($visitor)['count'];
        return $result;
    }

    public function users(int $user, int $node, int $page, string $search): array
    {
        $policy = new WorldAccessPolicy($user);
        (new WorldQuery($this->db, $policy))->record($node);
        if ($page < 1 || $page > 1000000) throw new GameError('INVALID_PAGINATION', 'Некорректная страница.', 422);
        $size = ListPage::SIZE;
        $total = 0;
        $items = [];
        if ($this->ready()) {
            $query = $this->visibleBranch([$node], $policy)
                ->innerJoin(['p' => $this->locations()], 'p.node_id=n.id')
                ->innerJoin(['u' => 'user'], 'u.id=p.user_id');
            if ($search !== '') $query->andWhere(['like', 'LOWER([[u.username]])', mb_strtolower($search, 'UTF-8')]);
            $total = (int)(clone $query)->count('*', $this->db);
            $page = min($page, max(1, (int)ceil($total / $size)));
            $rows = $query->select(['u.id', 'u.username'])->orderBy(['u.id' => SORT_DESC])
                ->offset(($page - 1) * $size)->limit($size)->all($this->db);
            foreach ($rows as $row) $items[] = PublicProfile::reference((int)$row['id'], $row['username']);
        }
        return ['node_id' => $node, 'items' => $items, '_meta' => (new ListPage($page))->metadata($total)];
    }

    /** Only the viewer's own live snapshot carries the visible branch. Never a receipt or another player's route. */
    private function mapLocation(WorldAccessPolicy $policy, array $current): array
    {
        $node = $current['node_id'];
        if (!$node) return $this->withNames($policy->userId(), $current) + ['map_path' => []];

        // One filtered query replaces the name lookup. A gap must not disclose even a partial branch.
        $rows = $policy->filter((new Query())->from(['n' => 'world_node']))
            ->select(['n.id', 'n.name', 'n.parent_id'])
            ->innerJoin(['path' => 'world_node_closure'], 'path.ancestor_id=n.id')
            ->andWhere(['path.descendant_id' => $node])->orderBy(['path.distance' => SORT_DESC])->all($this->db);
        $ids = [];
        $parent = 0;
        foreach ($rows as $row) {
            if ((int)$row['parent_id'] !== $parent) break;
            $ids[] = $parent = (int)$row['id'];
        }
        if ($parent !== $node) return $current + ['node_name' => null, 'map_path' => []];
        return $current + ['node_name' => $row['name'], 'map_path' => $ids];
    }

    /** Both the view and a fresh command use the same permission-filtered geometry. */
    private function passage(int $user, array $current, array &$route, ?array &$points, ?array &$segments=null): ?int
    {
        $points = (new WalkPassage($this->db,$user))->path($current,$route,$segments,$via);
        if ($via) return $via;
        if ($points === null) return (new YardCrossing($this->db))->barrier($current,$route);
        if (!$points || !isset($this->db->getTableSchema('world_presence')->columns['walk_path_json'])) return 0;
        $distance = WorldWalk::length($points);
        $route['distance_mm'] = (int)round($distance);
        $route['duration_seconds'] = max(1,(int)ceil($distance/$route['speed_mm_s']));
        return null;
    }

    public function state(int $user, int $node, ?array $cell=null): array
    {
        $now = time();
        $policy = new WorldAccessPolicy($user);
        $place = (new WorldQuery($this->db, $policy))->record($node);
        $ids = $policy->filter((new Query())->select('n.id')->from(['n' => 'world_node']))
            ->andWhere(['or', ['n.id' => $node], ['n.parent_id' => $node]])->column($this->db);
        $counts = $this->counts($ids, $policy);
        $items = [];
        foreach ($ids as $id) $items[] = ['node_id' => (int)$id, 'count' => $counts[$id] ?? 0];
        $current = $this->mapLocation($policy, $this->current($user, $now));
        $state = ['enabled' => $this->ready(), 'ground_enabled' => $this->db->getTableSchema('world_ground_item') !== null, 'current' => $current, 'items' => $items, 'ttl' => self::TTL, 'server_time' => $now];
        if ($this->timed() && $place['status'] === 'active') {
            $sameJourney = ($current['journey']['target_node_id'] ?? null) === $node && ($current['journey']['cell'] ?? null)===$cell;
            $here = $cell ? ($current['cell'] ?? null)===$cell : $current['node_id']===$node;
            $to = $sameJourney ? $current['journey']['to'] : (new WorldWalk($this->db))->destination($node,$cell);
            $state['destination'] = WorldWalk::route($current['position'], $to, $node, $here);
            if ($cell) $state['destination']['cell']=$cell;
            // Keep the destination shape: older tabs treat an absent destination as immediate entry.
            if (!$sameJourney && !$here && ($yard = $this->passage($user,$current,$state['destination'],$points)) !== null) {
                $state['destination']['blocked'] = 'WALK_UNEXPLORED';
                if (!$yard) $state['destination']['passage_blocked'] = true;
                elseif ($via = $this->approach($user,$current,$node,$yard)) $state['destination']['via'] = $via;
            }
            if ($sameJourney) {
                $state['destination']['duration_seconds'] = $current['journey']['arrives_at'] - $now;
                $row = (new Query())->from('world_presence')->where(['user_id'=>$user,'revision'=>$current['revision']])->one($this->db);
                if ($row && ($saved = WorldWalk::snapshot($row))) {
                    $total = $current['journey']['arrives_at'] - $current['journey']['started_at'];
                    $state['destination']['distance_mm'] = (int)round(WorldWalk::length($saved['points']) * $state['destination']['duration_seconds'] / $total);
                }
                $state['destination']['speed_mm_s'] = $current['speed_mm_s'];
            }
        }
        return $state;
    }

    /** Replays run through Command. A request with an old revision cannot change the route. */
    public function visit(int $user, int $node, int $revision, bool $heartbeat, bool $offline = false, ?string $operation = null, ?array $cell=null): array
    {
        if ($cell && ($heartbeat || !$this->timed() || $cell['yard']!==$node)) throw new GameError('INVALID_COMMAND','Недоступная клетка.',422);
        if (!$this->ready()) throw new GameError('PRESENCE_NOT_READY', 'Перемещение пока недоступно.', 503);
        if (!$this->db->getTransaction()) throw new \LogicException('Presence requires a command transaction.');
        $character = (new Locks($this->db))->row('user', ['id' => $user]);
        $place = (new WorldQuery($this->db, new WorldAccessPolicy($user)))->record($node);
        if ($place['status'] !== 'active') throw new GameError('NODE_UNAVAILABLE', 'Войти можно только в действующий объект.', 409);
        $now = time();
        $current = $this->current($user, $now);
        $sameJourney = ($current['journey']['target_node_id'] ?? null) === $node && ($current['journey']['cell'] ?? null)===$cell;
        $here = $cell ? ($current['cell'] ?? null)===$cell : $current['node_id']===$node;
        if ($revision !== $current['revision'] || ($heartbeat && $current['node_id'] !== $node && !$sameJourney)) {
            throw new GameError('PRESENCE_CHANGED', 'Положение персонажа изменилось. Обновите маршрут.', 409, $current);
        }
        $values = ['seen_at' => $offline ? 0 : $now];
        $newDestination = !$heartbeat && !$sameJourney && (!$this->timed() || !$here);
        if (!$revision || $newDestination) {
            $values += ['node_id' => $node, 'revision' => $revision + 1];
            if ($this->timed()) {
                $target = (new WorldWalk($this->db))->destination($node,$cell);
                $from = $current['position'] ?? $target;
                $route = WorldWalk::route($current['position'], $target, $node, $here);
                if ($cell) $route['cell']=$cell;
                if ($route['duration_seconds'] && !$offline && $this->working($user, $now)) {
                    throw new GameError('WORK_IN_PROGRESS', 'Перед выходом завершите работу или поставьте её на паузу.', 409);
                }
                $points = $segments = null;
                if ($newDestination && ($yard = $this->passage($user,$current,$route,$points,$segments)) !== null) {
                    if (!$yard) throw new GameError('WALK_UNEXPLORED','Нет доступного прохода. Проверьте вход и исследование клеток по обе стороны.',409,$offline ? ['yard'=>0] : []);
                    throw new GameError('WALK_UNEXPLORED', 'На прямом пути есть неисследованные клетки уровня 6. Сначала исследуйте проход.', 409, $offline ? ['yard'=>$yard] : []);
                }
                if (isset($this->db->getTableSchema('world_presence')->columns['walk_path_json'])) {
                    // A straight walk has no routing snapshot. Keep a separate address witness:
                    // world coordinates alone cannot tell a private room from the public yard.
                    $witness = $route['duration_seconds'] && $current['node_id']
                        ? ['visual_from'=>$current['node_id'], 'visual_revision'=>$revision+1, 'visual_to'=>$node] : null;
                    $snapshot = $points ? ['revision'=>$revision+1,'target'=>$node,
                        'source'=>$current['cell']['yard'] ?? $current['node_id'] ?? $current['journey']['target_node_id'],'points'=>$points] : $witness;
                    if ($segments) $snapshot['yards']=$segments;
                    if ($cell) $snapshot['cell']=$cell;
                    if ($points && isset($current['cell'])) $snapshot['source_cell']=$current['cell'];
                    if ($current['journey'] && $route['duration_seconds']) {
                        $previous = (new Query())->select(['node_id','revision','walk_path_json'])->from('world_presence')
                            ->where(['user_id'=>$user,'revision'=>$revision])->one($this->db);
                        $snapshot ??= ['visual_revision'=>$revision+1, 'visual_to'=>$node];
                        $snapshot['visual_turn'] = $previous ? PublicWalks::turn($previous) : [];
                    }
                    $values['walk_path_json'] = $snapshot ? json_encode($snapshot,JSON_THROW_ON_ERROR) : null;
                }
                $values += ['walk_world_id' => $target['world_id'], 'walk_from_x_mm' => $from['x_mm'], 'walk_from_y_mm' => $from['y_mm'],
                    'walk_to_x_mm' => $target['x_mm'], 'walk_to_y_mm' => $target['y_mm'], 'walk_started_at' => $now, 'walk_arrives_at' => $now + $route['duration_seconds'],
                    'walk_speed_mm_s' => $route['speed_mm_s']];
            }
        }
        if ($newDestination && isset($values['walk_world_id'])) {
            (new AbsencePeriods($this->db))->depart($user, $values['walk_world_id'], $node, $now, $values['walk_arrives_at']);
        }
        $written = !$revision
            ? $this->db->createCommand()->insert('world_presence', ['user_id' => $user] + $values)->execute()
            : $this->db->createCommand()->update('world_presence', $values, ['user_id' => $user, 'revision' => $revision])->execute();
        // A same-second heartbeat can leave seen_at unchanged. A new revision must always write one row.
        if (isset($values['revision']) && $written !== 1) throw new \RuntimeException('Presence write failed.');
        if ($newDestination && $revision) DryingCargo::rerouted($this->db,$user,$operation);
        if ($newDestination && isset($route)) (new WorldFinds($this->db))->walk($user, $current, $route, $now);
        if (!$heartbeat && !$sameJourney && (!$revision || !$here)) {
            if ($current['journey'] ?? null) {
                // A redirected walk never reached its former destination.
                $this->db->createCommand()->update('game_job', ['status' => 'done', 'finished_at' => $now, 'lease_until' => null], [
                    'type' => self::ARRIVAL_JOB, 'owner_user_id' => $user, 'available_at' => $current['journey']['arrives_at'],
                    'status' => ['pending', 'running'],
                ])->execute();
            }
            if ($operation === null) {
                $operation = bin2hex(random_bytes(16));
                $this->db->createCommand()->insert('game_operation', ['id' => $operation, 'user_id' => $user,
                    'type' => 'world.presence.visit', 'created_at' => $now] + EconomyRuntime::operationContext($this->db, ['node_id' => $node]))->execute();
            }
            $actor = ['id' => $user, 'name' => (string)$character['username']];
            if ($current['node_id'] !== null && $current['node_id'] !== $node) {
                WorldActivity::record($this->db, $operation, $user, $current['node_id'], 'world.character.departed', ['actor' => $actor]);
            }
            $arrival = ['operation' => $operation, 'actor' => $actor, 'node' => $node, 'at' => $values['walk_arrives_at'] ?? $now];
            if ($cell) $arrival['yard_cell']=true;
            if ($arrival['at'] > $now) {
                (new JobQueue($this->db))->enqueue(self::ARRIVAL_JOB, $operation, $arrival, $user, $arrival['at']);
            } else {
                $this->arrive($arrival);
            }
        }
        if (!$newDestination && !$cell && $place['code'] === 'npc-bot-inn') (new PublicInn($this->db))->checkIn($user,$node);
        // An interrupted route must disappear from its former audience as well.
        if ($newDestination) RealtimeWake::afterCommit($this->db, movement: (int)($current['cell']['yard'] ?? $current['node_id'] ?? $current['journey']['target_node_id'] ?? 0));
        // The receipt describes departure at this instant. Only a new revision changes the route.
        return ['current' => isset($values['revision']) ? $this->location($user, $values, $now) : $current];
    }

    /** Reuse the physical L5 object, only if its centre really is bound and accessible. */
    private function approach(int $user, array $current, int $node, int $yard): ?array
    {
        if (!$yard || !$current['node_id'] || $yard === $node || $yard === $current['node_id']) return null;
        $access = new WorldQuery($this->db,new WorldAccessPolicy($user));
        try {
            $map = $access->record($yard);
            $camp = $access->record((int)$map['parent_id']);
        } catch (GameError $error) {
            if ($error->status >= 500) throw $error;
            return null;
        }
        if (($map['plot_kind'] ?? null)!=='campsite') {
            $centre = (new Query())->from('world_map_cell')->where(['parent_id'=>$yard,'x'=>0,'y'=>0])->all($this->db);
            $equipment = (new PlacementProvisioner($this->db))->equipmentCells($yard);
            if (!(new TerritoryCentre($this->db))->binding($map,$camp,$centre,$equipment)) return null;
        }
        $point = (new WorldWalk($this->db))->anchor($yard);
        $route = WorldWalk::route($current['position'],$point,$yard,false);
        if ($this->passage($user,$current,$route,$points)!==null) return null;
        $next = WorldWalk::route($point,(new WorldWalk($this->db))->anchor($node),$node,false);
        $block = $this->passage($user,['node_id'=>$yard,'position'=>$point],$next,$points);
        if ($block === 0 || $block === $yard) return null;
        return ['node_id'=>$yard,'name'=>$map['name'],'duration_seconds'=>$route['duration_seconds'],'distance_mm'=>$route['distance_mm']];
    }

    /** One actual offline leg. Next tick re-evaluates the task, access and inventory from scratch. */
    public function step(int $user, int $node, array $current): array
    {
        try {
            return $this->visit($user,$node,$current['revision'],false,true)['current'];
        } catch (GameError $error) {
            if ($error->reason !== 'WALK_UNEXPLORED') throw $error;
            $via = $this->approach($user,$current,$node,$error->details['yard']);
            if (!$via) throw $error;
            return $this->visit($user,$via['node_id'],$current['revision'],false,true)['current'];
        }
    }

    public function arrive(array $arrival): void
    {
        RealtimeWake::afterCommit($this->db, movement: (int)$arrival['node']);
        if (!empty($arrival['yard_cell'])) return;
        (new PublicInn($this->db))->checkIn((int)$arrival['actor']['id'], (int)$arrival['node']);
        WorldActivity::record($this->db, $arrival['operation'], $arrival['actor']['id'], $arrival['node'],
            'world.character.arrived', ['actor' => $arrival['actor']], $arrival['at']);
    }

    public function working(int $user, int $now): bool
    {
        return (new Query())->from('world_mining_worker')->where(['user_id' => $user])->andWhere(['>', 'last_seen_at', $now - 60])->exists($this->db)
            || (new Query())->from('world_build_work')->where(['user_id' => $user, 'ended_at' => null])->andWhere(['>', 'last_seen_at', $now - 60])->exists($this->db);
    }

    /** A travel hint for an explicit start only. Never redirect an existing journey. */
    private function sameCamp(int $user, int $from, int $to): bool
    {
        if (!$from || !$this->db->getTableSchema('world_node')->getColumn('plot_kind')) return false;
        $visible = \common\modules\world\models\Node::visibleTo($user);
        if ((int)(clone $visible)->andWhere(['id' => [$from, $to]])->count() !== 2) return false;
        $ancestors = (new Query())->select(['c.descendant_id', 'c.ancestor_id'])->from(['c'=>'world_node_closure'])
            ->innerJoin(['n'=>'world_node'], 'n.id=c.ancestor_id')
            ->where(['c.descendant_id'=>[$from,$to], 'n.plot_kind'=>'campsite', 'n.node_type'=>'PLOT', 'n.status'=>'active'])
            ->orderBy('c.distance')->all($this->db);
        $camp = [];
        foreach ($ancestors as $row) $camp[$row['descendant_id']] ??= $row['ancestor_id'];
        return isset($camp[$from], $camp[$to]) && $camp[$from] === $camp[$to];
    }

    public function requireAt(int $user, int $node, bool $starting = false): void
    {
        if (!$this->timed()) return;
        $current = $this->current($user);
        if ($current['node_id'] === $node) return;
        $details = ['node_id' => $node];
        if ($starting && empty($current['journey']) && $this->sameCamp($user, (int)$current['node_id'], $node)
            && !$this->working($user, time())) {
            $details['local_revision'] = $current['revision'];
        }
        throw new GameError('TRAVEL_REQUIRED', 'Для этого действия персонажу нужно дойти до объекта.', 409, $details);
    }
}
