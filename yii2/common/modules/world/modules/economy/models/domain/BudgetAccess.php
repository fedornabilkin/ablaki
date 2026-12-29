<?php
namespace common\modules\world\modules\economy\models\domain;

/** Decisions on an authorised node DTO. A contribution does not require visibility of the balance. */
final class BudgetAccess
{
    public static function canView(array $node): bool
    {
        return $node['owned_by_me'] && $node['has_finances'];
    }

    public static function acceptsInvestment(array $node): bool
    {
        return $node['has_finances'] && $node['status'] === 'active';
    }

    public static function canInvest(array $node, bool $walletReady, bool $worldWrite): bool
    {
        return self::acceptsInvestment($node) && $walletReady && $worldWrite;
    }
}
