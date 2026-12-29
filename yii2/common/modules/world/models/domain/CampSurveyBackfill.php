<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\Locks;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;
use yii\db\Transaction;

/** Explicit release operation only. No account, payment, rating, event or inventory commands. */
final class CampSurveyBackfill
{
    private const CAMP = ['node_type' => 'PLOT', 'plot_kind' => 'campsite', 'status' => 'active'];

    public function __construct(private Connection $db) {}

    /** One transaction per camp. Preview and a no-op repeat perform no data writes. */
    public function run(bool $apply = false, bool $strict = false): array
    {
        $db = $this->db;
        if (!$db->schema->getTableSchema('world_map_cell', true)->getColumn('survey_json')) {
            throw new \RuntimeException('Install the camp survey schema before backfill.');
        }
        $stats = ['camps' => 0, 'open' => 0, 'discovered' => 0, 'strips' => 0, 'real_maps' => 0,
            'new_level6' => 0, 'level6_verified' => 0, 'level7_verified' => 0, 'level7_owned' => 0, 'parent_updates' => 0, 'real_updates' => 0,
            'other_owner' => 0, 'short_maps' => 0];
        $last = 0;
        $query = (new Query())->select('id')->from('world_node')->where(self::CAMP)->orderBy('id');
        $end = (int)(clone $query)->orderBy([])->max('id', $db);
        while ($ids = (clone $query)->andWhere(['between', 'id', $last + 1, $end])->limit(50)->column($db)) {
            foreach ($ids as $id) {
                $last = (int)$id;
                $nested = (bool)$db->getTransaction();
                $db->transaction(function () use ($id, $db, $apply, $nested, $strict, &$stats) {
                    if ($db->driverName === 'pgsql' && !$nested) {
                        $db->createCommand($apply ? "SET LOCAL lock_timeout='2s'" : 'SET TRANSACTION READ ONLY')->execute();
                    }
                    $this->camp((int)$id, $apply, $stats);
                    if ($strict && ($stats['short_maps'] || $stats['other_owner'])) {
                        throw new \RuntimeException('Unexpected map shape or owner. Camp rolled back.');
                    }
                }, $nested || $db->driverName !== 'pgsql' ? null : Transaction::REPEATABLE_READ);
            }
        }
        return $stats;
    }

    private function cells(int $id): array
    {
        $rows = (new Query())->from('world_map_cell')->where(['parent_id' => $id])->orderBy('id')->all($this->db);
        $cells = [];
        foreach ($rows as $row) {
            if (!in_array($row['state'], ['open', 'discovered'], true)) throw new \RuntimeException('Unknown cell state.');
            $cells[$row['x'].':'.$row['y']] = $row;
        }
        return $cells;
    }

    private function camp(int $id, bool $apply, array &$stats): void
    {
        $db = $this->db;
        $camp = (new Query())->from('world_node')->where(['id' => $id] + self::CAMP)->one($db);
        if (!$camp) return;
        $children = (new Query())->from('world_node')->where(['parent_id' => $id, 'status' => 'active'])->all($db);
        if ($apply) (new Locks($db))->nodes(array_merge([$id], array_column($children, 'id')));
        $maps = [];
        foreach ($children as $child) {
            $key = $child['position_x'].':'.$child['position_y'];
            if (isset($maps[$key])) throw new \RuntimeException('Ambiguous child map.');
            $maps[$key] = $child;
        }
        $stats['camps']++;
        $rows = $this->cells($id);
        $before = $rows;
        $changed = false;
        $strips = [];
        foreach ($rows as $key => $row) {
            $stats[$row['state']]++;
            $child = $maps[$key] ?? null;
            if ($child && (!$camp['owner_user_id'] || $child['owner_user_id'] != $camp['owner_user_id']
                || ($child['plot_kind'] === 'campsite' && $child['node_type'] === 'PLOT'))) {
                // Keep the camp's own entitlement, never inspect or modify a tenant's interior.
                $stats['other_owner']++;
                unset($maps[$key]);
                $child = null;
            }
            $data = CampSurveyGrants::read($row['survey_json'], SurveyLine::EMPTY);
            $real = $child ? $this->cells((int)$child['id']) : [];
            $grid = SurveyLine::EMPTY;
            foreach ($real as $cell) {
                if (max(abs($cell['x']), abs($cell['y'])) <= 2) {
                    $grid[SurveyLine::index($cell['x'], $cell['y'])] = $cell['state'] === 'open' ? '2' : '1';
                }
            }
            [$dx,$dy] = CampSurveyGrants::approach($row['x'], $row['y'], $data, $rows);
            $strip = CampSurveyGrants::strip($dx, $dy, $data['grid'], $grid);
            $realStrip = $child ? CampSurveyGrants::strip($dx, $dy, $grid, $data['grid'], $child) : $strip;
            // Without a saved strip, use the same fitting axis in both maps.
            if ($child && $strip !== $realStrip && array_filter($strip, static fn($i) => $data['grid'][$i] !== '2')) {
                $strip = $realStrip;
            }
            $strips[$key] = [$strip, $realStrip];
            $merged = CampSurveyGrants::grant($data, $strip);
            if ($merged !== $data) {
                $stats['parent_updates']++;
                $rows[$key]['survey_json'] = json_encode($merged, JSON_THROW_ON_ERROR);
                $changed = true;
            }
            if ($child) {
                $stats['real_maps']++;
                if ($this->interior($child, $real, $realStrip, $apply, $stats)) $changed = true;
            } else {
                foreach ($strip as $i) {
                    if ($data['grid'][$i] !== '2') $stats['new_level6']++;
                }
            }
            $stats['strips']++;
        }
        if ($apply && $changed) $this->persist($id, $before, $rows);
        if ($apply || !$changed) $this->verify($camp, $maps, $strips, $stats);
    }

