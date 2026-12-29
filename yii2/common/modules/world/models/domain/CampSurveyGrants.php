<?php
namespace common\modules\world\models\domain;

/** Pure rules for importing a camp cell whose historical approach may be unknown. */
final class CampSurveyGrants
{
    /** Keep the recorded movement vector. For older cells a single open side is unambiguous.
     * Coordinates without a direction (including the initial centre) retain the legacy tie-break. */
    public static function knownApproach(int $x, int $y, array $data, array $rows): ?array
    {
        $sides = [];
        foreach ([[1,0],[-1,0],[0,1],[0,-1]] as [$dx,$dy]) {
            if (($data['entry'] ?? null) === SurveyLine::entry($dx,$dy)) return [$dx,$dy];
            $key = ($x-$dx).':'.($y-$dy);
            if (($rows[$key]['state'] ?? null) === 'open') $sides[] = [$dx,$dy];
        }
        return ($x || $y) && count($sides) === 1 ? $sides[0] : null;
    }

    public static function approach(int $x, int $y, array $data, array $rows): array
    {
        return self::knownApproach($x, $y, $data, $rows) ?? [$x, $y];
    }

    /** An explicit entrance or a single acquired side overrides a conflicting legacy strip.
     * Only fill missing cells on that side. Keep all existing paid and automatic grants. */
    public static function forCell(array $row, array $rows, array $data, string $real, ?array $map = null): array
    {
        $known = self::knownApproach($row['x'], $row['y'], $data, $rows);
        if ($known && (!$map || (WorldLayout::contains($map, 0, 0)
            && WorldLayout::contains($map, -2*$known[0], -2*$known[1])))) {
            return array_keys(str_split(SurveyLine::entry(...$known)), '2', true);
        }
        [$dx, $dy] = $known ?? [$row['x'], $row['y']];
        return $map ? self::strip($dx, $dy, $real, $data['grid'], $map)
            : self::strip($dx, $dy, $data['grid'], $real);
    }

    /** Prefer a complete existing strip. Otherwise approach from the centre, west for the origin. */
    public static function strip(int $x, int $y, string $grid, string $real = SurveyLine::EMPTY, ?array $map = null): array
    {
        $horizontal = [$x < 0 ? -1 : 1, 0];
        $vertical = [0, $y < 0 ? -1 : 1];
        $directions = abs($x) >= abs($y) ? [$horizontal, $vertical] : [$vertical, $horizontal];
        $best = [];
        $rank = -1;
        foreach ([...$directions, [-$horizontal[0], 0], [0, -$vertical[1]]] as [$dx, $dy]) {
            $line = SurveyLine::entry($dx, $dy);
            $indices = array_keys(str_split($line), '2', true);
            // A complete local strip has priority over the other representation, even on a tie.
            $complete = static fn(string $g) => $g[$indices[0]].$g[$indices[1]].$g[$indices[2]] === '222';
            $score = ($complete($grid) ? 2 : 0) + ($complete($real) ? 1 : 0);
            if ($map && WorldLayout::contains($map, 0, 0) && WorldLayout::contains($map, -2*$dx, -2*$dy)) $score += 4;
            if ($score > $rank) {
                $rank = $score;
                $best = $indices;
            }
        }
        return $best;
    }

    /** Preserve metadata, paid positions and previous operations. Missing interiors already mean 25 discoveries. */
    public static function read(?string $json, string $default): array
    {
        $data = $json === null ? [] : json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_array($data['below'] ?? [])) throw new \RuntimeException('Invalid survey record.');
        $data += ['grid' => $default];
        if (!is_string($data['grid']) || !preg_match('/^[012]{25}$/D', $data['grid'])) {
            throw new \RuntimeException('Invalid survey grid.');
        }
        return $data;
    }

    public static function grant(array $data, array $strip): array
    {
        foreach ($strip as $i) {
            $data['grid'][$i] = '2';
            if (isset($data['below'][$i])) {
                $grid = $data['below'][$i]['grid'] ?? null;
                if (!is_string($grid) || !preg_match('/^[012]{25}$/D', $grid)) throw new \RuntimeException('Invalid interior grid.');
                $data['below'][$i]['grid'] = str_replace('0', '1', $grid);
            }
        }
        return $data;
    }
}
