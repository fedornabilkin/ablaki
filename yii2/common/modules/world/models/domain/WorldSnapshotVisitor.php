<?php
namespace common\modules\world\models\domain;

/** Attach the authorised card once, with its visible children and the selected map. */
final readonly class WorldSnapshotVisitor implements WorldVisitor
{
    public function __construct(private ?int $focus, private array $map) {}

    public function visit(WorldComponent $component): array
    {
        $node = $component->record();
        $children = [];
        foreach ($component->children() as $child) $children[] = $child->accept($this);

        if ($node['id'] === $this->focus) {
            $node['map'] += $this->map;
        }
        $node['children_loaded'] = count($children) === $node['child_count'];
        $node['children'] = $children;
        return $node;
    }
}
