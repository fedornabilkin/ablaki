<?php
namespace common\modules\world\models\domain;

/** Temporary test import only. Never run on reads or constrain future map sizes. */
final class LegacyFiveGrid
{
    public const BOUNDS = ['map_width'=>5,'map_height'=>5,'map_origin_x'=>-2,'map_origin_y'=>-2];

    /** Translate whole footprints. Tie-break by row and column, independent of SQL row order. */
    private static function candidates(array $map, int $x, int $y): array
    {
        $scale = static fn(int $p, int $origin, int $size) => $size <= 1 ? 0
            : max(-2, min(2, 4 * ($p - $origin) / ($size - 1) - 2));
        $cx = $scale($x, (int)$map['map_origin_x'], (int)$map['map_width']);
        $cy = $scale($y, (int)$map['map_origin_y'], (int)$map['map_height']);
        $rank = [];
        for ($v=-2; $v<=2; $v++) for ($u=-2; $u<=2; $u++) {
            $rank[] = [($u-$cx)**2 + ($v-$cy)**2, $v, $u];
        }
        sort($rank);
        return $rank;
    }

    /** Empty space can move. A purchased cell always follows its object with its receipt. */
    public static function plan(array $map, array $children, array $cells, array $slots): ?array
    {
        if (count($cells)>25 || count($children)+count($slots)>25) return null;
        $used = $points = $moves = $tiles = $occupied = [];
        $collisions = 0;
        // Placement inventory is addressed by slot, not by x/y. Preserve its identity,
        // capacity and index, and move its original map cell with it.
        foreach ($slots as $slot) {
            $i = (int)$slot - 1;
            if ($i<0 || $i>=25 || $i >= $map['map_width']*$map['map_height']) return null;
            $x = $map['map_origin_x'] + $i % $map['map_width'];
            $y = $map['map_origin_y'] + intdiv($i, $map['map_width']);
            $u = $i%5 - 2; $v = intdiv($i, 5)-2;
            if (isset($used["$u:$v"])) return null;
            $points["$x:$y"] = [$u,$v];
            $occupied["$u:$v"] = $used["$u:$v"] = true;
        }
        $pieces = [];
        foreach ($children as $row) {
            $x = (int)$row['position_x']; $y = (int)$row['position_y'];
            $shape = WorldMapGeometry::cells($row['footprint_json'], $x, $y);
            $pieces[] = [-count($shape), (int)$row['id'], $x, $y, $shape, $row['footprint_json']];
        }
        sort($pieces);
        foreach ($pieces as [, $id, $x, $y, $shape, $outline]) {
            $placed = false;
            foreach (self::candidates($map,$x,$y) as $index => [, $v, $u]) {
                $dx = $u-$x; $dy = $v-$y;
                foreach ($shape as $p) {
                    $a = $p['x']+$dx; $b = $p['y']+$dy;
                    if (abs($a)>2 || abs($b)>2 || isset($used["$a:$b"])) continue 2;
                }
                $polygon = null;
                if ($outline) {
                    $vertices = json_decode($outline,true,512,JSON_THROW_ON_ERROR);
                    foreach ($vertices as &$vertex) {
                        $vertex['x'] += $dx; $vertex['y'] += $dy;
                        if ($vertex['x']>3 || $vertex['y']>3) continue 2;
                    }
                    unset($vertex);
                    $polygon = WorldMapGeometry::normalize(json_encode($vertices,JSON_THROW_ON_ERROR),$u,$v);
                }
                foreach ($shape as $p) {
                    $a = $p['x']+$dx; $b = $p['y']+$dy;
                    $points[$p['x'].':'.$p['y']] ??= [$a,$b];
                    $occupied["$a:$b"] = $used["$a:$b"] = true;
                }
                if ($index) $collisions++;
                if ($dx || $dy) $moves[$id] = ['position_x'=>$u,'position_y'=>$v,'footprint_json'=>$polygon];
                $placed = true;
                break;
            }
            if (!$placed) return null;
        }
        usort($cells, static fn($a,$b) => $a['id'] <=> $b['id']);
        foreach ($cells as $cell) {
            $x = (int)$cell['x']; $y = (int)$cell['y'];
            $target = $points["$x:$y"] ?? null;
            if ($target && $cell['state'] !== 'open') return null;
            if (!$target) {
                foreach (self::candidates($map,$x,$y) as [, $v, $u]) {
                    if (isset($used["$u:$v"])) continue;
                    $target = [$u,$v]; $used["$u:$v"] = true; break;
                }
            }
            if (!$target) return null;
            [$u,$v] = $target;
            unset($occupied["$u:$v"]);
            if ($u !== $x || $v !== $y) $tiles[$cell['id']] = ['x'=>$u,'y'=>$v];
        }
        return ['moves'=>$moves,'tiles'=>$tiles,'unmarked'=>array_keys($occupied),'collisions'=>$collisions];
    }
}
