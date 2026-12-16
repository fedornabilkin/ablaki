<?php
namespace common\modules\world\models\domain;

/** Preserve first occurrence order and the distinction between absent and empty storage changes. */
final class WorldChanges
{
    public static function ids(array ...$groups): array
    {
        return array_values(array_unique(array_merge(...$groups)));
    }

    public static function affected(array $nodes, ?array $storages = null): array
    {
        $result = ['changed_node_ids' => self::ids($nodes)];
        if ($storages !== null) $result['changed_storage_ids'] = self::ids($storages);
        return $result;
    }
}
