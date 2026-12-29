<?php
namespace common\modules\world\models\domain;

/** Fold only visible paths. An ancestor needs a light, never names or counts from below. */
final class AttentionVisitor implements WorldVisitor
{
    private array $seen = [];
    public function __construct(private readonly array $own) {}

    public function visit(WorldComponent $component): array
    {
        $id = (int)$component->record()['id'];
        if (isset($this->seen[$id])) return $this->seen[$id];
        $below = false;
        foreach ($component->children() as $child) {
            $signal = $child->accept($this);
            if ($signal['own'] || $signal['below']) $below = true;
        }
        return $this->seen[$id] = ['id'=>$id, 'own'=>array_keys($this->own[$id] ?? []), 'below'=>$below];
    }

    public function forMap(WorldComponent $root): array
    {
        $rows = [$root->accept($this)];
        foreach ($root->children() as $child) $rows[] = $child->accept($this);
        return array_values(array_filter($rows, static fn(array $row) => $row['own'] || $row['below']));
    }
}