    /** Read the same projection as the atlas, including implicit discoveries and older paid interiors. */
    private function verify(array $camp, array $maps, array $strips, array &$stats): void
    {
        $db = $this->db;
        $project = function (array $node) use ($db) {
            $cells = $this->cells($node['id']);
            $view = CampSurvey::forNode($db, $node)->projection($cells);
            $result = [];
            foreach ($view['maps'] as $map) $result[$map['x'].':'.$map['y']] = $map;
            return $result;
        };
        $root = $project($camp);
        foreach ($strips as $key => [$strip, $realStrip]) {
            foreach ($strip as $i) {
                if ($root[$key]['grid'][$i] !== '2') throw new \RuntimeException('Incomplete camp strip.');
            }
            $child = $maps[$key] ?? null;
            $below = array_column($root[$key]['below'], 'grid', 'index');
            if ($child) {
                $branches = $project($child);
                $rooms = (new Query())->from('world_node')->where(['parent_id' => $child['id'],
                    'owner_user_id' => $child['owner_user_id'], 'status' => 'active'])->all($db);
            }
            foreach ($realStrip as $i) {
                $grid = $below[$i] ?? SurveyLine::KNOWN;
                if ($child) {
                    $x = $i % 5 - 2;
                    $y = intdiv($i, 5) - 2;
                    if (!WorldLayout::contains($child, $x, $y)) continue;
                    $grid = $branches["$x:$y"]['grid'] ?? null;
                    foreach ($rooms as $room) {
                        if ($room['position_x'] != $x || $room['position_y'] != $y) continue;
                        $survey = CampSurvey::forNode($db, $room);
                        $points = $survey->withInheritedCells(array_values($this->cells($room['id'])));
                        $grid = '';
                        foreach ($points as $point) {
                            if (max(abs($point['x']), abs($point['y'])) <= 2) $grid .= $point['state'] === 'open' ? '2' : '1';
                        }
                        if (strlen($grid) !== 25 && ($room['map_width'] != 5 || $room['map_height'] != 5)) {
                            $stats['short_maps']++;
                            continue 2;
                        }
                    }
                }
                if (!is_string($grid) || !preg_match('/^[12]{25}$/D', $grid)) throw new \RuntimeException('Missing interior discoveries.');
                $stats['level6_verified']++;
                $stats['level7_verified'] += strlen($grid);
                $stats['level7_owned'] += substr_count($grid, '2');
            }
        }
    }

    private function interior(array $child, array $cells, array $strip, bool $apply, array &$stats): bool
    {
        $before = $cells;
        $short = false;
        foreach ($strip as $i) {
            $x = $i % 5 - 2;
            $y = intdiv($i, 5) - 2;
            if (!WorldLayout::contains($child, $x, $y)) {
                $short = true;
                continue;
            }
            $key = "$x:$y";
            $old = $cells[$key] ?? null;
            if (!$old || $old['state'] !== 'open') $stats['new_level6']++;
            $cell = $old ?? ['parent_id' => $child['id'], 'x' => $x, 'y' => $y, 'price' => '0.0000',
                'operation_id' => null, 'created_at' => time(), 'updated_at' => time(), 'survey_json' => null];
            $cell['state'] = 'open';
            $data = CampSurveyGrants::read($cell['survey_json'], SurveyLine::KNOWN);
            if (str_contains($data['grid'], '0')) {
                $data['grid'] = str_replace('0', '1', $data['grid']);
                $cell['survey_json'] = json_encode($data, JSON_THROW_ON_ERROR);
            }
            $cells[$key] = $cell;
        }
        if ($short) $stats['short_maps']++;
        $stats['real_updates'] += count(array_diff_key($cells, $before));
        foreach ($before as $key => $old) if ($cells[$key] !== $old) $stats['real_updates']++;
        if ($cells === $before) return false;
        if ($apply) $this->persist((int)$child['id'], $before, $cells);
        return true;
    }

    /** No replacement of whole rows. Require unchanged input and compare all old fields inside the transaction. */
    private function persist(int $id, array $before, array $expected): void
    {
        $db = $this->db;
        foreach ($expected as $key => $row) {
            $old = $before[$key] ?? null;
            if (!$old) {
                $db->createCommand()->insert('world_map_cell', $row)->execute();
            } elseif ($old !== $row) {
                $where = array_intersect_key($old, ['id' => true, 'state' => true, 'survey_json' => true]);
                $delta = [];
                foreach (['state', 'survey_json'] as $field) if ($old[$field] !== $row[$field]) $delta[$field] = $row[$field];
                if ($db->createCommand()->update('world_map_cell', $delta, $where)->execute() !== 1) {
                    throw new \RuntimeException('Camp changed during backfill.');
                }
            }
        }
        $actual = $this->cells($id);
        if (count($actual) !== count($expected)) throw new \RuntimeException('Unexpected cell count.');
        foreach ($expected as $key => $row) {
            if (!isset($actual[$key]) || (isset($before[$key]) ? $actual[$key] !== $row
                : $actual[$key]['state'] !== 'open' || !preg_match('/^0(?:\.0+)?$/D', (string)$actual[$key]['price']) || $actual[$key]['operation_id'] !== null)) {
                throw new \RuntimeException('Unexpected change to a stored cell.');
            }
        }
        $db->createCommand()->update('world_node', ['revision' => new Expression('[[revision]]+1')], ['id' => $id])->execute();
    }
}
