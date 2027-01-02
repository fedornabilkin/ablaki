<?php
namespace common\modules\world\models\domain;

/** Shared integer lattice. Adjacent parcels address the same edge, including at negative X/Z. */
final class SpaceTerrain
{
    public const STEP = 5000;
    private const RADIUS = 5;

    public static function height(int $world, int $x, int $z): int
    {
        $value = static fn(int $u, int $v) => (int)hexdec(substr(hash('sha256', "height/1/$world/$u/$v"), 0, 5)) % 1201 - 600;
        $u = (int)floor($x / 25000);
        $v = (int)floor($z / 25000);
        $i = intdiv($x - $u*25000, self::STEP);
        $j = intdiv($z - $v*25000, self::STEP);
        return intdiv(($value($u,$v)*(5-$i)+$value($u+1,$v)*$i)*(5-$j)
            + ($value($u,$v+1)*(5-$i)+$value($u+1,$v+1)*$i)*$j,25);
    }

    public static function chunk(int $world, int $x, int $z): array
    {
        $x -= self::RADIUS*self::STEP;
        $z -= self::RADIUS*self::STEP;
        $heights = [];
        for ($j=0; $j<=2*self::RADIUS; ++$j) {
            for ($i=0; $i<=2*self::RADIUS; ++$i) {
                $heights[] = self::height($world,$x+$i*self::STEP,$z+$j*self::STEP);
            }
        }
        return ['version'=>1, 'source'=>'procedural', 'origin_mm'=>[$x,$z],
            'side'=>2*self::RADIUS+1, 'step_mm'=>self::STEP, 'heights_mm'=>$heights];
    }
}
