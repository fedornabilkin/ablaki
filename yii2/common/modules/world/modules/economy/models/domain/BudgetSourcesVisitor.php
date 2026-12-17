<?php
namespace common\modules\world\modules\economy\models\domain;

/** Select available accounts at the requested depths in stable payment order. */
final class BudgetSourcesVisitor implements BudgetVisitor
{
    /** @var array<int, BudgetNode> Available balances keyed by account. */
    private array $accounts = [];

    public function __construct(private readonly int|string $level) {}

    public function visit(BudgetNode $node, int $depth): array
    {
        if ($depth && ($this->level === 'all' || $this->level === $depth || ($this->level === 'first_two' && $depth <= 2))) {
            if ($node->accountId !== null && !$node->available->isZero() && !$node->available->isNegative()) {
                $this->accounts[$node->accountId] = $node;
            }
        }
        $node->visitChildren($this, $depth);
        return [];
    }

    /** @return array<int, BudgetNode> Preserve v1 plan hashes and payment order across deployments. */
    public function collectible(): array
    {
        ksort($this->accounts, SORT_NUMERIC);
        return $this->accounts;
    }
}
