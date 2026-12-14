<?php
namespace common\modules\world\models\domain;

/** Uses only the visible page already loaded by WorldQuery. */
final class WorldSnapshot
{
    public static function fromPage(array $page): array
    {
        $navigation = $page['navigation'];
        $focus = $navigation['node']['id'] ?? null;
        $result = ['contract_version' => 1, 'tree_version' => 1, 'server_time' => $page['server_time'],
            'capabilities' => $page['capabilities'], 'focus_id' => $focus, 'world' => null];
        if (!$navigation) return $result;

        // A node may be on the path, among siblings and in focus. Keep its first
        // position and use the explicit focus card for the most specific data.
        $rows = array_column(array_merge(
            $navigation['breadcrumbs'], $navigation['siblings']['items'], $page['map']['items'], [$navigation['node']]
        ), null, 'id');
        $root = $navigation['breadcrumbs'][0]['id'] ?? $focus;
        $result['world'] = WorldComposite::tree($rows, $root)->accept(new WorldSnapshotVisitor($focus, $page['map']));
        return $result;
    }
}
