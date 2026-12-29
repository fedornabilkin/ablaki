<?php
namespace common\modules\world\modules\craft\models\domain;

use yii\db\Connection;
use yii\db\Query;
use yii\web\ConflictHttpException;

/** The same server rule is checked on installation and every station selection. */
class EquipmentPlacementPolicy
{
    private $db;
    public function __construct(Connection $db) { $this->db = $db; }
    public function assertAllowed(array $item, array $storage, array $slot, bool $installing = false): ItemProfile
    {
        $profile = ItemProfile::batch($this->db, [$item])[$item['id']];
        $rule = new EquipmentSlot($slot);
        if ($reason = $rule->mismatch($profile)) throw new ConflictHttpException($reason);
        if ($storage['node_id'] === null) throw new ConflictHttpException('Для размещения оборудования нужна локация мира.');
        $node = (new Query())->from('world_node')->where(['id' => $storage['node_id'], 'status' => 'active'])->one($this->db);
        if (!$node) throw new ConflictHttpException('Локация оборудования недоступна.');
        if (isset($node['hierarchy_level'])) {
            $site = EquipmentSite::load($this->db, $node, $installing);
            if ($reason = $site->mismatch($profile, $rule)) throw new ConflictHttpException($reason);
            if ($reason = $site->unavailable((int)$slot['position'])) throw new ConflictHttpException($reason);
            return $profile;
        }
        $station = $profile->station !== null;
        $index = (int)$slot['position'] - 1; $width = (int)$node['map_width'];
        $x = (int)$node['map_origin_x'] + $index % $width; $y = (int)$node['map_origin_y'] + intdiv($index, $width);
        if (\common\modules\world\models\domain\TerritoryCentre::reserved($this->db,$node,$x,$y))
            throw new ConflictHttpException('Центр занимает сам объект. Выберите другую клетку двора.');
        try { if ($index >= 0 && $index < $width * (int)$node['map_height']) (new \common\modules\world\models\domain\WorldTree($this->db))->assertFreePosition((int)$node['id'], $x, $y, null, false); }
        catch (\common\modules\world\support\GameError $error) { throw new ConflictHttpException($error->getMessage()); }
        if ($profile->exposures !== null) {
            if (!(new Query())->from('world_map_cell')->where(['parent_id' => $node['id'], 'x' => $x, 'y' => $y, 'state' => 'open'])->exists($this->db)) throw new ConflictHttpException('Сначала откройте ячейку для размещения.');
            return $profile;
        }
        if ($node['node_type'] === 'PLOT') {
            if ($station) throw new ConflictHttpException('Станцию нельзя установить на стоянке. Выберите рабочее помещение или место внутри навеса, кузницы или мастерской.');
            if ($slot['exposure_class'] !== 'outdoor') throw new ConflictHttpException('Уличное место не даёт защиты помещения.');
        } elseif (in_array($node['node_type'], ['ROOM', 'PLACE'], true)) {
            $location = $node;
            if ($node['node_type'] === 'PLACE') $location = (new Query())->from('world_node')->where(['id' => $node['parent_id'], 'status' => 'active', 'node_type' => 'ROOM'])->one($this->db);
            if (!$location || $location['exposure_class'] !== $slot['exposure_class']) throw new ConflictHttpException('Защита места не соответствует помещению.');
            $building = (new Query())->from('world_node')->where(['id' => $location['parent_id'], 'status' => 'active', 'node_type' => 'BUILDING'])->one($this->db);
            if (!$building || (int)$building['owner_user_id'] !== (int)$node['owner_user_id']) throw new ConflictHttpException('Помещение оборудования недоступно.');
        } else throw new ConflictHttpException('Для установки выберите комнату или место внутри постройки.');
        if ($station && $this->db->schema->getTableSchema('world_housing_place')
            && (new Query())->from('world_housing_place')->where(['room_id' => $node['node_type'] === 'PLACE' ? $node['parent_id'] : $storage['node_id']])->exists($this->db)
            && !$rule->restricted()) {
            throw new ConflictHttpException('Станцию в жилой комнате можно разместить только при явном разрешении этого места.');
        }
        return $profile;
    }
}
