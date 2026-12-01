<?php
namespace common\modules\world\models\domain;

/** Counts physically present characters once for each visible branch. */
final class CharacterCountVisitor implements WorldVisitor
{
    private array $totals = [];

    public function visit(WorldComponent $component): array
    {
        $row = $component->record();
        $id = (int)$row['id'];
        if (!isset($this->totals[$id])) {
            $count = (int)$row['direct_count'];
            foreach ($component->children() as $child) $count += $child->accept($this)['count'];
            $this->totals[$id] = $count;
        }
        return ['count' => $this->totals[$id]];
    }
}
