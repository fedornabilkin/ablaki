<?php
namespace common\modules\world\models\domain;

/** An optional alternative to the second watering, fixed at sowing. No new crop or tariff. */
final class CultivationMulch
{
    public const MATERIAL = 'classic-fibre';

    public static function cost(): ?int
    {
        $cost = getenv('WORLD_GARDEN_MULCH_FIBRE');
        return is_string($cost) && preg_match('/^[1-9][0-9]?$/D', $cost) ? (int)$cost : null;
    }

    public static function available(array $cycle, array $clock, int $user): ?int
    {
        $cost = self::cost();
        if (!$cost || (int)$cycle['owner_user_id'] !== $user || $clock['water_missed']
            || $clock['watering_step'] !== 2 || $clock['watering_total'] !== 2
            || !in_array($clock['state'], ['growing', 'needs_water'], true)) return null;
        $schedule = CultivationSchedule::accepted($cycle);
        return ($schedule['mulch_fibre'] ?? null) === $cost ? $cost : null;
    }
}
