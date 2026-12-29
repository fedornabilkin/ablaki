<?php
namespace common\modules\world\models\domain;

/** Pure decision, at most one action. No wandering, elixirs or inferred passage. */
final class TerritoryIntent
{
    public static function ready(array $state, array $food, string $schedule, bool $hungry): bool
    {
        return $schedule==='shift' && !$hungry && $food['hp']>=60 && $food['can_eat'] && empty($food['disorder_until'])
            && empty($state['step_id']) && empty($state['job_node']) && empty($state['job_build']);
    }

    private static function points(int $level): iterable
    {
        foreach ([1,2] as $radius) {
            if ($level < $radius) return;
            foreach ([0,1,-1,2,-2] as $y) foreach ([1,0,-1,2,-2] as $x) {
                if (max(abs($x),abs($y))===$radius) yield "$x:$y"=>compact('x','y');
            }
        }
    }

    public static function next(array $cells, array $grids, array $occupied, array $blocked, int $level, bool $built): ?array
    {
        $new = $place = null;
        foreach (self::points($level) as $key=>$point) {
            if (isset($occupied[$key])) continue;
            $grid = $grids[$key] ?? null;
            if (!isset($cells[$key])) {
                if (!isset($blocked[$key])) $new ??= ['action'=>'explore','point'=>$point,'path'=>[]];
                continue;
            }
            if ($cells[$key]==='open') {
                if (!$built && $grid===SurveyLine::OWNED) $place ??= ['action'=>'place','point'=>$point,'path'=>[]];
                continue;
            }
            if ($cells[$key]!=='discovered' || !$grid) continue;
            if (!str_contains($grid,'0')) return ['action'=>'buy','point'=>$point,'path'=>[]];
            foreach (self::points($level) as $p) {
                if ($grid[SurveyLine::index($p['x'],$p['y'])]!=='0') continue;
                foreach (MapExploration::predecessors($p['x'],$p['y']) as $q) {
                    if (!SurveyLine::traversable($grid,$q['x'],$q['y'])) continue 2;
                }
                return ['action'=>'explore','point'=>$p,'path'=>[$point]];
            }
        }
        return $place ?? $new;
    }
}
