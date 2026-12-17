<?php

use common\modules\world\models\domain\{WorldComponent, WorldComposite, WorldVisitor};

/** Walk the received links, without rebuilding a different tree by parent_id. */
final class FixtureNavigationVisitor implements WorldVisitor
{
    public static function rows(array|object $node): array
    {
        return self::branch($node)->accept(new self());
    }

    public static function branch(array|object $node): WorldComposite
    {
        $record = (array)$node;
        $children = $record['children'];
        unset($record['children']);
        return new WorldComposite($record, array_map(self::branch(...), $children));
    }

    public function visit(WorldComponent $component): array
    {
        $record = $component->record();
        $record['childIds'] = array_map(static fn(WorldComponent $child) => $child->record()['id'], $component->children());
        $result = [$record['id'] => (object)$record];
        foreach ($component->children() as $child) {
            $branch = $child->accept($this);
            if ((array_key_exists('parent_id', $child->record()) && $child->record()['parent_id'] !== $record['id']) || array_intersect_key($branch, $result)) {
                throw new RuntimeException('Navigation contains a duplicate ID or a broken edge');
            }
            $result += $branch;
        }
        return $result;
    }
}
