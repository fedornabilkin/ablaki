<?php
namespace common\modules\world\modules\economy\models\domain;

use common\modules\world\modules\economy\value\Money;

/** Own balance only. A node without children uses exactly the same traversal. */
final class BudgetNode
{
    /** @param list<BudgetNode> $children */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?int $accountId,
        public readonly ?int $accountRevision,
        public readonly Money $budget,
        public readonly Money $available,
        public readonly bool $canReceive,
        public readonly array $children,
    ) {}

    public function accept(BudgetVisitor $visitor, int $depth = 0, ?int $parent = null): array
    {
        return $visitor->visit($this, $depth, $parent);
    }

    public function visitChildren(BudgetVisitor $visitor, int $depth, ?int $parent = null): array
    {
        $children = [];
        foreach ($this->children as $child) {
            $children[] = $child->accept($visitor, $depth + 1, $parent);
        }
        return $children;
    }
}
