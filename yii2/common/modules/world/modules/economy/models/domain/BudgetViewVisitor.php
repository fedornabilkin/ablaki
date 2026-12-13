<?php
namespace common\modules\world\modules\economy\models\domain;

/** Serialize the owned branch and project the legacy list of transfer recipients. */
final class BudgetViewVisitor implements BudgetVisitor
{
    public array $targets = [];

    public function visit(BudgetNode $node, int $depth, ?int $parent): array
    {
        if ($depth && $node->canReceive) {
            $this->targets[] = ['id' => $node->id, 'name' => $node->name, 'parent_id' => $parent];
            $parent = $node->id;
        }
        return [
            'id' => $node->id, 'name' => $node->name, 'budget' => $node->budget->decimal(),
            'available' => $node->available->decimal(), 'children' => $node->visitChildren($this, $depth, $parent),
        ];
    }
}
