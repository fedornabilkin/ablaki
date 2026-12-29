<?php
namespace common\modules\world\modules\craft\models\domain;

use common\modules\world\domain\ConstructionTime;
use common\modules\world\models\domain\{AutomationElixir, ExplorationCatalog};
use yii\db\{Connection, Query};

/** Catalogue traits only. No icon, ownership, durability or command state. */
final readonly class ItemProfile
{
    private function __construct(
        public string $code, public string $kind, public bool $active, public bool $chest,
        public ?string $station, public ?array $exposures, public bool $lodging, private bool $usableSupply
    ) {}

    public static function fromRows(array $item, ?array $station = null, ?array $furniture = null): self
    {
        $exposures = $furniture ? json_decode($furniture['exposures_json'], true) : null;
        return new self($item['code'] ?? '', $item['kind'] ?? '', !empty($item['active']),
            ($item['storage_kind'] ?? '') === 'chest', $station ? trim($station['name']) : null,
            $furniture ? (is_array($exposures) ? $exposures : []) : null, !empty($furniture['lodging']),
            !empty($item['use_xp']) || ($item['storage_kind'] ?? '') === 'elixir');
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

    /** Display filter only. Use catalogue facts even when the player owns no stack. */
    public function placementGroup(bool $seed = false): string
    {
        if ($this->chest || $this->exposures !== null) return 'furnishing';
        if ($this->station !== null || in_array($this->kind, ['station', 'tool'], true)) return 'equipment';
        // The placement palette groups craft supplies with tools, and seeds with wild plants.
        if ($this->kind === 'consumable' && ($this->usableSupply || in_array($this->code,
            [AutomationElixir::CODE, ExplorationCatalog::ELIXIR, ConstructionTime::ELIXIR], true))) return 'equipment';
        if ($this->kind === 'material' && ($seed || $this->code === 'world-magic-herb')) return 'nature';
        return 'furnishing';
    }

    public function placeable(): bool
    {
        return $this->active && ($this->chest || $this->station !== null || $this->exposures !== null);
    }
}
