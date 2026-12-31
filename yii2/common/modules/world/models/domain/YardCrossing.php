<?php
namespace common\modules\world\models\domain;

use yii\db\{Connection,Query};

/** Only physical L6 endpoints identify a yard. Never infer a room or a right from overlapping world coordinates. */
final class YardCrossing
{
    public function __construct(private Connection $db) {}

    /** A blocked segment identifies its own yard, never a new destination. */
    public function barrier(array $current, array $route): ?int
    {
        if (!$current['position'] || !isset($this->db->getTableSchema('world_map_cell')->columns['survey_json'],
            $this->db->getTableSchema('world_node')->columns['plot_kind'])) return null;
        $ends = array_filter([$current['node_id'], $route['node_id']]);
        $rows = (new Query())->from(['e'=>'world_node'])
            ->innerJoin(['yard'=>'world_node'], 'yard.id=e.parent_id')
            ->innerJoin(['camp'=>'world_node'], 'camp.id=yard.parent_id')
            ->where(['e.id'=>$ends, 'camp.node_type'=>'PLOT', 'camp.plot_kind'=>'campsite',
                'yard.map_width'=>5,'yard.map_height'=>5,'yard.map_origin_x'=>-2,'yard.map_origin_y'=>-2])
            ->select(['e.id','e.parent_id','e.position_x','e.position_y'])->indexBy('id')->all($this->db);
        if (!$rows) return null;

        $cells = (new Query())->from('world_map_cell')->select(['parent_id','x','y'])
            ->where(['parent_id'=>array_column($rows,'parent_id'), 'state'=>['open','discovered']])->all($this->db);
        $grids = [];
        foreach ($cells as $cell) {
            if (max(abs((int)$cell['x']),abs((int)$cell['y'])) > 2) continue;
            $id = (int)$cell['parent_id'];
            $grids[$id] ??= SurveyLine::EMPTY;
            $grids[$id][SurveyLine::index((int)$cell['x'], (int)$cell['y'])] = '1';
        }
        // Exit before entry when two different addresses are in separate yards.
        foreach ($ends as $id) {
            if (!isset($rows[$id])) continue;
            $end = $rows[$id];
            $grid = $grids[(int)$end['parent_id']] ?? SurveyLine::EMPTY;
            $sign = (int)$end['id'] === $route['node_id'] ? -1 : 1;
            if (!self::clear($grid, (int)$end['position_x'], (int)$end['position_y'],
                $sign * ($route['position']['x_mm'] - $current['position']['x_mm']),
                $sign * ($route['position']['y_mm'] - $current['position']['y_mm']))) return (int)$end['parent_id'];
        }
        return null;
    }

    /** March from a cell centre to the next grid boundary. Integer cross-products keep exact corner ties. */
    public static function clear(string $grid, int $x, int $y, int $dx, int $dy): bool
    {
        $sx = $dx <=> 0;
        $sy = $dy <=> 0;
        $dx = abs($dx);
        $dy = abs($dy);
        $nextX = $nextY = intdiv(WorldWalk::YARD_STEP_MM, 2);
        while (true) {
            if (!SurveyLine::traversable($grid,$x,$y)) return false;
            if ($nextX >= $dx && $nextY >= $dy) return true;
            $order = ($nextX * $dy) <=> ($nextY * $dx);
            if (!$order && !SurveyLine::traversable($grid,$x+$sx,$y)
                && !SurveyLine::traversable($grid,$x,$y+$sy)) return false;
            if ($order <= 0) { $x += $sx; $nextX += WorldWalk::YARD_STEP_MM; }
            if ($order >= 0) { $y += $sy; $nextY += WorldWalk::YARD_STEP_MM; }
            if (max(abs($x),abs($y)) > 2) return true;
        }
    }
}
