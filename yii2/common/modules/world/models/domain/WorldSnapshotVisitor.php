<?php
namespace common\modules\world\models\domain;

/** Version 1 of the home and navigation tree, projected from authorised node cards. */
final readonly class WorldSnapshotVisitor implements WorldVisitor
{
    public function __construct(private int $focus, private array $map) {}

    public function visit(WorldComponent $component): array
    {
        $node = $component->record();
        $details = (array)$node['details'];
        $children = [];
        foreach ($component->children() as $child) $children[] = $child->accept($this);

        $selected = $node['id'] === $this->focus;
        $map = $node['map'];
        if ($selected) {
            foreach (['cells', 'equipment_cells', 'can_expand', 'exploration', 'pricing'] as $key) {
                if (array_key_exists($key, $this->map)) $map[$key] = $this->map[$key];
            }
        }

        return [
            'id' => $node['id'], 'parent_id' => $node['parent_id'], 'root_id' => $node['root_id'], 'type' => $node['type'],
            'code' => $node['code'], 'name' => $node['name'], 'label' => $node['label'], 'children' => $children,
            // A partial ancestor branch must never be mistaken for the complete world.
            'children_loaded' => $selected || count($children) === $node['child_count'],
            'child_count' => $node['child_count'], 'descendant_count' => $node['descendant_count'],
            'population_total' => $node['population_total'], 'extensions' => $node['extensions'] ?? [],
            'geo' => ['coordinates' => $node['coordinates'], 'footprint' => $node['footprint']],
            'state' => [
                'status' => $node['status'], 'visibility' => $node['visibility'], 'revision' => $node['revision'],
                'presence_count' => $node['presence_count'] ?? 0, 'is_here' => $node['is_here'] ?? false,
                'portable' => $node['portable'], 'can_contain_nodes' => $node['can_contain_nodes'] ?? true,
                'treasury_enabled' => $node['treasury_enabled'] ?? true, 'details' => $node['details'],
                'permissions' => $node['permissions'], 'actions' => $node['actions'],
            ],
            'construction' => [
                'condition' => $details['condition'] ?? null, 'max_condition' => $details['max_condition'] ?? null,
                'repair_active' => $details['repair_active'] ?? false,
            ],
            'owner' => $node['owner'] ?? [
                'id' => null, 'owned_by_me' => $node['owned_by_me'], 'has_finances' => $node['has_finances'],
            ],
            'map' => $map,
        ];
    }
}
