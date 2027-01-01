<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\support\JobQueue;
use common\services\user\UserActivity;
use yii\db\Query;

/** Claim the manual worker slot in the same transaction as the session and its wage. */
final class WorkSlot
{
    public const VACANCY = 'world.work.vacancy';

    /** A hint in the releasing transaction. Replays use the same event and target. */
    public static function vacancy(int $node, string $event): void
    {
        $db=Node::getDb();
        if (!$db->getTableSchema('world_automation') || !$db->getTableSchema('game_job') || !UserActivity::available($db)) return;
        (new JobQueue($db))->enqueue(self::VACANCY, $node.':'.hash('sha256',$event), ['node'=>$node]);
    }

    /** The registry lock is held by JobQueue. Wake one bounded cohort in this
     * settlement, without reserving a place or running another user's action. */
    public static function reconsider(array $payload,array $job): void
    {
        $db=Node::getDb(); $now=time();
        if ((int)$job['created_at']+120<$now || !UserActivity::available($db)) return;
        $world=EconomyRuntime::world($db);
        $rules=EconomyRuntime::current($db)['profile']['automation'] ?? null;
        if (!$rules) return;
        $node=(int)$payload['node'];
        $city=(new Query())->from(['c'=>'world_node_closure'])->innerJoin(['n'=>'world_node'],'c.ancestor_id=n.id')
            ->where(['c.descendant_id'=>$node,'n.node_type'=>'SETTLEMENT','n.root_id'=>$world,'n.status'=>'active'])
            ->select('n.id')->scalar($db);
        if (!$city) return;
        $sites=(new Query())->from('world_node')->select('id')->where(['parent_id'=>$city,'status'=>'active']);
        $wait=['s.phase'=>['idle','missing_tool','blocked','waiting_materials'],'s.job_node'=>null,'s.step_id'=>null];
        $query=(new Query())->from(['s'=>'world_automation'])->innerJoin(['u'=>'user'],'u.id=s.user_id')
            ->innerJoin(['m'=>'world_membership'],'m.user_id=s.user_id AND m.world_id=s.world_id')
            ->innerJoin(['a'=>'game_actor'],'a.user_id=s.user_id')
            ->where(['s.world_id'=>$world,'m.starter_site_id'=>$sites,'a.kind'=>'player'])
            ->andWhere(['or',$wait,['and',['s.job_node'=>$node],['s.phase'=>['build','repair','source','blocked','missing_tool']]]])
            ->andWhere(['<=','m.joined_at',$now-$rules['absence_seconds']])
            ->andWhere(['or',['u.latest_activity'=>null],['<=','u.latest_activity',UserActivity::date($now-$rules['absence_seconds'])]])
            ->andWhere(['<=','s.tick_at',$job['created_at']])->andWhere(['>','s.due_at',$now+5])
            ->orderBy(['s.tick_at'=>SORT_ASC,'m.id'=>SORT_ASC])->limit(8);
        if (isset($db->getTableSchema('user')->columns['blocked_at']))
            $query->andWhere(['or',['u.blocked_at'=>null],['u.blocked_at'=>0]]);
        $ids=$query->select('s.user_id')->column($db);
        if ($ids) $db->createCommand()->update('world_automation',['due_at'=>$now+5],
            ['and',['world_id'=>$world,'user_id'=>$ids],['>','due_at',$now+5]])->execute();
    }

    public static function miner(int $user, int $node, ?int $batch = null): void
    {
        $now = time();
        $row = ['user_id' => $user, 'node_id' => $node, 'accounted_at' => $now, 'last_seen_at' => $now];
        if ($batch !== null) $row['source_work_id'] = $batch;
        self::claim('world_mining_worker', $row);
    }

    public static function builder(int $user, int $work): void
    {
        self::claim('world_builder', ['user_id' => $user, 'work_id' => $work]);
    }

    private static function claim(string $table, array $row): void
    {
        if (Node::getDb()->createCommand()->insert($table, $row)->execute() !== 1) {
            throw new \RuntimeException('Work slot write failed.');
        }
    }
}
