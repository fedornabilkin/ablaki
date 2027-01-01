<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Node, WorldTime};
use common\modules\world\support\{CommandBus, GameError, JobQueue, Locks};
use yii\db\{Connection, Expression, Query};

final class AbsenceSummary
{
    private const PAGE = 30;
    public const JOB = 'world.absence.digest';
    public function __construct(private readonly Connection $db) {}

    public static function enqueue(Connection $db, int $user, int $period): void
    {
        (new JobQueue($db))->enqueue(self::JOB, (string)$period, ['period' => $period], $user);
    }

    public function notify(array $payload, array $job): void
    {
        $user = (int)$job['owner_user_id'];
        $period = $this->periods($user)->andWhere(['id' => $payload['period']])->one($this->db);
        if (!$period) return;
        $facts = $this->facts($period);
        if ($period['read_log'] !== null) {
            $facts->andWhere(['or', ['and', ['lane' => 1], ['>', 'id', (int)$period['read_log']]],
                ['and', ['lane' => 2], ['>', 'id', (int)$period['read_activity']]]]);
        }
        $rows = $facts->select(['section', 'kind', 'n' => new Expression('COUNT(*)')])->groupBy(['section', 'kind'])->all($this->db);
        $work = $supplies = $meals = $garden = $finds = $left = $lost = 0;
        $nearby = [];
        foreach ($rows as $row) {
            $n = (int)$row['n'];
            if ($row['section'] !== 'personal') {
                $label = match ($row['kind']) {
                    'world.construction.finished' => 'Завершённые постройки рядом', 'world.construction.started' => 'Новые стройки рядом',
                    'world.crop.harvested' => 'Сборы урожая рядом', 'world.sale.listed', 'world.market.restocked' => 'Новые товары рядом',
                    'world.market.opened' => 'Открытие рынка', 'world.market.bought', 'world.market.sold' => 'Сделки на рынке',
                    'world.character.arrived', 'world.character.departed' => 'Перемещения рядом',
                    'world.source.completed', 'world.mining.completed' => 'Добыча ресурсов рядом',
                    'world.building.repaired' => 'Завершённые ремонты рядом', 'world.canteen.serving' => 'Открытия столовой',
                    default => 'Другие записи в хронике местности',
                };
                $nearby[$label] = ($nearby[$label] ?? 0) + $n;
            }
            elseif (in_array($row['kind'], ['source_completed', 'build_completed', 'tool_repaired', 'furnishing', 'chest'], true)) $work += $n;
            elseif (in_array($row['kind'], ['eating','buy_meal'], true)) $meals += $n;
            elseif ($row['kind'] === 'gather') $supplies += $n;
            elseif (in_array($row['kind'], ['dig', 'sow', 'water', 'mulch', 'harvest', 'cook', 'make_seeds', 'fetch_harvest'], true)) $garden += $n;
            elseif ($row['kind'] === 'world.item.found') $finds += $n;
            elseif ($row['kind'] === 'world.item.left') $left += $n;
            elseif ($row['kind'] === 'world.item.lost') $lost += $n;
        }
        $parts = [];
        foreach (['Завершённые работы' => $work, 'Собрано ежедневных наборов' => $supplies, 'Огород и готовка' => $garden, 'Приёмы пищи' => $meals,
            'Находки в рюкзаке' => $finds, 'Оставлено на земле из-за нехватки места' => $left,
            'Потери в пути' => $lost] + $nearby as $label => $count) {
            if ($count) $parts[] = "$label — $count";
        }
        if (!$parts) return;
        $op = CharacterAutomation::operation($this->db, $user, null, 'world.absence.summary');
        (new CommandBus($this->db, new WorldFlags($this->db, \Yii::$app->getModule('world'))))
            ->emit($op, $user, 'world.absence.summary', ['body' => implode('. ', $parts) . '.', 'period_id' => (int)$period['id']]);
    }

    private function periods(int $user): Query
    {
        return (new Query())->from('world_absence')->where(['world_id' => EconomyRuntime::world($this->db), 'user_id' => $user]);
    }

