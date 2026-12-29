<?php
namespace common\modules\world\models\domain;

use common\modules\world\domain\NodeProfile;

/** Shared state, ownership and structural capabilities for world operations. */
final class CommonNodePolicy implements NodePolicy
{
    public function permitsChild(array $parent): bool { return NodeProfile::fromRow($parent)->permitsChild($parent); }
    public function extensions(array $node): array { return []; }
    public function actions(array $node, int $user, ?NodeProfile $profile = null): array
    {
        $profile ??= NodeProfile::fromRow($node);
        $owned = $user > 0 && (int)$node['owner_user_id'] === $user;
        $active = $node['status'] === 'active'; $result = [];
        foreach (['open', 'explore', 'buy', 'build', 'repair', 'storage', 'craft', 'finance'] as $code) {
            $reasons = [];
            if ($code !== 'open' && !$owned) $reasons[] = ['code' => 'OWNER_REQUIRED', 'message' => 'Требуются права владельца.'];
            if ($code !== 'open' && $code !== 'finance' && !$active) $reasons[] = ['code' => 'NODE_UNAVAILABLE', 'message' => 'Сначала завершите строительство.'];
            if ($code === 'build' && !$profile->permitsChild($node)) $reasons[] = ['code' => 'INVALID_PARENT', 'message' => 'В этом объекте нельзя размещать дочерние постройки.'];
            if ($code === 'finance' && !$profile->finance->hasBudget()) $reasons[] = ['code' => 'PARENT_BUDGET_REQUIRED', 'message' => 'Листовой объект использует финансы родителя.'];
            if ($code === 'repair' && (int)$node['condition'] >= (int)$node['max_condition']) $reasons[] = ['code' => 'REPAIR_NOT_REQUIRED', 'message' => 'Объект не требует ремонта.'];
            if ($code === 'repair' && !empty($node['repair_active'])) $reasons[] = ['code' => 'REPAIR_ALREADY_STARTED', 'message' => 'Ремонт уже выполняется.'];
            $result[] = ['code' => $code, 'allowed' => !$reasons, 'reasons' => $reasons];
        }
        return $result;
    }
}
