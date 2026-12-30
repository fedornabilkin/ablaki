<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\progression\models\domain\FirstConstruction;
use common\modules\world\support\GameError;
use common\modules\world\support\Locks;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;

/** Private inbox. Event payloads and financial values never leak into public node caches. */
class WorldNotifications
{
    public const EVENTS = [
        ConstructionFinished::TYPE => ConstructionFinished::NOTIFICATION,
        'world.building.repaired' => 'construction',
        'world.crop.harvested' => 'cultivation',
        'production.completed' => 'production',
        'npc.training.finished' => 'npc',
        'world.quest.claimed' => 'quest',
        'world.profession.level-up' => 'progression',
        'world.absence.summary' => 'absence',
        'world.automation.stuck' => 'autonomy',
    ];
    private $db;
    private $flags;
    public function __construct(Connection $db, WorldFlags $flags) { $this->db = $db; $this->flags = $flags; }
    public function consume(array $payload, array $event): void
    {
        if (!$this->db->getTransaction()) throw new \LogicException('Notification delivery requires the inbox transaction.');
        $this->flags->requireFlag('world_read');
        if ($event['user_id'] === null || !isset(self::EVENTS[$event['event_type']])) return;
        if ($event['event_type'] === ConstructionFinished::TYPE && isset($payload['first_build'])) {
            $builders = FirstConstruction::consume($this->db, $this->flags, $event);
            if ($builders) {
                $title = (new Query())->select('name')->from('achievement')->where(['id'=>$payload['first_build']])->scalar($this->db);
                foreach ($builders as $builder) $this->constructionBadge($builder, $event['id'], $title);
            }
            // A builder-owner gets just one combined notice, including on delivery retry.
            if ((new Query())->from('game_notification')->where(['source_event_id'=>$event['id'],
                'user_id'=>$event['user_id'], 'notification_type'=>'progression'])->exists($this->db)) return;
        }
        if (($payload['activity']['display_mode'] ?? null) === 'mute') {
            $context = $payload['activity'];
            if ((int)($context['owner_user_id'] ?? 0) !== (int)$event['user_id']
                || ($context['audience_user_id'] !== null && (int)$context['audience_user_id'] !== (int)$event['user_id'])) return;
        }
        // Previously unconsumed repair events predate inbox delivery.
        if ($event['event_type'] === 'world.building.repaired' && !isset($payload['activity']['node_id'])) return;
        $type = self::EVENTS[$event['event_type']];
        $user = (int)$event['user_id'];
        $locks = new Locks($this->db);
        $locks->owners([$user]);
        $preference = (new Query())->from('notification_preference')->where(['user_id' => $user, 'notification_type' => $type, 'channel' => 'in_app'])->one($this->db);
        if ($preference && !(bool)$preference['enabled']) return;
        $identity = ['user_id' => $user, 'source_event_id' => $event['id'], 'notification_type' => $type];
        if ((new Query())->from('game_notification')->where($identity)->exists($this->db)) return;
        // A notification survives ownership changes; avoid persisting a private node link.
        // Legacy NOT NULL columns. Wording is resolved from the linked event on read.
        $private = in_array($type, ['absence', 'autonomy'], true);
        if ($type === 'autonomy' && $this->alreadyAsked($locks, $event, $payload)) return;
        $extra = $type === 'absence' && isset($payload['period_id'], $this->db->getTableSchema('game_notification')->columns['absence_period_id'])
            ? ['absence_period_id' => (int)$payload['period_id']] : [];
        $this->db->createCommand()->insert('game_notification', $identity + $extra + [
            'title' => $private ? ($type === 'absence' ? 'Пока вас не было' : 'Персонажу нужна помощь') : '',
            'body' => $private ? $payload['body'] : '', 'created_at' => time(),
        ])->execute();
        if ($private) {
            (new WorldActivity($this->db))->inboxChanged($user);
            return;
        }
        $id = (int)$this->db->getLastInsertID();
        (new WorldActivity($this->db))->append((string)$event['id'], 'personal', [
            'version' => 1, 'type' => 'notification.created', 'server_time' => time(), 'notification_id' => $id,
            'unread_count' => (int)(new Query())->from('game_notification')->where(['user_id' => $user, 'read_at' => null])->count('*', $this->db),
        ], $user);
    }
    private function constructionBadge(int $user, string $event, string $title): void
    {
        $muted = (new Query())->from('notification_preference')->where(['user_id'=>$user,
            'channel'=>'in_app', 'notification_type'=>'progression', 'enabled'=>0])->exists($this->db);
        if ($muted) return;
        $this->db->createCommand()->insert('game_notification', [
            'user_id'=>$user, 'notification_type'=>'progression', 'source_event_id'=>$event,
            'title'=>$title, 'body'=>'Строительство завершено. Вы получили достижение в профиле.',
            'created_at'=>time(),
        ])->execute();
        // One construction can notify multiple users. Each private wake-up has its own source.
        (new WorldActivity($this->db))->inboxChanged($user);
    }