    /** Source facts use (last activity, return]. Location uses [arrival, departure). */
    private function facts(array $period): Query
    {
        $user = (int)$period['user_id'];
        $visible = Node::visibleTo($user)->select(['id', 'name', 'parent_id','owner_user_id']);
        $range = static fn(string $time) => ['and', ['>', $time, (int)$period['started_at']], ['<=', $time, (int)$period['ended_at']]];
        $logs = (new Query())->select(['id' => 'l.id', 'lane' => new Expression('1'), 'section' => new Expression("'personal'"),
            'at' => 'l.created_at', 'kind' => 'l.kind', 'place_id' => 'n.id', 'place' => 'n.name', 'area_id' => 'n.id', 'area' => 'n.name', 'source' => new Expression('NULL'), 'facts' => 'l.facts_json'])
            ->from(['l' => 'world_automation_log'])->leftJoin(['n' => $visible], 'n.id=l.node_id')
            ->where(['l.world_id' => $period['world_id'], 'l.user_id' => $user])->andWhere($range('l.created_at'));

        $activity = (new Query())->select(['id' => 'a.id', 'lane' => new Expression('2'), 'section' => new Expression("'personal'"),
            'at' => new Expression('COALESCE(a.occurred_at, a.created_at)'), 'kind' => 'a.event_type',
            'place_id' => 'n.id', 'place' => 'n.name', 'area_id' => 'n.id', 'area' => 'n.name', 'source' => 'a.source_id', 'facts' => 'a.payload_json'])
            ->from(['a' => 'world_activity'])->leftJoin(['n' => $visible], 'n.id=a.node_id')
            ->where(['a.world_id' => $period['world_id'], 'a.user_id' => $user, 'a.scope' => 'personal'])
            ->andWhere($range('COALESCE(a.occurred_at, a.created_at)'));

        $here = '(a.node_id=s.node_id OR a.source_parent=s.node_id)';
        // The first subsequent move records the parent the observer's object had at event time.
        $parent = 'COALESCE((SELECT m.old_parent FROM world_absence_move m WHERE m.node_id=s.node_id
            AND m.moved_at>a.occurred_at ORDER BY m.moved_at, m.id LIMIT 1), stand.parent_id)';
        $near = "$parent IN (a.source_parent, a.source_grandparent)";
        $area = "CASE WHEN $here THEN s.node_id WHEN a.source_parent=$parent THEN a.node_id ELSE a.source_parent END";
        $local = (new Query())->select(['id' => 'a.id', 'lane' => new Expression('2'),
            'section' => new Expression("CASE WHEN $here THEN 'here' ELSE 'nearby' END"),
            'at' => 'a.occurred_at', 'kind' => 'a.event_type', 'place_id' => 'n.id', 'place' => 'n.name',
            'area_id' => 'branch.id', 'area' => 'branch.name', 'source' => 'a.source_id', 'facts' => 'a.payload_json'])
            ->from(['a' => 'world_activity'])->innerJoin(['n' => $visible], 'n.id=a.node_id')
            ->innerJoin(['s' => 'world_absence_stay'], 's.world_id=a.world_id AND s.arrived_at<=a.occurred_at
                AND (s.left_at IS NULL OR a.occurred_at<s.left_at)')
            ->innerJoin(['stand' => $visible], 'stand.id=s.node_id')->innerJoin(['branch' => $visible], "branch.id=$area")
            ->where(['a.world_id' => $period['world_id'], 'a.scope' => 'object', 's.user_id' => $user])
            ->andWhere(['or', ['a.user_id' => null], ['a.user_id' => $user]])->andWhere($range('a.occurred_at'))
            ->andWhere(['or', ['a.diary_user' => null], ['<>', 'a.diary_user', $user]])->andWhere("($here OR $near)");
        // Original activity tables inherit the database collation, newer world tables use unicode_ci.
        if (isset($this->db->getTableSchema('world_activity')->columns['display_mode'])) {
            $local->andWhere(['or',['a.display_mode'=>['ranked','force']],['and','a.node_id=s.node_id',
                ['or',['a.display_mode'=>'local'],['a.display_mode'=>'mute','n.owner_user_id'=>$user,'a.user_id'=>$user]]]]);
            // The private supply receipt and its automation diary describe the same collection.
            $local->andWhere(['not', ['a.event_type'=>'world.supply.gathered', 'a.display_mode'=>'mute']]);
        }
        if ($this->db->driverName === 'mysql') {
            foreach ([[$logs, 'l.kind', 'l.facts_json'], [$activity, 'a.event_type', 'a.payload_json'], [$local, 'a.event_type', 'a.payload_json']] as [$query, $kind, $facts]) {
                $query->addSelect(['kind' => new Expression("CONVERT($kind USING utf8mb4) COLLATE utf8mb4_unicode_ci"),
                    'facts' => new Expression("CONVERT($facts USING utf8mb4) COLLATE utf8mb4_unicode_ci")]);
            }
        }
        return (new Query())->from(['f' => $logs->union($activity, true)->union($local, true)]);
    }

    private function version(Query $facts): array
    {
        $high = [1 => 0, 2 => 0];
        foreach ((clone $facts)->select(['lane', 'last_id' => new Expression('MAX(id)')])->groupBy('lane')->all($this->db) as $row) {
            $high[(int)$row['lane']] = (int)$row['last_id'];
        }
        return array_values($high);
    }

    private function character(int $user, int $world): array
    {
        $state = (new Query())->select(['s.phase', 's.until_at', 'job_id' => 'n.id', 'job' => 'n.name', 'employer' => 'u.username'])
            ->from(['s' => 'world_automation'])->leftJoin(['n' => Node::visibleTo($user)->select(['id', 'name', 'owner_user_id'])], 'n.id=s.job_node')
            ->leftJoin(['u' => 'user'], 'u.id=n.owner_user_id')->where(['s.user_id' => $user, 's.world_id' => $world])->one($this->db);
        return ['server_time' => time(), 'phase' => $state['phase'] ?? 'manual', 'until' => (int)($state['until_at'] ?? 0),
            'doses' => AutomationElixir::count($this->db, $user), 'job_id' => isset($state['job_id']) ? (int)$state['job_id'] : null,
            'job' => $state['job'] ?? null, 'employer' => $state['employer'] ?? null];
    }

    public function page(int $user, ?int $id = null, ?string $cursor = null): array
    {
        if (!$this->db->getTableSchema('world_absence')) return ['period' => null];
        $periods = $this->periods($user);
        $which = clone $periods;
        if ($id !== null) $which->andWhere(['id' => $id]);
        $p = $which->orderBy(['id' => SORT_DESC])->one($this->db);
        if (!$p && $id !== null) throw new GameError('ABSENCE_NOT_FOUND', 'Сводка не найдена.', 404);
        if (!$p) return ['period' => null];
        $facts = $this->facts($p);
        $high = $this->version($facts);
        if ($cursor !== null) {
            if ($id === null || !preg_match('/^(\d{1,15})\.(\d{1,15})\.(\d{1,12})\.([12])\.(\d{1,15})$/D', $cursor, $parts)) {
                throw new GameError('INVALID_CURSOR', 'Некорректная страница сводки.', 422);
            }
            [, $log, $activity, $at, $lane, $last] = array_map('intval', $parts);
            $high = [min($log, $high[0]), min($activity, $high[1])];
        }
        $facts->andWhere(['or', ['and', ['lane' => 1], ['<=', 'id', $high[0]]], ['and', ['lane' => 2], ['<=', 'id', $high[1]]]]);
        $total = (int)(clone $facts)->count('*', $this->db);
        if ($cursor !== null) $facts->andWhere(['or', ['<', 'at', $at], ['and', ['at' => $at], ['<', 'lane', $lane]],
            ['and', ['at' => $at, 'lane' => $lane], ['<', 'id', $last]]]);
        $rows = $facts->orderBy(['at' => SORT_DESC, 'lane' => SORT_DESC, 'id' => SORT_DESC])->limit(self::PAGE + 1)->all($this->db);
        $more = count($rows) > self::PAGE;
        if ($more) array_pop($rows);
        $lastRow = end($rows);
        $clock = WorldTime::settings($this->db, (int)$p['world_id']);
        $items = [];
        $finds = array_filter($rows, static fn($row) => in_array($row['kind'], WorldFinds::EVENTS, true));
        $places = (new WorldFinds($this->db))->visiblePlaces($user, array_column($finds, 'place_id'));
        foreach ($rows as $index => $row) {
            if (isset($finds[$index]) && !isset($places[$row['place_id']])) {
                $row['place_id'] = $row['place'] = $row['area_id'] = $row['area'] = null;
            }
            $data = json_decode($row['facts'] ?? '{}', true, 64, JSON_THROW_ON_ERROR);
            $log = (int)$row['lane'] === 1;
            $node = $row['place_id'] === null ? null : (int)$row['place_id'];
            $item = ['id' => $row['lane'].'.'.$row['id'], 'section' => $row['section'], 'at' => (int)$row['at'],
                'game_at' => WorldTime::gameAt($this->db, (int)$row['at'], (int)$p['world_id'], $clock),
                'area_id' => $row['area_id'] === null ? null : (int)$row['area_id'], 'area' => $row['area'],
                'kind' => $row['kind'], 'node_id' => $node, 'place' => $row['place'],
                'supplement' => $p['read_log'] !== null && (int)$row['id'] > (int)($log ? $p['read_log'] : $p['read_activity'])];
            if ($log) {
                $item += array_intersect_key($data, array_flip(['quantity', 'earned_cr', 'experience', 'reason']));
                if ($row['kind'] === 'no_elixir' && isset($data['home_eta'])) {
                    $arrival = (int)$data['home_eta'];
                    $item['reason'] = 'return_to_lodging';
                    if ($node && $arrival <= $p['ended_at'] && (new Query())->from('world_absence_stay')
                        ->where(['user_id' => $user, 'world_id' => $p['world_id'], 'node_id' => $node, 'arrived_at' => $arrival])->exists($this->db)) {
                        $item['home_arrived_at'] = $arrival;
                    }
                }
                if (isset($data['items'])) {
                    $item['items'] = [];
                    foreach ($data['items'] as $code => $quantity) {
                        $item['items'][] = ['code' => $code] + ResourceView::lot($data['item_names'][$code] ?? $code, (int)$quantity);
                    }
                }
            } else {
                // A personal find survives loss of access. Never replay a hidden place name or link.
                $item['event'] = array_intersect_key($data, array_flip(['type', 'items', 'actor', 'resource', 'labor_budget', 'unit_price', 'meal_code', 'starts_at', 'ends_at']));
                $item['event'] += ['version' => 1, 'server_time' => $item['at'], 'id' => WorldReference::eventId($row['source'], $row['section'] === 'personal' ? 'personal' : 'object'), 'cursor' => (int)$row['id']];
                if ($node !== null) $item['event'] += ['node_id' => $node, 'node_name' => $row['place'], 'world_id' => (int)$p['world_id']];
            }
            $items[] = $item;
        }
        $older = (clone $periods)->andWhere(['<', 'id', $p['id']])->max('id', $this->db);
        $newer = (clone $periods)->andWhere(['>', 'id', $p['id']])->min('id', $this->db);
        return ['period' => ['id' => (int)$p['id'], 'start' => (int)$p['started_at'], 'end' => (int)$p['ended_at'],
            'read' => $p['read_log'] !== null && $p['read_log'] >= $high[0] && $p['read_activity'] >= $high[1]],
            'character' => $this->character($user, (int)$p['world_id']), 'older' => $older ? (int)$older : null, 'newer' => $newer ? (int)$newer : null, 'version' => $high,
            'total' => $total, 'items' => $items, 'next' => $more ? implode('.', [...$high, $lastRow['at'], $lastRow['lane'], $lastRow['id']]) : null];
    }

    /** An older tab may confirm only its own snapshot, even after newer facts arrive. */
    public function acknowledge(int $user, int $id, array $seen): array
    {
        return $this->db->transaction(function () use ($user, $id, $seen) {
            $key = ['id' => $id, 'world_id' => EconomyRuntime::world($this->db), 'user_id' => $user];
            $p = (new Locks($this->db))->row('world_absence', $key);
            if (!$p) throw new GameError('ABSENCE_NOT_FOUND', 'Сводка не найдена.', 404);
            $high = $this->version($this->facts($p));
            $changes = [];
            foreach (['read_log', 'read_activity'] as $i => $column) {
                $changes[$column] = max((int)$p[$column], min($high[$i], $seen[$i]));
            }
            $this->db->createCommand()->update('world_absence', $changes, $key)->execute();
            return ['ok' => true];
        });
    }
}
