<?php
namespace common\modules\world\models\domain;

/** Present accounted work without advancing the clock, issuing stock or paying a worker. */
final class MiningStateView
{
    public static function legacy(int $node, int $user, ?array $config, ?array $state, array $workers, int $now): array
    {
        $worked = (int)($state['worked_seconds'] ?? 0);
        $produced = (int)($state['produced_quantity'] ?? 0);
        $seconds = (int)($state['seconds_per_unit'] ?? $config['seconds_per_unit'] ?? 60);
        return [
            'node_id' => $node,
            'ready' => $config !== null,
            'working' => in_array($user, array_map('intval', array_column($workers, 'user_id')), true),
            'workers' => count($workers),
            'produced_quantity' => $produced,
            'pending_quantity' => max(0, intdiv($worked, $seconds) - $produced),
            'worked_seconds' => $worked,
            'live_work' => self::liveWork($workers),
            'seconds_per_unit' => $seconds,
            'server_time' => $now,
        ];
    }

    public static function batch(int $node, ?array $work, ?array $definition, ?array $worker, int $produced, array $choices): array
    {
        return [
            'node_id' => $node,
            'ready' => (bool)$choices,
            'working' => $worker !== null,
            'workers' => $worker ? 1 : 0,
            'produced_quantity' => $produced,
            'pending_quantity' => ($work['status'] ?? null) === 'pending' ? 1 : 0,
            'seconds_per_unit' => $definition['work_seconds'] ?? $choices[0]['work_seconds'] ?? 1,
            'worked_seconds' => (int)($work['worked_seconds'] ?? 0),
            'action_code' => $work['action_code'] ?? null,
            'work_id' => $work ? (int)$work['id'] : null,
            'required_seconds' => (int)($definition['work_seconds'] ?? 0),
            'live_work' => self::liveWork($worker ? [$worker] : []),
            'status' => $work['status'] ?? 'idle',
            'output_storage_id' => $work ? (int)$work['target_storage_id'] : null,
            'output_destination' => $definition['output_destination'] ?? (isset($definition['employment']) ? 'mini_storage' : null),
        ];
    }

    private static function liveWork(array $workers): array
    {
        return array_map(static fn(array $worker) => [
            'accounted_at' => (int)$worker['accounted_at'],
            'last_seen_at' => (int)$worker['last_seen_at'],
        ], $workers);
    }
}
