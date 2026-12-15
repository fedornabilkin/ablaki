<?php
namespace common\modules\world\models\domain;

/** Public fields shared by the card, navigation and map of an already visible node. */
final class NodeCardView
{
    /** Ordered Yii fields for objects, starter sites and saved command receipts. */
    public const OBJECT_FIELDS = [
        'id', 'parent_id', 'root_id', 'template_id', 'hierarchy_level', 'node_type', 'name',
        'status', 'visibility', 'owner_user_id', 'building_kind', 'position_x', 'position_y', 'revision',
    ];

    public static function identity(array $row, ?string $purchasedBuildingName): array
    {
        $label = ($row['label'] ?? '') ?: $row['name'];
        // Old purchases copied the house name to its only room. Keep the stored name intact.
        if ($row['node_type'] === 'ROOM' && $purchasedBuildingName !== null && $label === $purchasedBuildingName) {
            $label = 'Комната';
        }

        return [
            'id' => (int)$row['id'], 'type' => $row['node_type'],
            'parent_id' => $row['parent_id'] === null ? null : (int)$row['parent_id'],
            'root_id' => (int)$row['root_id'], 'code' => $row['code'], 'name' => $row['name'], 'label' => $label,
        ];
    }

    public static function bounds(array $row): array
    {
        return ['width' => (int)$row['map_width'], 'height' => (int)$row['map_height']]
            + self::point($row['map_origin_x'], $row['map_origin_y']);
    }

    public static function geometry(array $row): array
    {
        return [
            'coordinates' => self::point($row['position_x'], $row['position_y']),
            'footprint' => $row['footprint_json'] === null ? null : json_decode($row['footprint_json'], true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    public static function cell(array $cell): array
    {
        return self::point($cell['x'], $cell['y']) + ['state' => $cell['state']];
    }

    private static function point($x, $y): array
    {
        return ['x' => (int)$x, 'y' => (int)$y];
    }
}