    private function alreadyAsked(Locks $locks, array $event, array $payload): bool
    {
        $user = (int)$event['user_id'];
        $at = (int)$event['created_at'];
        $since = $payload['absent_since'] ?? null;
        $until = null;
        if ($this->db->getTableSchema('world_absence')) {
            $returns = (new Query())->from('world_absence')->where(['user_id' => $user]);
            // Older outbox events carry no departure time. Recover their interval from recorded returns.
            $since ??= (int)(clone $returns)->andWhere(['<', 'ended_at', $at])->max('ended_at', $this->db);
            $until = $returns->andWhere(['>=', 'ended_at', $at])->min('ended_at', $this->db);
        }
        // A worker may deliver yesterday's event after today's. Compare source times, not delivery times.
        $sources = (new Query())->select('id')->from('game_outbox')
            ->where(['user_id' => $user, 'event_type' => $event['event_type']])
            ->andWhere(['>', 'created_at', (int)$since]);
        if ($until !== null && $until !== false) $sources->andWhere(['<=', 'created_at', (int)$until]);
        return $locks->row('game_notification', [
            'user_id' => $user, 'notification_type' => 'autonomy', 'body' => $payload['body'], 'source_event_id' => $sources,
        ]) !== null;
    }

    public function preferences(int $user): array
    {
        $this->flags->requireFlag('world_read'); $items = [];
        foreach (array_unique(self::EVENTS) as $type) {
            $row = (new Query())->from('notification_preference')->where(['user_id' => $user, 'notification_type' => $type, 'channel' => 'in_app'])->one($this->db);
            $items[] = ['type' => $type, 'channel' => 'in_app', 'enabled' => $row ? (bool)$row['enabled'] : true, 'quiet_start_minute' => $row && $row['quiet_start_minute'] !== null ? (int)$row['quiet_start_minute'] : null, 'quiet_end_minute' => $row && $row['quiet_end_minute'] !== null ? (int)$row['quiet_end_minute'] : null, 'timezone' => $row ? $row['timezone'] : 'Europe/Moscow', 'revision' => $row ? (int)$row['revision'] : 0];
        }
        return ['items' => $items, 'quiet_hours_behavior' => 'stored_for_future_push_channels;in_app_messages_remain_visible'];
    }
    public function configure(int $user, array $input): array
    {
        $type = $input['type'] ?? null; $start = $input['quiet_start_minute'] ?? null; $end = $input['quiet_end_minute'] ?? null;
        if (!in_array($type, array_unique(self::EVENTS), true) || ($input['channel'] ?? null) !== 'in_app' || !is_bool($input['enabled'] ?? null)
            || !is_int($input['expected_revision'] ?? null) || $input['expected_revision'] < 0 || !is_string($input['timezone'] ?? null) || !in_array($input['timezone'], \DateTimeZone::listIdentifiers(), true)
            || (($start !== null || $end !== null) && (!is_int($start) || !is_int($end) || $start < 0 || $end < 0 || $start > 1439 || $end > 1439 || $start === $end))) throw new GameError('INVALID_NOTIFICATION_PREFERENCE', 'Проверьте тип уведомления, часовой пояс и время тишины.', 422);
        $this->flags->requireFlag('world_read');
        return $this->db->transaction(function () use ($user, $input, $type, $start, $end) {
            (new Locks($this->db))->owners([$user]);
            $where = ['user_id' => $user, 'notification_type' => $type, 'channel' => 'in_app'];
            $old = (new Query())->from('notification_preference')->where($where)->one($this->db);
            $values = ['enabled' => $input['enabled'], 'quiet_start_minute' => $start, 'quiet_end_minute' => $end, 'timezone' => $input['timezone']];
            $same = $old && (bool)$old['enabled'] === $values['enabled'] && $old['timezone'] === $values['timezone'] && ($old['quiet_start_minute'] === null ? null : (int)$old['quiet_start_minute']) === $start && ($old['quiet_end_minute'] === null ? null : (int)$old['quiet_end_minute']) === $end;
            if ($same) return $this->preferences($user);
            if (($old ? (int)$old['revision'] : 0) !== $input['expected_revision']) throw new GameError('REVISION_CHANGED', 'Настройки изменились. Обновите страницу.');
            if ($old) {
                if ($this->db->createCommand()->update('notification_preference', $values + ['revision' => new Expression('[[revision]]+1')], $where)->execute() !== 1) throw new \RuntimeException('Notification preference update failed.');
            } else $this->db->createCommand()->insert('notification_preference', $where + $values)->execute();
            return $this->preferences($user);
        });
    }
}
