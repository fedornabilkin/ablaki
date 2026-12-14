<?php
namespace common\modules\world\models\domain;

/** Only pass references already selected for the reader or the event audience. */
final class WorldReference
{
    public static function membership(int $world, ?array $member): array
    {
        return ['world_id' => $world, 'joined' => $member !== null,
            'starter_site_id' => $member ? (int)$member['starter_site_id'] : null,
            'joined_at' => $member ? (int)$member['joined_at'] : null];
    }

    public static function location(?int $node, int $revision): array
    {
        return ['node_id' => $node, 'revision' => $revision];
    }

    public static function namedNode(int $id, string $name): array
    {
        return ['node_id' => $id, 'name' => $name];
    }

    public static function inSettlement(int $node, array $settlement): array
    {
        return ['node_id' => $node, 'settlement_id' => $settlement['id'], 'settlement_name' => $settlement['name']];
    }

    public static function eventNode(int $node, int $world, string $name): array
    {
        return ['node_id' => $node, 'world_id' => $world, 'node_name' => $name];
    }

    public static function eventId(string $source, string $scope): string
    {
        return $source . ':' . $scope;
    }
}
