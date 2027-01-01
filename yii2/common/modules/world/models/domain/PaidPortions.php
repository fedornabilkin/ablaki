<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\value\Money;

/**
 * Read-side allocation over confirmed, physically present food. The caller
 * scopes receipts to one world, owner and accessible store and excludes holds.
 * This calculation never issues food or authorises a transfer.
 *
 * Portions keep their ordinal in the original receipt. This makes cost
 * independent of how many partial withdrawals or handovers have occurred.
 */
final class PaidPortions
{
    private function __construct(
        public readonly int $receipt,
        public readonly int $born,
        public readonly int $expires,
        private readonly int $issued,
        private readonly Money $paid,
        public readonly int $offset,
        public readonly int $quantity
    ) {}

    public static function fromReceipt(
        int $receipt, int $born, int $expires, int $issued, Money $paid, int $offset, int $quantity
    ): self {
        if ($receipt < 1 || $born < 1 || $expires <= $born || $issued < 1 || $issued > 44
            || $offset < 0 || $quantity < 1 || $offset > $issued - $quantity
            || $paid->isNegative() || $paid->ratioFloor(1, $issued)->isZero()) {
            throw new \InvalidArgumentException('Invalid paid food receipt.');
        }
        return new self($receipt, $born, $expires, $issued, $paid, $offset, $quantity);
    }

    public function cost(): Money
    {
        return self::rangeCost($this->paid, $this->issued, $this->offset, $this->quantity);
    }

    public static function rangeCost(Money $paid, int $issued, int $offset, int $quantity): Money
    {
        if ($issued < 1 || $issued > 44 || $quantity < 1 || $offset < 0 || $offset > $issued - $quantity) {
            throw new \InvalidArgumentException('Invalid portion interval.');
        }
        return $paid->ratioFloor($offset + $quantity, $issued)->subtract($paid->ratioFloor($offset, $issued));
    }

    /** @return array{0:self,1:?self} */
    public function split(int $quantity): array
    {
        if ($quantity < 1 || $quantity > $this->quantity) throw new \InvalidArgumentException('Invalid portion quantity.');
        if ($quantity === $this->quantity) return [$this, null];
        return [
            new self($this->receipt, $this->born, $this->expires, $this->issued, $this->paid, $this->offset, $quantity),
            new self($this->receipt, $this->born, $this->expires, $this->issued, $this->paid,
                $this->offset + $quantity, $this->quantity - $quantity),
        ];
    }

    /**
     * @param list<self> $lots Non-overlapping ranges of existing paid receipts.
     * @return array{take:list<self>,keep:list<self>,expired:list<self>,cost:Money,loss:Money,missing:int}
     */
    public static function plan(array $lots, int $time, int $wanted): array
    {
        if ($time < 1 || $wanted < 0 || $wanted > 44) throw new \InvalidArgumentException('Invalid pantry request.');
        usort($lots, static fn(self $a, self $b) =>
            [$a->expires,$a->receipt,$a->offset] <=> [$b->expires,$b->receipt,$b->offset]);
        $seen = $take = $keep = $expired = [];
        $cost = $loss = Money::parse('0');
        $missing = $wanted;
        foreach ($lots as $lot) {
            $prev = $seen[$lot->receipt] ?? null;
            if ($lot->born > $time || ($prev && ($prev->born !== $lot->born || $prev->expires !== $lot->expires
                || $prev->issued !== $lot->issued || $prev->paid->compare($lot->paid) !== 0
                || $prev->offset + $prev->quantity > $lot->offset))) {
                throw new \InvalidArgumentException('Conflicting food ranges or receipt not issued yet.');
            }
            $seen[$lot->receipt] = $lot;
            if ($time >= $lot->expires) {
                $expired[] = $lot;
                $loss = $loss->add($lot->cost());
                continue;
            }
            if ($missing === 0) {
                $keep[] = $lot;
                continue;
            }
            [$part, $rest] = $lot->split(min($lot->quantity, $missing));
            $take[] = $part;
            $cost = $cost->add($part->cost());
            $missing -= $part->quantity;
            if ($rest) $keep[] = $rest;
        }
        return compact('take', 'keep', 'expired', 'cost', 'loss', 'missing');
    }
}
