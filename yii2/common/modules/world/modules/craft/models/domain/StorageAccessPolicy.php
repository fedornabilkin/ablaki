<?php
namespace common\modules\world\modules\craft\models\domain;

use common\modules\world\models\domain\WorldAccessPolicy;
use common\modules\world\models\domain\WorldQuery;
use common\modules\world\support\GameError;
use yii\db\Connection;
use yii\db\Query;
use yii\web\NotFoundHttpException;
use yii\web\ConflictHttpException;

/** Public visibility and world administration do not grant access to another player's items. */
class StorageAccessPolicy
{
    private $db;
    public function __construct(Connection $db) { $this->db = $db; }
    public function storage(int $user, int $id, bool $incoming = false, int $depth = 0): array
    {
        if ($depth > 2) throw new ConflictHttpException('Некорректная вложенность хранилищ.');
        $row = (new Query())->from('craft_storage')->where(['id' => $id, 'owner_user_id' => $user, 'status' => 'active'])->one($this->db);
        if (!$row) throw new NotFoundHttpException('Хранилище не найдено или недоступно.');
        if (!in_array($row['kind'], ['backpack', 'chest', 'placement', 'stockpile', 'recovery'], true)) throw new ConflictHttpException('Неизвестное назначение хранилища.');
        if ($incoming && $row['kind'] === 'recovery') throw new ConflictHttpException('Из восстановления можно только забирать вещи.');
        if ($row['node_id'] !== null) {
            $node = (new WorldQuery($this->db, new WorldAccessPolicy($user)))->record((int)$row['node_id']);
            if ((int)$node['owner_user_id'] !== $user) throw new NotFoundHttpException('Хранилище недоступно.');
            if ($incoming && $node['status'] !== 'active') throw new ConflictHttpException('Помещение недоступно.');
            if ($incoming && isset($node['hierarchy_level']) && !\common\modules\world\models\domain\NodeAvailability::activePath($this->db, (int)$node['id'])) throw new ConflictHttpException('Объект или его родитель недоступен для размещения.');
            if ($incoming && !isset($node['hierarchy_level']) && (new Query())->from(['b' => 'world_building'])->innerJoin(['p' => 'world_node_closure'], '[[p.ancestor_id]]=[[b.node_id]]')->where(['p.descendant_id' => $node['id']])->andWhere(['or', ['<>', 'b.operational_status', 'active'], ['<', 'b.condition', 1]])->exists($this->db)) throw new ConflictHttpException('Постройка недоступна для работы.');
            if ($incoming && !isset($node['hierarchy_level']) && in_array($node['node_type'], ['BUILDING', 'ROOM'], true)) {
                $building = (new Query())->from('world_building')->where(['node_id' => $node['node_type'] === 'BUILDING' ? $node['id'] : $node['parent_id']])->one($this->db);
                if (!$building || $building['operational_status'] !== 'active' || (int)$building['condition'] < 1) throw new ConflictHttpException('Постройка недоступна для размещения.');
            }
        }
        if ($row['kind'] === 'chest') {
            $chest = $this->chest($user, (int)$row['container_inventory_id']);
            $outer = $this->storage($user, (int)$chest['storage_id'], $incoming, $depth + 1);
            if ($outer['kind'] === 'chest') throw new ConflictHttpException('Сундук нельзя хранить в другом сундуке.');
            $container = (new Query())->from('craft_container')->where(['id' => $chest['id'], 'user_id' => $user])->one($this->db);
            if (!$container || ($incoming && (int)$container['durability'] < 1)) throw new ConflictHttpException('Сундук изношен или недоступен.');
            $row['capacity'] = (int)$container['capacity'];
        }
        if ($row['kind'] === 'backpack') $row['capacity'] = (new CraftInventory(new CraftStorage($this->db)))->capacity($user)['active_slots'];
        return $row;
    }

    private function chest(int $user, int $inventory): array
    {
        $chest = (new Query())->from('craft_inventory')->where(['id' => $inventory, 'user_id' => $user, 'item_quantity' => 1])->one($this->db);
        if (!$chest) throw new NotFoundHttpException('Сундук недоступен.');
        return $chest;
    }

    /** Apply the same location rules to a readable header and a freshly checked command source. */
    public function assertWorkspaceLocation(int $user, array $row, int $node): void
    {
        if (!in_array($row['kind'], ['backpack', 'chest', 'stockpile'], true)) throw new GameError('INVALID_CRAFT_STORAGE', 'Материалы и результат должны находиться в рюкзаке, сундуке или на складе.');
        $location = $row;
        if ($row['kind'] === 'chest') {
            $chest = $this->chest($user, (int)$row['container_inventory_id']);
            $location = $this->storage($user, (int)$chest['storage_id'], true);
        }
        if ($location['kind'] !== 'backpack' && (!in_array($location['kind'], ['placement', 'stockpile'], true) || !in_array((int)$location['node_id'], WorkspaceScope::nodes($this->db, $node), true))) throw new GameError('REMOTE_CRAFT_STORAGE', 'Выберите хранилище в этом месте или в своём рюкзаке.');
    }
}
