<?php
namespace common\modules\world\models\domain;

/** Preserve first occurrence order and the distinction between absent and empty storage changes. */
final class WorldChanges
{
    public static function ids(array ...$groups): array
    {
        return array_values(array_unique(array_merge(...$groups)));
    }

    public static function archivedCard(array $card, array $saved): array
    {
        if ($card['id'] !== (int)$saved['id'] || $saved['status'] !== 'archived') {
            throw new \RuntimeException('Archive did not persist the requested object.');
        }
        $card['status'] = 'archived';
        $card['revision'] = (int)$saved['revision'];
        $card['permissions'] = array_fill_keys(array_keys($card['permissions']), false);
        $card['actions'] = [];
        return $card;
    }

    public static function affected(array $nodes, ?array $storages = null): array
    {
        return self::ordered(self::ids($nodes), $storages === null ? null : self::ids($storages));
    }

    /** In v1 a site may also be the income recipient. Keep both positions in that case. */
    public static function ordered(array $nodes, ?array $storages = null): array
    {
        $result = ['changed_node_ids' => $nodes];
        if ($storages !== null) $result['changed_storage_ids'] = $storages;
        return $result;
    }
}
