<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Build;

/** One project projection. A cancelled construction no longer has a visitable object. */
final class BuildReceipt
{
    public static function project(Build $build): array
    {
        return ['build' => $build->toArray(), 'node' => $build->node->toArray()];
    }

    public static function cancelled(Build $build): array
    {
        $result = ['build' => $build->toArray()];
        if (!$build->isRepair()) $result['return_node_id'] = (int)$build->parent_id;
        return $result;
    }

    public static function shift(Build $build, array $work): array
    {
        $fields = ['id', 'build_id', 'user_id', 'started_at', 'last_seen_at', 'accounted_at', 'ended_at', 'seconds', 'paid_amount'];
        return ['build' => $build->toArray(), 'work' => array_intersect_key($work, array_flip($fields))];
    }
}
