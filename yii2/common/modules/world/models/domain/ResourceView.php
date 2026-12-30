<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\ItemDescription;

use common\modules\world\modules\economy\value\Money;

/** Display fields only. Stock, reservations, spoilage and access are resolved by the caller. */
final class ResourceView
{
    public static function reference(int $id, string $name): array
    {
        return ['id' => $id, 'name' => trim($name)];
    }

    public static function lot(string $name, int $quantity): array
    {
        return ['name' => $name, 'quantity' => $quantity];
    }

    public static function stock(array $item, int $available): array
    {
        return ['name' => $item['name'], 'icon' => $item['icon'], 'quantity' => $available]
            + (array_key_exists('description', $item) ? ['description' => ItemDescription::text($item)] : [])
            + (isset($item['code']) ? ['item_code' => $item['code']] : []);
    }

    public static function storage(int $id, string $name, string $kind): array
    {
        return ['id' => $id, 'name' => $name, 'kind' => $kind];
    }

    public static function price(string $value): string
    {
        return Money::parse($value)->decimal();
    }
}
