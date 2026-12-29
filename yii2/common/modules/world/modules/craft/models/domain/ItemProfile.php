<?php
namespace common\modules\world\modules\craft\models\domain;

use yii\db\{Connection, Query};

/** Catalogue traits only. No icon, ownership, durability or command state. */
final readonly class ItemProfile
{
    private function __construct(
        public string $code, public string $kind, public bool $active, public bool $chest,
        public ?string $station, public ?array $exposures, public bool $lodging
    ) {}

    public static function fromRows(array $item, ?array $station = null, ?array $furniture = null): self
    {
        $exposures = $furniture ? json_decode($furniture['exposures_json'], true) : null;
        return new self($item['code'] ?? '', $item['kind'] ?? '', !empty($item['active']),
            ($item['storage_kind'] ?? '') === 'chest', $station ? trim($station['name']) : null,
            $furniture ? (is_array($exposures) ? $exposures : []) : null, !empty($furniture['lodging']));
    }

    /** @return array<int,self> */
    public static function batch(Connection $db, array $items): array
    {
        if (!$items) return [];
        $ids = array_column($items, 'id');
        $furniture = $db->schema->getTableSchema('world_furnishing_rule') ? (new Query())->from('world_furnishing_rule')
            ->where(['item_id'=>$ids])->indexBy('item_id')->all($db) : [];
        $stations = $db->schema->getTableSchema('craft_station') ? (new Query())->from('craft_station')
            ->where(['item_id'=>$ids, 'active'=>1])->indexBy('item_id')->all($db) : [];
        $result = [];
        foreach ($items as $item) {
            $id = (int)$item['id'];
            $result[$id] = self::fromRows($item, $stations[$id] ?? null, $furniture[$id] ?? null);
        }
        return $result;
    }

    public function placeable(): bool
    {
        return $this->active && ($this->chest || $this->station !== null || $this->exposures !== null);
    }
}
