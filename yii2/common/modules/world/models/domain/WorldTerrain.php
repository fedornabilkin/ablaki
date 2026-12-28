<?php
namespace common\modules\world\models\domain;

/** World coordinates are y-major, (-2,-2)..(2,2). The stored 25 digits are still the v1 wire format. */
final class WorldTerrain
{
    public const SOURCES = ['meadow-plot', 'stone-plot', 'sand-plot', 'water-source', 'forest-plot', 'clay-plot'];

    /** Grow six contiguous habitats from pairs, in a different orientation for each city.
     * Each new cell must touch its own habitat. The shore begins next to water. */
    private static function settlement(int $root, int $id): string
    {
        $salt = hash('sha256', "landscape-v2/$root/$id", true);
        $ring = [0,1,2,3,4,9,14,19,24,23,22,21,20,15,10,5];
        $rotation = ord($salt[0]) % 16;
        $step = (ord($salt[1]) & 1) ? 1 : -1;
        $tiles = str_repeat('-', 25);
        $sizes = array_fill(0, 6, 2);
        foreach ([3,2,5,1,4,0] as $i => $kind) {
            $start = [0,2,5,8,11,14][$i];
            foreach ([$start, $start+1] as $j) $tiles[$ring[($rotation + 16 + $step * $j) % 16]] = (string)$kind;
        }
        // Grow grass and woodland a little faster than the outcrops.
        $weights = [2,4,4,4,2,5];
        while (str_contains($tiles, '-')) {
            $choice = null;
            for ($i = 0; $i < 25; ++$i) {
                if ($tiles[$i] !== '-') continue;
                $adjacent = [];
                foreach ([-5,5,-1,1] as $delta) {
                    $n = $i + $delta;
                    if ($n < 0 || $n > 24 || abs($i % 5 - $n % 5) > 1 || $tiles[$n] === '-') continue;
                    $k = (int)$tiles[$n];
                    $adjacent[$k] = ($adjacent[$k] ?? 0) + 1;
                }
                foreach ($adjacent as $k => $touches) {
                    $score = $sizes[$k] * $weights[$k] - 4 * $touches + (ord($salt[$i+2]) ^ ord($salt[26+$k])) % 6;
                    if (!$choice || $score < $choice[0]) $choice = [$score, $i, $k];
                }
            }
            [, $index, $kind] = $choice;
            $tiles[$index] = (string)$kind;
            ++$sizes[$kind];
        }
        return $tiles;
    }

    private static function index(array $row): int
    {
        $local = static fn($v) => (((int)$v + 2) % 5 + 5) % 5;
        return $local($row['position_y']) * 5 + $local($row['position_x']);
    }

    public static function grid(array $row, ?string $settlement = null): ?string
    {
        $town = $row['node_type'] === 'SETTLEMENT';
        if (!$town && ($row['node_type'] !== 'PLOT' || ($row['plot_kind'] ?? '') !== 'campsite')) return null;
        if (preg_match('/^[0-5]{25}$/D', $row['terrain_v1'] ?? '')) return $row['terrain_v1'];
        if ($town) return self::settlement((int)$row['root_id'], (int)$row['id']);
        $city = preg_match('/^[0-5]{25}$/D', $settlement ?? '') ? $settlement : self::settlement((int)$row['root_id'], (int)$row['parent_id']);
        $i = self::index($row);
        $native = $city[$i];
        $land = str_repeat($native, 25);
        // Only compatible neighbours may extend onto this side. Never mirror the
        // intrusion back into its source. Corners and the central 3x3 stay native.
        $fringe = ['4', '', '1', '25', '', '12'];
        foreach ([-5 => [1,2,3], 5 => [21,22,23], -1 => [5,10,15], 1 => [9,14,19]] as $offset => $cells) {
            $n = $i + $offset;
            if ($n < 0 || $n > 24 || abs($i % 5 - $n % 5) > 1 || !str_contains($fringe[(int)$native], $city[$n])) continue;
            foreach ($cells as $cell) $land[$cell] = $city[$n];
        }
        return $land;
    }

    /** The nearest physical parcel determines every deeper floor, even on a direct link.
     * Use only already visible ancestors. Never query hidden siblings or expose their metadata. */
    public static function focus(array $path): ?string
    {
        $land = null;
        foreach ($path as $row) {
            $grid = self::grid($row, $land);
            if ($grid !== null) $land = $grid;
            elseif ($land !== null) $land = str_repeat($land[self::index($row)], 25);
        }
        return $land;
    }
}
