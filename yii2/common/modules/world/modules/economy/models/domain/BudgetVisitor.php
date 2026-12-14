<?php
namespace common\modules\world\modules\economy\models\domain;

interface BudgetVisitor
{
    public function visit(BudgetNode $node, int $depth, ?int $parent): array;
}
