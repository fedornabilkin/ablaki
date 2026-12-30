<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\modules\economy\models\domain\FinanceReadSnapshot;
use common\modules\world\support\GameError;
use common\modules\world\support\Locks;
use yii\db\Connection;
use yii\db\Query;

/** Site-wide inbox is available without a world character. */
class NotificationCenter
{
    public function __construct(private readonly Connection $db) {}
    public function count(int $user): array
    {
        return ['unread_count' => WorldNotificationView::unreadCount($this->db, $user)];
    }
    public function listing(int $user, ?string $cursor): array
    {
        $query = WorldNotificationView::forUser($user)
            ->andWhere(['or', ['<>', 'n.notification_type', 'absence'], ['n.read_at' => null]]);
        $high = (int)(clone $query)->max('n.id', $this->db); $before = $high + 1;
        if ($cursor !== null) {
            if (!preg_match('/^([0-9]{1,15}):([0-9]{1,15})$/D', $cursor, $m)) throw new GameError('INVALID_CURSOR', 'Некорректный курсор.', 422);
            $high = (int)$m[1]; $before = (int)$m[2];
        }
        $rows = $query->andWhere(['<=', 'n.id', $high])->andWhere(['<', 'n.id', $before])->orderBy(['n.id' => SORT_DESC])->limit(31)->all($this->db);
        $more = count($rows) > 30; $rows = array_slice($rows, 0, 30); $items = [];
        foreach ($rows as $row) $items[] = $this->present($row, $user);
        $last = $rows ? (int)end($rows)['id'] : 0;
        return ['items' => $items, 'next_cursor' => $more ? "$high:$last" : null] + $this->count($user);
    }
    public function page(int $user, int $page, string $search, string $status, string $type): array
    {
        return (new FinanceReadSnapshot($this->db))->run(fn() => WorldNotificationView::page($this->db, $user, $page, $search, $status, $type,
            fn(array $row) => $this->present($row, $user)));
    }

    private function present(array $row, int $user): array
    {
        if ($row['notification_type'] === 'progression' && $row['source_type'] === ConstructionFinished::TYPE) {
            // Legacy clients reject unknown URLs. New clients recognise this optional code.
            return WorldNotificationView::present($row) + ['target'=>null, 'event_code'=>'ACHIEVEMENT_UNLOCKED',
                'achievement_code'=>\common\modules\world\modules\progression\models\domain\FirstConstruction::CODE];
        }
        if ($row['notification_type'] === 'absence') {
            $period = $row['absence_period_id'] ?? null;
            return WorldNotificationView::present($row) + ['target' => '/notifications/absence' . ($period ? '/' . (int)$period : '')];
        }
        $target = null;
        // The inbox predates the activity journal. Only its optional link needs the new table.
        if ($row['source_event_id'] !== null && $this->db->schema->getTableSchema('world_activity') !== null) {
            $nodeId = (new Query())->select('node_id')->from('world_activity')
                ->where(['source_id' => $row['source_event_id'], 'scope' => 'object'])
                ->andWhere(['or', ['user_id' => null], ['user_id' => $user]])
                ->andWhere(['node_id' => Node::visibleTo($user)->select('id')])
                ->scalar($this->db);
            if ($nodeId !== false && $nodeId !== null) $target = '/world/nodes/' . (int)$nodeId;
        }
        return WorldNotificationView::present($row) + ['target' => $target];
    }
    public function read(int $user, int $id): array
    {
        return $this->db->transaction(function () use ($user, $id) {
            (new Locks($this->db))->owners([$user]);
            $row = WorldNotificationView::forUser($user)->andWhere(['n.id' => $id])->one($this->db);
            if (!$row) throw new GameError('NOTIFICATION_NOT_FOUND', 'Уведомление не найдено.', 404);
            if ($row['read_at'] === null) {
                $row['read_at'] = time();
                if ($this->db->createCommand()->update('game_notification', ['read_at' => $row['read_at']], ['id' => $id, 'user_id' => $user])->execute() !== 1) throw new \RuntimeException('Read failed.');
                (new WorldActivity($this->db))->inboxChanged($user);
            }
            return ['item' => $this->present($row, $user)] + $this->count($user);
        });
    }
    public function readAll(int $user, string $key): array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{16,80}$/D', $key)) throw new GameError('INVALID_REQUEST_KEY', 'Нужен ключ операции.', 422);
        return $this->db->transaction(function () use ($user, $key) {
            (new Locks($this->db))->owners([$user]);
            $where = ['user_id' => $user, 'request_key' => $key];
            $old = (new Query())->from('notification_read_command')->where($where)->one($this->db);
            if ($old) return json_decode($old['result_json'], true, 512, JSON_THROW_ON_ERROR);
            $high = (int)(new Query())->from('game_notification')->where(['user_id' => $user])->max('id', $this->db);
            $count = $this->db->createCommand()->update('game_notification', ['read_at' => time()], ['and', ['user_id' => $user, 'read_at' => null], ['<=', 'id', $high]])->execute();
            if ($count) (new WorldActivity($this->db))->inboxChanged($user);
            $result = ['read_count' => $count, 'through_id' => $high] + $this->count($user);
            $this->db->createCommand()->insert('notification_read_command', $where + ['result_json' => json_encode($result, JSON_THROW_ON_ERROR), 'created_at' => time()])->execute();
            return $result;
        });
    }
}
