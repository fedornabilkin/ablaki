<?php
namespace common\modules\world\domain;

/** Compatibility for callers that only need the structural property. */
final class NodeStructure
{
    public static function isLeaf(array $node): bool
    {
        return !NodeProfile::fromRow($node)->canContainNodes;
    }
}
