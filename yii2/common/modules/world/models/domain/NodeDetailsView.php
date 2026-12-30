<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Build, BuildStrength};

/** Projects a single authorised batch. Never follows relations or loads data for a node. */
final readonly class NodeDetailsView
{
    private const MANAGED_FIELDS = [
        'climate', 'settlement_kind', 'population', 'plot_limit', 'building_kind', 'level', 'condition',
        'max_condition', 'area', 'exposure_class', 'plot_kind', 'fertility', 'allow_building', 'unlocked',
        'operational_status',
    ];
    private const PUBLIC_FIELDS = [
        'building_kind', 'settlement_kind', 'population', 'climate', 'plot_kind', 'resource_kind', 'ordinal', 'unlocked',
    ];
    private const INTEGER_FIELDS = [
        'template_revision_id', 'level', 'condition', 'max_condition', 'area', 'fertility', 'ordinal',
        'unlocked', 'population', 'plot_limit', 'allow_building', 'garden_node_id', 'active_project_id',
    ];

    /** @param array<int, Build> $builds Active projects indexed by node, unlike live work indexed by project. */
    public function __construct(
        private bool $commonModel,
        private ?int $lodgingId,
        private array $builds,
        private array $liveWork,
        private array $lastBuilds,
        private array $liveSeconds = [],
    ) {}

    public static function attributes(array $row): array
    {
        return array_intersect_key($row, array_flip([...self::MANAGED_FIELDS, 'ordinal', 'garden_node_id']));
    }

    public function forNode(array $row, array $detail, bool $canManage, array $settings, bool $publicInn, ?string $template = null): array
    {
        $id = (int)$row['id'];
        if ($canManage) {
            $detail['is_lodging'] = $this->lodgingId === $id;
            $detail = array_merge(array_intersect_key($row, array_flip(self::MANAGED_FIELDS)), $detail);
            if (isset($row['settings_json'])) $detail['settings_json'] = $row['settings_json'];
        } else {
            $detail = array_intersect_key($detail, array_flip(self::PUBLIC_FIELDS));
        }

        if ($publicInn) {
            $detail['inn_capacity'] = PublicInn::CAPACITY;
            $detail['inn_price_cr'] = PublicInn::PRICE;
        }
        $detail['production_enabled'] = ($settings['production_enabled'] ?? false) === true;
        if (GardenEmployment::supports($row['plot_kind'] ?? null,$template) && ($settings['npc_role'] ?? null) !== 'garden') {
            $offer = $settings['hired_extraction'] ?? [];
            if ($canManage || !empty($offer['enabled'])) {
                $detail['garden_hire'] = !empty($offer['enabled']);
                $detail['garden_rate'] = (string)($offer['reward_cr'] ?? '1.0000');
            }
        }
        if ($canManage && isset($settings['care_v1']) && !isset($this->builds[$id])) {
            $parts=ObjectCare::terms($row,$settings);
            if ($parts) $detail['repair_materials']=array_map(static fn($p)=>$p['name'].' × '.$p['qty'],$parts);
            if ($parts) $detail['repair_cost']=array_map(static fn($p)=>$p['qty'],$parts);
        }
        $detail['field_kitchen'] = ($settings['field_kitchen'] ?? false) === true;
        $detail['storage_capacity'] = (int)($settings['storage_capacity'] ?? 0);

        if (isset($this->builds[$id])) {
            $build = $this->builds[$id];
            $worked = (int)$build->worked_seconds + ($this->liveWork[$build->id] ?? 0);
            $detail['condition'] = BuildStrength::forProject($build, $worked, (int)$row['max_condition']);
            $detail['max_condition'] = (int)$row['max_condition'];
            $detail['repair_active'] = $build->isRepair();
            $detail['work_progress'] = min(100, (int)floor(100 * max(0, $worked) / max(1, (int)$build->required_seconds)));
            // The public map needs an expiry, never a worker's identity or work log.
            $ttl = $this->liveSeconds[$build->id] ?? 0;
            if ($ttl > 0 && $worked < (int)$build->required_seconds) {
                $detail['work_live_seconds'] = min($ttl, (int)$build->required_seconds - $worked);
            }
        }
        // Only the reader's own or assisted projects are in this batch.
        if (isset($this->lastBuilds[$id])) $detail['last_build_id'] = (int)$this->lastBuilds[$id]['id'];
        unset($detail['node_id']);
        foreach (self::INTEGER_FIELDS as $field) {
            if (isset($detail[$field])) $detail[$field] = (int)$detail[$field];
        }

        if (!$this->commonModel) return $detail;
        $common = [
            'condition' => (int)($detail['condition'] ?? $row['condition'] ?? 0),
            'max_condition' => (int)($detail['max_condition'] ?? $row['max_condition'] ?? 100),
            'repair_active' => (bool)($detail['repair_active'] ?? false),
        ];
        if ($canManage) {
            $common['area'] = (int)($row['area'] ?? 0);
            $common['exposure_class'] = $row['exposure_class'] ?? 'outdoor';
        }
        return $common + $detail;
    }
}
