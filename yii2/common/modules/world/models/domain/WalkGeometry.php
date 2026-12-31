<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\GameError;

/** Local cell addresses belong to a map. Edges are measured along its parent's cell. */
final class WalkGeometry
{
    public const SIDES = ['N'=>[0,-1], 'E'=>[1,0], 'S'=>[0,1], 'W'=>[-1,0]];

    public static function step(array $map, ?array $parent): int
    {
        return match ($map['node_type']) {
            'WORLD', 'COUNTRY' => 10000000,
            'REGION' => 1000000,
            'SETTLEMENT' => 50000,
            'PLOT' => ($parent['node_type'] ?? '') === 'SETTLEMENT' ? 10000 : 2000,
            'BUILDING' => 2000,
            default => 1000,
        };
    }

    /** Two monotonically increasing partitions of one side. Equal endpoints have zero length. */
    public static function overlaps(int $a, int $b): \Generator
    {
        for ($i=0, $j=0; $i<$a && $j<$b;) {
            $left = max($i*$b, $j*$a);
            $u = ($i+1)*$b;
            $v = ($j+1)*$a;
            $right = min($u,$v);
            if ($right > $left) yield [$i, $j, ($left+$right)/(2*$a*$b)];
            if ($u <= $v) ++$i;
            if ($v <= $u) ++$j;
        }
    }

    public static function edge(array $map, int $dx, int $dy, int $i): array
    {
        $x = $dx ? ($dx > 0 ? $map['map_width']-1 : 0) : $i;
        $y = $dy ? ($dy > 0 ? $map['map_height']-1 : 0) : $i;
        return [$map['map_origin_x']+$x, $map['map_origin_y']+$y];
    }

    /** [parent x, parent y, outward face, local x, local y]. No implicit entrance for a footprint. */
    public static function doors(array $node): array
    {
        $settings = json_decode((string)($node['settings_json'] ?? ''), true);
        if (!is_array($settings) || !array_key_exists('walk_entrances', $settings)) return [];
        $entries = $settings['walk_entrances'];
        $invalid = new GameError('INVALID_ENTRANCE','Проверьте грань контура и клетку входа на той же стороне внутренней карты.',422);
        if (!is_array($entries) || !array_is_list($entries) || count($entries)>32) throw $invalid;
        $shape = [];
        foreach (WorldMapGeometry::cells($node['footprint_json'],(int)$node['position_x'],(int)$node['position_y']) as $p)
            $shape[$p['x']][$p['y']] = true;
        $seen = [];
        foreach ($entries as $entry) {
            if (!is_array($entry) || !array_is_list($entry) || count($entry)!==5) throw $invalid;
            [$x,$y,$side,$u,$v] = $entry;
            if (!is_int($x) || !is_int($y) || !is_int($u) || !is_int($v) || !is_string($side)
                || !isset(self::SIDES[$side],$shape[$x][$y]) || !WorldLayout::contains($node,$u,$v)) throw $invalid;
            [$dx,$dy] = self::SIDES[$side];
            if (isset($shape[$x+$dx][$y+$dy]) || WorldLayout::contains($node,$u+$dx,$v+$dy)
                || isset($seen[implode(':',$entry)])) throw $invalid;
            $seen[implode(':',$entry)] = true;
        }
        return $entries;
    }

    /** Traverse cell centres without rounding fractional slopes. At a corner at least one side must be usable. */
    public static function clear(array $a, array $b, callable $open): bool
    {
        [$x,$y] = $a;
        $dx = abs($b[0]-$x);
        $dy = abs($b[1]-$y);
        $sx = $b[0]<=>$x;
        $sy = $b[1]<=>$y;
        $i = $j = 1;
        while ($open($x,$y)) {
            if ($x===$b[0] && $y===$b[1]) return true;
            $order = ($i*$dy)<=>($j*$dx);
            if (!$order && !$open($x+$sx,$y) && !$open($x,$y+$sy)) return false;
            if ($order<=0) { $x+=$sx; $i+=2; }
            if ($order>=0) { $y+=$sy; $j+=2; }
        }
        return false;
    }
}
