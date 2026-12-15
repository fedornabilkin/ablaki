<?php
namespace common\modules\world\modules\economy\models\domain;

/** Select accounts for both the owner's summary and the exact collection plan. */
final class BudgetSourcesVisitor implements BudgetVisitor
{
    /** @var array<int, BudgetNode> Own balances keyed by account, including fully reserved budgets. */
    private array $accounts = [];
    public int $depth = 0;

    public function __construct(private readonly int|string $level = 'all') {}

    public function visit(BudgetNode $node, int $depth, ?int $parent): array
    {
        if ($depth && ($this->level === 'all' || $this->level === $depth || ($this->level === 'first_two' && $depth <= 2))) {
            $this->depth = max($this->depth, $depth);
            if ($node->accountId !== null) $this->accounts[$node->accountId] = $node;
        }
        $node->visitChildren($this, $depth);
        return [];
    }

    public function accountIds(): array
    {
        return array_keys($this->accounts);
    }

    /** @return array<int, BudgetNode> Preserve v1 plan hashes and payment order across deployments. */
    public function collectible(): array
    {
        $sources = array_filter($this->accounts, static fn(BudgetNode $node) =>
            !$node->available->isZero() && !$node->available->isNegative());
        ksort($sources, SORT_NUMERIC);
        return $sources;
    }
}
