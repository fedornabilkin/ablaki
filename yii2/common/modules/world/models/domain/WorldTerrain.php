<?php
namespace common\modules\world\models\domain;

/** The grid is a public geographical property, independent of ownership and exploration.
 * 25 ASCII digits in y-major order from (-2,-2) to (2,2). Never generated on a GET with random state. */
final class WorldTerrain
{
    public const SOURCES = ['meadow-plot', 'stone-plot', 'sand-plot', 'water-source', 'forest-plot', 'clay-plot'];

    private static function shuffled(string $tiles, string $address): string
    {
        $bytes = hash('sha256', 'landscape-v1/' . $address, true);
        for ($i = 24; $i > 0; --$i) {
            $j = ord($bytes[$i]) % ($i + 1);
            [$tiles[$i], $tiles[$j]] = [$tiles[$j], $tiles[$i]];
        }
        return $tiles;
    }

    public static function grid(array $row): ?string
    {
        $town = $row['node_type'] === 'SETTLEMENT';
        if (!$town && ($row['node_type'] !== 'PLOT' || ($row['plot_kind'] ?? '') !== 'campsite')) return null;
        if (preg_match('/^[0-5]{25}$/D', $row['terrain_v1'] ?? '')) return $row['terrain_v1'];
        // A fixed seed also gives old databases and read-only installations the same layout before migration.
        $address = (int)$row['root_id'] . '/' . (int)($town ? $row['id'] : $row['parent_id']);
        $city = self::shuffled('0000001111222233334444455', $address);
        if ($town) return $city;
        $x = (int)$row['position_x']; $y = (int)$row['position_y'];
        $dominant = $city[(($y + 2) % 5 + 5) % 5 * 5 + (($x + 2) % 5 + 5) % 5];
        // Fifteen deposits of the local resource, two of each other kind.
        $tiles = self::shuffled(str_repeat($dominant, 13) . '012345012345', "$address/$x/$y");
        $swap = strpos($tiles, $dominant);
        [$tiles[$swap], $tiles[12]] = [$tiles[12], $tiles[$swap]];
        return $tiles;
    }
}
