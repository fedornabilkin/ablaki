<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\GameError;
use yii\db\Connection;
use yii\db\Query;

/** Cartesian millimetres. Each child map has its origin at the parent's global position. */
final class WorldWalk
{
    private const CELL_METRES = [1 => 10000, 2 => 1000, 3 => 50, 4 => 10, 5 => 2];
    public const YARD_STEP_MM = 1000 * self::CELL_METRES[5];
    public function __construct(private readonly Connection $db) {}

    public function anchor(int $node): array
    {
        $path = (new Query())->select(['n.id', 'n.node_type', 'n.depth', 'n.position_x', 'n.position_y'])
            ->from(['c' => 'world_node_closure'])->innerJoin(['n' => 'world_node'], 'n.id=c.ancestor_id')
            ->where(['c.descendant_id' => $node])->orderBy('n.depth')->all($this->db);
        if (!$path) throw new GameError('NODE_NOT_FOUND', 'Положение объекта неизвестно.', 404);
        $country = false;
        $x = 0;
        $y = 0;
        foreach ($path as $part) {
            $depth = (int)$part['depth'];
            if ($depth === 0) continue;
            // Countries span five region cells. Preserve the physical scale of every lower tier.
            if ($part['node_type'] === 'COUNTRY') {
                $country = true;
                $scale = 5 * self::CELL_METRES[1];
            } else {
                $scale = self::CELL_METRES[$depth - (int)$country] ?? 1;
            }
            $x += (int)$part['position_x'] * $scale;
            $y += (int)$part['position_y'] * $scale;
        }
        return ['world_id' => (int)$path[0]['id'], 'x_mm' => $x * 1000, 'y_mm' => $y * 1000];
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
        if ($end <= $now || $end <= $start) return $result;
        $origin = ['world_id' => $target['world_id'], 'x_mm' => (int)$row['walk_from_x_mm'], 'y_mm' => (int)$row['walk_from_y_mm']];
        $fraction = max(0, min(1, ($now - $start) / ($end - $start)));
        foreach (['x_mm', 'y_mm'] as $axis) {
            $result['position'][$axis] = (int)round($origin[$axis] + ($target[$axis] - $origin[$axis]) * $fraction);
        }
        $result['node_id'] = null;
        $result['speed_mm_s'] = (int)$row['walk_speed_mm_s'];
        $result['journey'] = ['target_node_id' => $node, 'from' => $origin, 'to' => $target, 'started_at' => $start, 'arrives_at' => $end];
        return $result;
    }
}
