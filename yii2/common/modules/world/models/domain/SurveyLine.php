<?php
namespace common\modules\world\models\domain;

/** Row-major 5 × 5. 0 unknown, 1 explored, 2 owned. The direction is from source to target. */
final class SurveyLine
{
    public const EMPTY = '0000000000000000000000000';
    public const KNOWN = '1111111111111111111111111';
    public const OWNED = '2222222222222222222222222';

    public static function index(int $x, int $y): int
    {
        if (max(abs($x), abs($y)) > 2) throw new \OutOfBoundsException('Outside survey grid');
        return 12 + $x + 5 * $y;
    }

    public static function entry(int $dx, int $dy): string
    {
        if (abs($dx) + abs($dy) !== 1) throw new \InvalidArgumentException('A shared side is required');
        $grid = self::EMPTY;
        foreach ([-2, -1, 0] as $i) $grid[self::index($dx * $i, $dy * $i)] = '2';
        return $grid;
    }

    /** Unknown squares never contribute to a crossing, even in an incomplete historical grid. */
    public static function traversable(string $grid, int $x, int $y): bool
    {
        return max(abs($x), abs($y)) <= 2 && in_array($grid[self::index($x, $y)] ?? '0', ['1','2'], true);
    }

    /** Prefer the starting centre, then a completed line. Tie breaks must be stable across quote and execution. */
    public static function approach(array $cells, int $x, int $y): array
    {
        $open = [];
        foreach ($cells as $cell) {
            if ($cell['state'] === 'open') $open[$cell['y']][$cell['x']] = $cell;
        }
        if (abs($x) + abs($y) === 1 && isset($open[0][0])) return ['entry' => self::entry($x, $y)];
        $best = -1;
        $reason = 'Сначала исследуйте и приобретите соседнюю клетку стоянки с общей стороной.';
        foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dx, $dy]) {
            $cell = $open[$y - $dy][$x - $dx] ?? null;
            if (!$cell) continue;
            $grid = $cell['grid'] ?? self::EMPTY;
            $count = 0;
            foreach ([-2, -1, 0, 1, 2] as $i) {
                if (self::traversable($grid, $dx * $i, $dy * $i)) $count++;
            }
            if ($count === 5) return ['entry' => self::entry($dx, $dy)];
            if ($count <= $best) continue;
            $best = $count;
            $axis = $dx ? 'средний ряд' : 'средний столбец';
            $reason = "В клетке ({$cell['x']}, {$cell['y']}) откройте уровень 6. Исследуйте $axis через центр от края до края. Готово $count из 5. Покупать эти клетки не нужно.";
        }
        return ['reason' => $reason];
    }
}
