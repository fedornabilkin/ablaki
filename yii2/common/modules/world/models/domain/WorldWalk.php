<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\GameError;
use yii\db\Connection;
use yii\db\Query;

/** Cartesian millimetres. Each child map has its origin at the parent's global position. */
final class WorldWalk
{
    public const YARD_STEP_MM = 2000;
    public function __construct(private readonly Connection $db) {}

    public function anchor(int $node): array
    {
        $path = (new Query())->select(['n.id', 'n.node_type', 'n.depth', 'n.position_x', 'n.position_y'])
            ->from(['c' => 'world_node_closure'])->innerJoin(['n' => 'world_node'], 'n.id=c.ancestor_id')
            ->where(['c.descendant_id' => $node])->orderBy('n.depth')->all($this->db);
        if (!$path) throw new GameError('NODE_NOT_FOUND', 'Положение объекта неизвестно.', 404);
        return self::project($path);
    }

    public function destination(int $node, ?array $cell): array
    {
        $at=$this->anchor($node);
        if ($cell) {
            $at['x_mm']+=self::YARD_STEP_MM*$cell['x'];
            $at['y_mm']+=self::YARD_STEP_MM*$cell['y'];
        }
        return $at;
    }

    public static function project(array $path): array
    {
        $x = $y = 0;
        $parent = null;
        $step = 0;
        foreach ($path as $part) {
            $scale = $part['node_type'] === 'COUNTRY' ? 50000000 : $step;
            $x += (int)$part['position_x'] * $scale;
            $y += (int)$part['position_y'] * $scale;
            $step = WalkGeometry::step($part,$parent);
            $parent = $part;
        }
        return ['world_id'=>(int)$path[0]['id'], 'x_mm'=>$x, 'y_mm'=>$y];
    }

    public static function length(array $points): float
    {
        $sum = 0;
        for ($i=1; $i<count($points); ++$i) {
            $sum += hypot($points[$i][0]-$points[$i-1][0],$points[$i][1]-$points[$i-1][1]);
        }
        return $sum;
    }

    /** Snapshot is private to the presence row. An older writer changes revision before replacing the endpoints. */
    public static function snapshot(array $row): ?array
    {
        $snap = json_decode($row['walk_path_json'] ?? '',true);
        return is_array($snap) && ($snap['revision'] ?? null)===(int)$row['revision']
            && ($snap['target'] ?? null)===(int)$row['node_id'] ? $snap : null;
    }

    public static function interpolate(array $points, float $fraction): array
    {
        $remaining = self::length($points)*$fraction;
        foreach ($points as $i=>$b) {
            if (!$i) continue;
            $a = $points[$i-1];
            $length = hypot($b[0]-$a[0],$b[1]-$a[1]);
            if ($length>0 && $remaining <= $length) {
                $k = $remaining/$length;
                return [(int)round($a[0]+($b[0]-$a[0])*$k),(int)round($a[1]+($b[1]-$a[1])*$k)];
            }
            $remaining -= $length;
        }
        return end($points);
    }

    public static function speed(): int
    {
        return max(1, (int)\Yii::$app->getModule('world')->walkingSpeedMmPerSecond);
    }

    /** Preview and commit use the same snapshot and integer number of real seconds. */
    public static function route(?array $from, array $to, int $node, bool $alreadyHere): array
    {
        if ($from && $from['world_id'] !== $to['world_id']) {
            throw new GameError('WORLD_MISMATCH', 'Перейти пешком можно только в пределах одного мира.', 409);
        }
        $speed = self::speed();
        $distance = $from && !$alreadyHere ? hypot($to['x_mm'] - $from['x_mm'], $to['y_mm'] - $from['y_mm']) : 0;
        $seconds = !$from || $alreadyHere ? 0 : max(1, (int)ceil($distance / $speed));
        return ['node_id' => $node, 'position' => $to, 'distance_mm' => (int)round($distance), 'duration_seconds' => $seconds, 'speed_mm_s' => $speed];
    }

    public function location(?array $row, ?int $initial, int $now): array
    {
        $node = $row ? (int)$row['node_id'] : $initial;
        $result = WorldReference::location($node, (int)($row['revision'] ?? 0))
            + ['position' => null, 'journey' => null, 'speed_mm_s' => self::speed()];
        if (!$node) return $result;
        if (!isset($row['walk_world_id'])) {
            $result['position'] = $this->anchor($node);
            return $result;
        }
        $target = ['world_id' => (int)$row['walk_world_id'], 'x_mm' => (int)$row['walk_to_x_mm'], 'y_mm' => (int)$row['walk_to_y_mm']];
        $result['position'] = $target;
        $end = (int)$row['walk_arrives_at'];
        $start = (int)$row['walk_started_at'];
        $snapshot=self::snapshot($row);
        if ($end <= $now || $end <= $start) {
            if (isset($snapshot['cell'])) {
                // A yard is the address of a tile, not proof that the character entered its building.
                $result['node_id']=null;
                $result['cell']=$snapshot['cell'];
            }
            return $result;
        }
        $origin = ['world_id' => $target['world_id'], 'x_mm' => (int)$row['walk_from_x_mm'], 'y_mm' => (int)$row['walk_from_y_mm']];
        $fraction = max(0, min(1, ($now - $start) / ($end - $start)));
        if ($snapshot) {
            [$result['position']['x_mm'],$result['position']['y_mm']] = self::interpolate($snapshot['points'],$fraction);
        } else {
            // Keep the original operation order and rounding for previously accepted walks.
            foreach (['x_mm', 'y_mm'] as $axis) {
                $result['position'][$axis] = (int)round($origin[$axis] + ($target[$axis] - $origin[$axis]) * $fraction);
            }
        }
        $result['node_id'] = null;
        $result['speed_mm_s'] = (int)$row['walk_speed_mm_s'];
        $result['journey'] = ['target_node_id' => $node, 'from' => $origin, 'to' => $target, 'started_at' => $start, 'arrives_at' => $end];
        if (isset($snapshot['cell'])) $result['journey']['cell']=$snapshot['cell'];
        return $result;
    }
}
