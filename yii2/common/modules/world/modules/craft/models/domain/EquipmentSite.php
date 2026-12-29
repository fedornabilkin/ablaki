<?php
namespace common\modules\world\modules\craft\models\domain;

use common\modules\world\models\domain\{NodeAvailability, PlacementMap};
use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

/** One snapshot per location. Installed equipment may validate its own slot. */
final readonly class EquipmentSite
{
    private function __construct(
        private array $node, private ?string $template, private bool $activePath,
        private PlacementMap $map
    ) {}

    public static function load(Connection $db, array $node, bool $includeInstalled = true): self
    {
        $code = (new Query())->select('code')->from('world_template')->where(['id'=>$node['template_id']])->scalar($db);
        return new self($node, $code === false ? null : $code,
            $node['status'] === 'active' && NodeAvailability::activePath($db, (int)$node['id']),
            PlacementMap::load($db, $node, equipment: $includeInstalled));
    }

    public function mismatch(ItemProfile $profile, EquipmentSlot $slot): ?string
    {
        return $slot->incompatibleAt($profile, $this->node, $this->template, $this->activePath);
    }

    public function unavailable(int $position): ?string
    {
        $point = $this->map->coordinates($position);
        if (!$point) return 'Целевой слот недоступен.';
        try { $this->map->assertFree($point['x'], $point['y']); }
        catch (GameError $error) { return $error->getMessage(); }
        return $this->map->state($point['x'], $point['y']) === 'open' ? null : 'Сначала откройте ячейку для размещения.';
    }

    /** Match each slot once, preserving the original order of the first free position. */
    public function options(array $slots, ?int $selected, int $capacity): array
    {
        $options = [];
        foreach ($slots as $slot) {
            $position = (int)$slot['position'];
            $available = ($selected === null || $selected === $position) && $position <= $capacity && !$this->unavailable($position);
            $options[] = [new EquipmentSlot($slot), $available ? $position : null];
        }
        return $options;
    }

    /** A compatible location can still be full or have a closed selected cell. */
    public function match(ItemProfile $item, array $options): array
    {
        $compatible = false;
        if ($item->placeable()) foreach ($options as [$slot, $position]) {
            if ($this->mismatch($item, $slot) !== null) continue;
            $compatible = true;
            if ($position !== null) return [true, $position];
        }
        return [$compatible, null];
    }
}
