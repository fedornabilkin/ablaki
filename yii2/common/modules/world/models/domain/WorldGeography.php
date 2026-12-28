<?php
namespace common\modules\world\models\domain;

use yii\db\Connection;
use yii\db\Query;

final class WorldGeography
{
    /** Prefer the player's own camp and the public NPC site. Show only visible, real alternatives. */
    public static function camps(Connection $db, WorldAccessPolicy $reader, int $world): array
    {
        if (!isset($db->getTableSchema('world_node')->columns['plot_kind'])) return [];
        $npc = (int)((new NpcInfrastructure($db))->policy($world)['site_node_id'] ?? 0);
        $query = $reader->filter((new Query())->select(['n.id','n.name','n.label','n.owner_user_id'])->from(['n'=>'world_node']))
            ->andWhere(['n.node_type'=>'PLOT','n.plot_kind'=>'campsite','n.root_id'=>$world,'n.status'=>'active'])
            ->andWhere(['or',['n.owner_user_id'=>$reader->userId()],['n.visibility'=>'public']]);
        $rows = $query->orderBy(new \yii\db\Expression(
            'CASE WHEN n.owner_user_id=:viewer THEN 0 WHEN n.id=:npc THEN 1 ELSE 2 END, n.id',
            [':viewer'=>$reader->userId(),':npc'=>$npc]))->limit(2)->all($db);
        return array_map(static fn($r)=>['id'=>(int)$r['id'],'world_id'=>$world,'label'=>$r['label'] ?: $r['name'],
            'mine'=>(int)$r['owner_user_id']===$reader->userId(),'npc'=>(int)$r['id']===$npc],$rows);
    }
}
