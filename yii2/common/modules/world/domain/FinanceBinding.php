<?php
namespace common\modules\world\domain;

/** Where a node settles expenses. This says nothing about who can see or spend funds. */
enum FinanceBinding
{
    case Own;
    case Ancestor;
    case None;

    public function hasBudget(): bool { return $this === self::Own; }

    /** The old schema stores building traits outside world_node. Use preloaded values. */
    public static function legacy(string $type, bool $warehouse, bool $portableShelter = false): self
    {
        if ($portableShelter) return self::None;
        return in_array($type, ['ROOM', 'BED'], true) || $warehouse ? self::Ancestor : self::Own;
    }
}
