<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\GameError;
use yii\db\Connection;
use yii\db\Query;

/**
 * An empty plot has no node ID. Its survey belongs to the actual parent's map cell
 * until a real object receives its own map. Never create objects for exploration.
 */
final class CampSurvey
{
    private function __construct(private Connection $db, private array $node, public readonly int $level) {}

    public static function forNode(Connection $db, array $node): ?self
    {
        if (!isset($db->schema->getTableSchema('world_map_cell')->columns['survey_json'],
            $db->schema->getTableSchema('world_node')->columns['plot_kind'])) return null;
        $cursor = $node;
        for ($level = 5; $level <= 7 && $cursor; ++$level) {
            if ($cursor['node_type'] === 'PLOT' && ($cursor['plot_kind'] ?? null) === 'campsite') {
                return new self($db, $node, $level);
            }
            if ($level === 7 || !$cursor['parent_id']) break;
            $cursor = (new Query())->select(['id', 'parent_id', 'node_type', 'plot_kind'])->from('world_node')
                ->where(['id' => $cursor['parent_id']])->one($db);
        }
        return null;
    }

    /** Older interiors can have just a centre cell. Reads must not insert rows or overwrite purchases. */
    public function inheritedInterior(): bool
    {
        if ($this->level !== 7) return false;
        return (new Query())->from('world_map_cell')->where([
            'parent_id' => $this->node['parent_id'], 'state' => 'open',
            'x' => $this->node['position_x'], 'y' => $this->node['position_y'],
        ])->exists($this->db);
    }

    public function withInheritedCells(array $cells): array
    {
        if ($this->level !== 7 || ($this->node['node_type'] === 'BED' && empty($this->node['unlocked']))) return $cells;
        foreach ($cells as $i => $cell) {
            if ($cell['state'] === 'discovered') $cells[$i]['state'] = 'open';
        }
        if (!$this->inheritedInterior()) return $cells;
        $present = [];
        foreach ($cells as $cell) $present[$cell['y']][$cell['x']] = true;
        for ($y = -2; $y <= 2; ++$y) {
            for ($x = -2; $x <= 2; ++$x) {
                if (!isset($present[$y][$x]) && WorldLayout::contains($this->node, $x, $y)) {
                    $cells[] = ['x' => $x, 'y' => $y, 'state' => 'open'];
                }
            }
        }
        return $cells;
    }

    private static function data(array $cell, int $level): array
    {
        $json = $cell['survey_json'] ?? null;
        $data = $json ? json_decode($json, true, 16, JSON_THROW_ON_ERROR) : [];
        // L7 is included in ownership of its L6 parent. Preserve all historic receipts.
        $data += ['grid' => SurveyLine::EMPTY];
        if ($level === 6 && $cell['state'] === 'open') $data['grid'] = SurveyLine::OWNED;
        if ($level === 5) foreach ($data['below'] ?? [] as $index => $child) {
            if ($data['grid'][$index] === '2') $data['below'][$index]['grid'] = SurveyLine::OWNED;
        }
        return $data;
    }

    /** A completed building's real map supersedes its original entry strip. */
    private function sources(array $rows): array
    {
        $children = (new Query())->from('world_node')->select(['id', 'owner_user_id', 'position_x', 'position_y', 'status'])
            ->where(['parent_id' => $this->node['id']])->andWhere(['<>', 'status', 'archived'])->all($this->db);
        $occupied = $grids = [];
        foreach ($children as $child) {
            $key = $child['position_x'].':'.$child['position_y'];
            $occupied[$key] = $child['id'];
            if ($child['status'] === 'active' && $child['owner_user_id'] == $this->node['owner_user_id']) {
                $grids[$child['id']] = SurveyLine::EMPTY;
            }
        }
        if ($grids) {
            $points = (new Query())->select(['parent_id', 'x', 'y'])->from('world_map_cell')
                ->where(['parent_id' => array_keys($grids), 'state' => ['discovered', 'open']])
                ->andWhere(['between', 'x', -2, 2])->andWhere(['between', 'y', -2, 2])->all($this->db);
            foreach ($points as $p) $grids[$p['parent_id']][SurveyLine::index($p['x'], $p['y'])] = '1';
        }
        foreach ($rows as &$row) {
            $id = $occupied[$row['x'].':'.$row['y']] ?? null;
            $row['grid'] = $id ? ($grids[$id] ?? SurveyLine::EMPTY) : self::data($row, 5)['grid'];
        }
        return $rows;
    }

    public function entry(array $point): string
    {
        $cells = (new Query())->from('world_map_cell')->where(['parent_id' => $this->node['id'], 'state' => 'open'])
            ->andWhere(['between', 'x', $point['x']-1, $point['x']+1])->andWhere(['between', 'y', $point['y']-1, $point['y']+1])->all($this->db);
        $route = SurveyLine::approach($this->sources($cells), $point['x'], $point['y']);
        if (isset($route['reason'])) throw new GameError('MAP_SURVEY_REQUIRED', $route['reason'], 422);
        return $route['entry'];
    }

