<?php
namespace common\modules\world\modules\craft\models\domain;

/** Pure compatibility rules. A matching item list never overrides exposure or access. */
final readonly class EquipmentSlot
{
    private const WORKSITES = ['classic-bench'=>'forest-plot', 'classic-anvil'=>'mine'];
    private const WORKSHOPS = ['forge','workshop-building','workroom','starter-shelter','house'];
    private const BUILDINGS = ['forge','workshop','shelter','house'];
    private ?array $compatibility;

    public function __construct(private array $slot)
    {
        $data = json_decode($slot['compatibility_json'] ?? '', true);
        $this->compatibility = is_array($data) ? $data : null;
    }

    public function restricted(): bool { return isset($this->compatibility['item_codes']); }

    public function mismatch(ItemProfile $item): ?string
    {
        if (!$item->placeable() || (int)$this->slot['size'] < 1 || $this->slot['status'] !== 'active'
            || !in_array($this->slot['slot_type'], ['equipment', $item->chest ? 'chest' : 'station'], true)) {
            return 'Предмет не подходит для этого места.';
        }
        $codes = $this->compatibility['item_codes'] ?? null;
        if ($this->compatibility === null || ($codes !== null && (!is_array($codes) || !in_array($item->code, $codes, true)))) {
            return 'Назначение места не подходит предмету.';
        }
        if ($item->exposures !== null && !in_array($this->slot['exposure_class'], $item->exposures, true)) {
            return 'Предмет не подходит к условиям этого места.';
        }
        return null;
    }

    public function incompatibleAt(ItemProfile $item, array $node, ?string $template, bool $activePath): ?string
    {
        if ($reason = $this->mismatch($item)) return $reason;
        if (!$activePath) return 'Объект или его родитель недоступен для размещения.';
        if (!in_array($node['node_type'], ['PLOT','BUILDING','ROOM','PLACE','CHEST'], true)) {
            return 'В этом объекте нет мест для размещения предметов.';
        }
        if ($item->station !== null && !$item->chest && $item->exposures === null && !$this->restricted()
            && (!isset(self::WORKSITES[$item->code]) || self::WORKSITES[$item->code] !== $template)
            && !in_array($template, self::WORKSHOPS, true) && !in_array($node['building_kind'] ?? null, self::BUILDINGS, true)) {
            return 'Выберите подходящее укрытие, мастерскую или рабочий участок.';
        }
        return null;
    }
}
