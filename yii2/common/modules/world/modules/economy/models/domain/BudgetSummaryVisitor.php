<?php
namespace common\modules\world\modules\economy\models\domain;

use common\modules\world\modules\economy\value\Money;

/** Sum own balances in the same snapshot used for budget_tree. The root is displayed separately. */
final class BudgetSummaryVisitor implements BudgetVisitor
{
    public function visit(BudgetNode $node, int $depth, ?int $parent): array
    {
        $budget = $depth ? $node->budget : Money::parse('0');
        $available = $depth ? $node->available : Money::parse('0');
        $last = $depth;
        foreach ($node->visitChildren($this, $depth) as $child) {
            $budget = $budget->add($child['budget']);
            $available = $available->add($child['available']);
            $last = max($last, $child['last']);
        }
        return compact('budget', 'available', 'last');
    }
}
