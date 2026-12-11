<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Node, NodeFactory, NodeTemplate, Registry};
use common\modules\world\support\GameError;
use yii\db\{Connection, Expression, Query};

final class CitySquare
{
    public const TEMPLATE = 'city-square';

    /** Called under the installation's registry lock, both on upgrade and after a fresh seed. */
    public static function install(Connection $db): void
    {
        $city = NodeTemplate::requireOne(['code' => 'city']);
        $db->createCommand()->upsert('world_template', [
            'code' => self::TEMPLATE, 'name' => 'Площадь', 'kind' => 'PLOT', 'hierarchy_level' => 4,
            'defaults_json' => '{"plot_kind":"square"}', 'materials_json' => '{}', 'enabled' => 1, 'player_buildable' => 0,
        ], false)->execute();
        $square = NodeTemplate::requireOne(['code' => self::TEMPLATE]);
        $db->createCommand()->upsert('world_template_parent', ['template_id' => $square->id, 'parent_template_id' => $city->id], false)->execute();
        $world = Registry::worldId();
        if (!$world || !$square->enabled) return;
        $changed = false;
        foreach (Node::find()->where(['node_type' => 'SETTLEMENT', 'settlement_kind' => 'city',
            'template_id' => $city->id, 'root_id' => $world, 'status' => 'active', 'visibility' => 'public'])->orderBy('id')->all() as $parent) {
            $code = 'city-square-' . $parent->id;
            if (Node::find()->where(['parent_id' => $parent->id, 'template_id' => $square->id])
                ->andWhere(['or', ['code' => $code], ['status' => 'active', 'visibility' => 'public']])->exists()) continue;
            NodeFactory::create($square, $parent, $parent->owner_user_id, 'Площадь', $code);
            $changed = true;
        }
        if ($changed) $db->createCommand()->update('world_registry', ['content_revision' => new Expression('[[content_revision]]+1')], ['id' => 1])->execute();
    }

    /** Old forum links open the first public square of the active world. */
    public static function publicLocation(Connection $db, ?int $id): array
    {
        $query = (new Query())->select(['n.id', 'n.name', 'city_name' => 'c.name', 'city_id' => 'c.id'])
            ->from(['n' => 'world_node'])->innerJoin(['c' => 'world_node'], 'c.id=n.parent_id')
            ->innerJoin(['t' => 'world_template'], 't.id=n.template_id')
            ->where(['t.code' => self::TEMPLATE, 'n.root_id' => Registry::worldId(), 'n.status' => 'active',
                'c.status' => 'active', 'c.node_type' => 'SETTLEMENT', 'c.settlement_kind' => 'city'])
            ->andWhere(['n.id' => Node::visibleTo(0)->select('id')])->andFilterWhere(['n.id' => $id]);
        $place = $query->orderBy('n.id')->one($db);
        if (!$place) throw new GameError('SQUARE_NOT_FOUND', 'Городская площадь недоступна.', 404);
        return ['id' => (int)$place['id'], 'name' => $place['name'], 'city_id' => (int)$place['city_id'], 'city_name' => $place['city_name']];
    }
}
