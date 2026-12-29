<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\support\GameError;

/** Shared by a targeted catalogue read and the command under the world lock. */
final class BuildSite
{
    public static function check(Node $parent, ?array $cell, bool $publicStarter = false): void
    {
        $db = Node::getDb();
        if (!NodeAvailability::activePath($db, (int)$parent->id)) {
            throw new GameError('INVALID_PARENT', 'Сначала восстановите объект или его родителя.', 422);
        }
        if ($cell !== null) {
            PlacementMap::load($db, $parent->getAttributes())->assertBuildCell($cell['x'], $cell['y'], $publicStarter);
        }
    }

    public static function point(array $query): ?array
    {
        if (!array_key_exists('x', $query) && !array_key_exists('y', $query)) return null;
        $cell = [];
        foreach (['x','y'] as $axis) {
            $value = $query[$axis] ?? null;
            if (!(is_int($value) || (is_string($value) && preg_match('/^-?(0|[1-9][0-9]{0,6})$/D', $value))) || abs((int)$value) > 1000000) {
                throw new GameError('INVALID_MAP_CELL', 'Укажите координаты клетки.', 422);
            }
            $cell[$axis] = (int)$value;
        }
        return $cell;
    }
}
