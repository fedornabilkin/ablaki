<?php
namespace common\modules\world\modules\economy\models\domain;

/** Select accounts for both the owner's summary and the exact collection plan. */
final class BudgetSourcesVisitor implements BudgetVisitor
{
    public array $accountIds = [];
    public int $depth = 0;

    public function __construct(private readonly int|string $level = 'all') {}

    public function visit(BudgetNode $node, int $depth, ?int $parent): array
    {
        if ($depth && ($this->level === 'all' || $this->level === $depth || ($this->level === 'first_two' && $depth <= 2))) {
            $this->depth = max($this->depth, $depth);
            if ($node->accountId !== null) $this->accountIds[] = $node->accountId;
        }
        $node->visitChildren($this, $depth);
        return [];
    }
}
