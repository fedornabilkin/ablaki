<?php
namespace common\modules\world\models\domain;

/** Domain services decide availability, protection and prices before presentation. */
final class NodeStateView
{
    public static function capability(int $node, bool $supported, bool $writable): array
    {
        return ['node_id' => $node, 'supported' => $supported, 'writable' => $writable];
    }

    public static function availability(array $reasons): array
    {
        return ['available' => !$reasons, 'reasons' => $reasons];
    }

    public static function lodging(array $assignment, bool $protected): array
    {
        return ['assigned_at' => (int)$assignment['started_at'], 'protects_now' => $protected];
    }

    public static function slot(bool $unlocked, string $price): array
    {
        return ['unlocked' => $unlocked, 'price' => $price];
    }
}
