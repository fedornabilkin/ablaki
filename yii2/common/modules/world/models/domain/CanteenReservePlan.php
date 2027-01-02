<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\value\Money;

/**
 * Read-only upper bounds for the district pantry. No spendable account here.
 * The writer must still lock and validate the new receipt, place, path and stock.
 * Liquid funds and unrecovered stock costs are two parts of the same reserve.
 */
final class CanteenReservePlan
{
    private function __construct(
        private readonly int $residents,
        private readonly int $roots,
        private readonly Money $liquid,
        private readonly Money $advance
    ) {}

    public static function snapshot(int $residents, int $roots, Money $liquid, Money $advance): self
    {
        if ($residents < 0 || $roots < 0 || $roots % 2 || $roots > 1000000
            || $liquid->isNegative() || $advance->isNegative()
            || ($roots === 0) !== $advance->isZero()
            || ($roots && $advance->ratioFloor(2, $roots)->isZero())) {
            throw new \InvalidArgumentException('Inconsistent district food stock.');
        }
        // Shrinking population may leave a valid old reserve above today's cap.
        // This stops funding and purchases, but never discards an existing lot.
        return new self($residents,$roots,$liquid,$advance);
    }

    /** Only the net proceeds of a newly settled regular meal can fund the pool.
     * Available is already net of all active holds. Input and carriage are
     * subtracted from sale margin, not charged to the account a second time.
     */
    public function contribution(Money $net, Money $inputs, Money $carriage, Money $available, Money $week): Money
    {
        foreach (func_get_args() as $value) {
            if ($value->isNegative()) throw new \InvalidArgumentException('Invalid canteen amount.');
        }
        $zero=Money::parse('0');
        if (!$this->residents || $net->isZero() || $inputs->isZero()) return $zero;
        $limit=$net->ratioFloor(1,100);
        $floor=Money::parse('64')->multiply($this->residents);
        if ($week->compare($floor)>0) $floor=$week;
        $room=Money::parse('120')->multiply($this->residents)->subtract($this->liquid);
        $margin=$net->subtract($inputs);
        if ($margin->compare($carriage)<=0 || $room->compare($this->advance)<=0) return $zero;
        foreach ([$margin->subtract($carriage),$available->subtract($floor),$room->subtract($this->advance)] as $bound) {
            if ($bound->compare($zero)<=0) return $zero;
            if ($bound->compare($limit)<0) $limit=$bound;
        }
        return $limit;
    }

    /** One dated offer. District stock includes the offer and excludes any
     * earlier holds, inaccessible goods and the reserve itself. */
    public function purchase(int $district, int $offered, int $place, Money $unit): int
    {
        if ($this->residents<1 || $unit->isZero() || $unit->isNegative() || $offered<1 || $district<$offered
            || $place<1 || $this->liquid->isZero()) return 0;
        $max=min(24*$this->residents-$this->roots,1000000-$this->roots,
            $district-2*$this->residents,$offered,$place);
        if ($max<2) return 0;
        // Search pairs without floating point or multiplying an untrusted price.
        $low=0;
        $high=intdiv($max,2);
        while ($low<$high) {
            $pairs=intdiv($low+$high+1,2);
            if ($this->liquid->ratioFloor(1,2*$pairs)->compare($unit)>=0) $low=$pairs;
            else $high=$pairs-1;
        }
        return 2*$low;
    }

    /** Exact residual cost returns to this pool. The last pair clears rounding. */
    public function serving(): ?Money
    {
        return $this->roots ? $this->advance->ratioFloor(2,$this->roots) : null;
    }
}
