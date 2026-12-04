<?php
namespace common\modules\world\domain;

/** Solo work in world seconds. Round up after applying the camp dose. */
final class ConstructionTime
{
    public const ELIXIR = 'world-builder-elixir';

    public static function seconds(int $strength, bool $campDose = false): int
    {
        // One point takes 3/5 second. With the dose it takes 9/1000 second (speed ×200/3).
        return $campDose ? max(1, intdiv($strength * 9 + 999, 1000))
            : max(1, intdiv($strength * 3 + 4, 5));
    }

    public static function profileSeconds(array $object): int
    {
        // Runtime estimates include the world clock. Historical profiles may only have seconds.
        return $object['work_seconds'] ?? self::seconds($object['max_condition']);
    }
}
