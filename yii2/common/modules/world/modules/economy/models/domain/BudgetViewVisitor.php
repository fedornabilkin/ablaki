<?php
namespace common\modules\world\modules\economy\models\domain;

final readonly class BudgetViewVisitor implements BudgetVisitor
{
    public function __construct(private bool $canGrant) {}

    public function visit(BudgetNode $node, int $depth): array
    {
        return [
            'can_receive' => $this->canGrant && $depth > 0 && $node->canReceive,
            'id' => $node->id, 'name' => $node->name, 'budget' => $node->budget->decimal(),
            'available' => $node->available->decimal(), 'children' => $node->visitChildren($this, $depth),
        ];
    }
}