    /** Called only for an owner with exploration rights. No operation IDs or financial data in the DTO. */
    public function projection(array $cells, ?array $pricing = null): array
    {
        $maps = $blocked = [];
        if ($this->level < 7) foreach ($cells as $cell) {
            if ($this->level === 6 && $cell['state'] !== 'open') continue;
            $data = self::data($cell, $this->level);
            $below = [];
            if ($this->level === 5) foreach (str_split($data['grid']) as $index => $state) {
                if ($state === '2') $below[] = ['index' => $index, 'grid' => SurveyLine::OWNED];
            }
            $offer = $pricing && $this->level === 5 && max(abs($cell['x']),abs($cell['y'])) <= 2
                ? ['offer' => TerritoryPrice::offer($cell,$pricing)] : [];
            $maps[] = ['x' => (int)$cell['x'], 'y' => (int)$cell['y'], 'grid' => $data['grid'], 'below' => $below] + $offer;
        }
        if ($this->level === 5) {
            $sources = $this->sources($cells);
            $seen = [];
            foreach ($cells as $cell) $seen[$cell['y']][$cell['x']] = true;
            for ($y=-2; $y<=2; ++$y) for ($x=-2; $x<=2; ++$x) {
                if (isset($seen[$y][$x]) || !WorldLayout::contains($this->node, $x, $y)) continue;
                $route = SurveyLine::approach($sources, $x, $y);
                if (isset($route['reason'])) $blocked[] = compact('x', 'y') + $route;
            }
        }
        return ['level' => $this->level, 'maps' => $maps, 'blocked' => $blocked] +
            ($this->includedYard() ? ['included'=>true] : []);
    }

    /** A physical yard must belong to the same player and have a purchased camp cell. */
    public function includedYard(): bool
    {
        $n = $this->node;
        return $this->level === 6 && !empty($n['owner_user_id']) && (new Query())->from(['c'=>'world_map_cell'])
            ->innerJoin(['p'=>'world_node'],'c.parent_id=p.id')
            ->where(['p.id'=>$n['parent_id'],'p.status'=>'active','p.owner_user_id'=>$n['owner_user_id'],
                'c.x'=>$n['position_x'],'c.y'=>$n['position_y'],'c.state'=>'open'])->exists($this->db);
    }

    public function prices(array $input, array $pricing): array
    {
        $points = $input['cells'];
        $parent = $input['path'][0] ?? null;
        if ($this->level === 6) {
            if (!$this->includedYard()) throw new GameError('MAP_PARENT_REQUIRED','Не подтверждено владение родительским участком.',422);
            return TerritoryPrice::pricing($points,[],null,true);
        }
        $offers = [];
        foreach ($parent ? [$parent] : $points as $p) {
            if (max(abs($p['x']),abs($p['y'])) > 2) throw new GameError('OUTSIDE_MAP','Нужна стандартная карта стоянки.',422);
            $cell = (new Query())->from('world_map_cell')->where(['parent_id'=>$this->node['id']]+$p)->one($this->db);
            if (!$cell) throw new GameError('MAP_CELL_CHANGED','Карта изменилась.');
            $offers[$p['x'].':'.$p['y']] = TerritoryPrice::offer($cell,$pricing);
        }
        return TerritoryPrice::pricing($points,$offers,$parent,false);
    }

    public function complete(array $point): array
    {
        $row = (new Query())->from('world_map_cell')->where(['parent_id'=>$this->node['id']]+$point)->one($this->db);
        $data = CampSurveyGrants::read($row['survey_json'],SurveyLine::EMPTY);
        if (str_contains($data['grid'],'0')) throw new GameError('MAP_CELL_CHANGED','Не все клетки участка исследованы.');
        $data['grid'] = SurveyLine::OWNED;
        return [['survey_json'=>json_encode($data,JSON_THROW_ON_ERROR)],['survey_json'=>$row['survey_json']]];
    }

    private function branch(array $path): array
    {
        if (count($path) + $this->level > 7) throw new GameError('INVALID_MAP_CELL', 'Достигнут последний уровень карты.', 422);
        $id = (int)$this->node['id'];
        $first = $path[0];
        (new WorldTree($this->db))->assertFreePosition($id, $first['x'], $first['y'], null, false);
        $cell = (new Query())->from('world_map_cell')->where(['parent_id' => $id] + $first)->one($this->db);
        if (!$cell || ($this->level === 6 && $cell['state'] !== 'open')) {
            throw new GameError('MAP_PARENT_REQUIRED', 'Сначала откройте родительскую клетку.', 422);
        }
        $root = self::data($cell, $this->level);
        $index = null;
        if (isset($path[1])) {
            $index = SurveyLine::index($path[1]['x'], $path[1]['y']);
            if ($root['grid'][$index] !== '2') throw new GameError('MAP_PARENT_REQUIRED', 'Сначала приобретите клетку шестого уровня.', 422);
        }
        $child = $index === null ? $root : ($root['below'][$index] ?? ['grid' => SurveyLine::OWNED]);
        return [$cell, $root, $index, $child];
    }

