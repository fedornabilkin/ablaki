<?php
namespace common\modules\world\modules\progression\models\domain;

use common\modules\world\models\domain\{ActorResolver, ConstructionFinished, WorldAccessPolicy, WorldFlags};
use common\modules\world\support\Locks;
use yii\db\{Connection, Query};

/** The owner in the chronicle is not proof of work. Only closed server-accounted sessions qualify. */
final class FirstConstruction
{
    public const CODE = 'first_construction';

    public static function definition(Connection $db): int
    {
        if (!$db->schema->getTableSchema('achievement')) return 0;
        return (int)(new Query())->select('id')->from('achievement')->where(['code'=>self::CODE])->scalar($db);
    }

    /** @return list<int> */
    public static function builders(Connection $db, array $event, int $definition): array
    {
        if (!$definition || $event['event_type'] !== ConstructionFinished::TYPE
            || (int)$event['event_version'] !== ConstructionFinished::VERSION) return [];
        $facts = json_decode($event['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        if (($facts['first_build'] ?? null) !== $definition || !is_int($facts['build_id'] ?? null)
            || !is_int($facts['activity']['node_id'] ?? null)) return [];
        $workers = (new Query())->select('w.user_id')->distinct()->from(['w'=>'world_build_work'])
            ->innerJoin(['b'=>'world_build'], 'b.id=w.build_id')
            ->innerJoin(['u'=>'user'], 'u.id=w.user_id')
            ->where(['b.id'=>$facts['build_id'], 'b.node_id'=>$facts['activity']['node_id'],
                'b.owner_user_id'=>$event['user_id'], 'b.status'=>'completed', 'b.job_kind'=>'construction',
                'b.finished_at'=>$event['created_at'], 'u.blocked_at'=>null])
            ->andWhere('b.required_seconds > 0 AND b.worked_seconds >= b.required_seconds')
            ->andWhere(['>', 'w.seconds', 0])->andWhere(['not', ['w.ended_at'=>null]])
            ->andWhere(['<>','u.username','bot'])->orderBy('w.user_id')->column($db);
        return array_map('intval', $workers);
    }

    /** Called only by the existing outbox delivery, in its transaction. */
    public static function consume(Connection $db, WorldFlags $flags, array $event): array
    {
        $id = self::definition($db);
        $workers = self::builders($db, $event, $id);
        if (!$workers) return [];
        (new Locks($db))->owners($workers);
        $resolver = new ActorResolver($db);
        $earned = [];
        foreach ($workers as $user) {
            $actor = (int)$resolver->player($user)['id'];
            $service = new WorldAchievements($db, $flags, new WorldAccessPolicy($user));
            if ($service->award($actor, $id, $event['id'], $event['operation_id'])) $earned[] = $user;
        }
        return $earned;
    }
}
