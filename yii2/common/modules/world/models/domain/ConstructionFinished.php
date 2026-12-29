<?php
namespace common\modules\world\models\domain;

/** Version 1 intentionally publishes no worker, stock, price or private notification fields. */
final class ConstructionFinished
{
    public const TYPE = 'world.construction.finished';
    public const NOTIFICATION = 'construction';
    public const VERSION = 1;

    public static function project(array $context, int $at): array
    {
        return ['version'=>self::VERSION, 'type'=>self::TYPE, 'server_time'=>$at]
            + WorldReference::eventNode((int)$context['node_id'], (int)$context['world_id'], (string)$context['node_name'])
            + ['actor'=>null, 'items'=>[]];
    }
}