    public function validate(array $path, array $points, string $action): void
    {
        [,,, $data] = $this->branch($path);
        foreach ($points as $point) {
            $state = $data['grid'][SurveyLine::index($point['x'], $point['y'])];
            if ($action === 'buy' && $state !== '1') throw new GameError('MAP_CELL_NOT_DISCOVERED', 'Выберите исследованную, ещё не купленную клетку.', 422);
            if ($action === 'explore') {
                if ($state !== '0') throw new GameError('MAP_CELL_EXPLORED', 'Ячейка уже исследована.', 422);
                self::requireKnown($point, fn ($p) => $data['grid'][SurveyLine::index($p['x'], $p['y'])] !== '0');
            }
        }
    }

    public static function requireKnown(array $point, callable $known): void
    {
        foreach (MapExploration::predecessors($point['x'], $point['y']) as $p) {
            if (!$known($p)) throw new GameError('MAP_PREDECESSOR_REQUIRED',
                "Сначала исследуйте клетку ({$p['x']}, {$p['y']}) со стороны центра. Покупать её не нужно.", 422);
        }
    }

    public function save(array $input, array $terms, string $operation): void
    {
        [$cell, $root, $index, $data] = $this->branch($input['path']);
        foreach ($input['cells'] as $i => $point) {
            $k = SurveyLine::index($point['x'], $point['y']);
            $buy = $terms['action'] === 'buy';
            $data['grid'][$k] = $buy ? '2' : '1';
            if ($buy) $data['settled'][$k] = true;
            $data['transactions'][$k] = ['operation_id' => $operation, 'price' => $buy ? $terms['pricing']['unit_prices'][$i]['price'] : '0.0000'];
        }
        if ($index === null) $root = $data;
        else $root['below'][$index] = $data;
        $promote = $this->level === 5 && $buy && $root['grid'] === SurveyLine::OWNED && $cell['state'] === 'discovered';
        $updated = $this->db->createCommand()->update('world_map_cell',
            ($promote ? ['state'=>'open'] : []) + ['survey_json' => json_encode($root, JSON_THROW_ON_ERROR), 'updated_at' => time()],
            ['id' => $cell['id'], 'state'=>$cell['state'], 'survey_json' => $cell['survey_json']])->execute();
        if ($updated !== 1) throw new GameError('MAP_CELL_CHANGED', 'Карта изменилась. Обновите её и повторите выбор.');
    }

    /** Materialise only when provisioning a new, empty map in the build transaction. */
    public function provision(): bool
    {
        $node = $this->node;
        if ($this->level === 5 || ($node['node_type'] === 'BED' && empty($node['unlocked']))) return false;
        if (empty($node['owner_user_id']) || !(new Query())->from('world_node')->where([
            'id'=>$node['parent_id'], 'owner_user_id'=>$node['owner_user_id'],
        ])->exists($this->db)) return false;
        $cell = (new Query())->from('world_map_cell')->where(['parent_id' => $node['parent_id'],
            'x' => $node['position_x'], 'y' => $node['position_y'], 'state' => 'open'])->one($this->db);
        if (!$cell) return false;
        $data = self::data($cell, $this->level-1);
        if ($this->level === 6) {
            // An old/partially populated parent can be missing its entry. Preserve paid and
            // explored positions, and materialise exactly the selected side in local axes.
            $rows = [];
            foreach ((new Query())->select(['x','y','state'])->from('world_map_cell')
                ->where(['parent_id'=>$node['parent_id'], 'state'=>'open'])->all($this->db) as $p) {
                $rows[$p['x'].':'.$p['y']] = $p;
            }
            $strip = CampSurveyGrants::forCell($cell, $rows, $data, SurveyLine::EMPTY, $node);
            $data = CampSurveyGrants::grant($data,$strip);
        }
        if ($data['grid'] === SurveyLine::EMPTY) return false;
        $now = time();
        $inserted = false;
        for ($i=0; $i<25; ++$i) {
            $x = $i%5-2; $y = intdiv($i, 5)-2;
            if ($data['grid'][$i] === '0' || !WorldLayout::contains($node, $x, $y)) continue;
            $inserted = true;
            $this->db->createCommand()->insert('world_map_cell', ['parent_id' => $node['id'], 'x' => $x, 'y' => $y,
                'state' => $data['grid'][$i] === '2' ? 'open' : 'discovered',
                'survey_json' => isset($data['below'][$i]) ? json_encode($data['below'][$i], JSON_THROW_ON_ERROR) : null,
                'created_at' => $now, 'updated_at' => $now] + ($data['transactions'][$i] ?? []))->execute();
        }
        return $inserted;
    }
}
