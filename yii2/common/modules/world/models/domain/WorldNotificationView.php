<?php
namespace common\modules\world\models\domain;

use yii\db\Query;
use yii\db\Connection;
use common\modules\world\support\GameError;
use common\modules\world\support\ListPage;

/** Read-side copy for the private inbox. Older notices may have their own wording. */
final class WorldNotificationView
{
    private const DEFAULT_TEXT = ['Событие мира', 'Появилось новое уведомление.'];
    private const TEXT = [
        'world.construction.finished' => ['Строительство завершено', 'Постройка готова к использованию.'],
        'world.building.repaired' => ['Ремонт завершён', 'Прочность объекта восстановлена.'],
        'world.crop.harvested' => ['Урожай собран', 'Урожай помещён в инвентарь.'],
        'production.completed' => ['Производство завершено', 'Заказ завершён. Результат доступен в карточке производства.'],
        'npc.training.finished' => ['Обучение завершено', 'Работник закончил обучение.'],
        'world.quest.claimed' => ['Награда получена', 'Награда за задание выдана.'],
        'world.profession.level-up' => ['Уровень повышен', 'Доступны условия нового уровня профессии.'],
    ];

    public static function forUser(int $user, string $search = ''): Query
    {
        $query = (new Query())->select(['n.*', 'source_type' => 'e.event_type'])
            ->from(['n' => 'game_notification'])->leftJoin(['e' => 'game_outbox'], 'e.id = n.source_event_id')
            ->where(['n.user_id' => $user]);
        if ($search !== '') {
            $matching = [];
            foreach (self::TEXT as $code => $copy) {
                if (self::matches($copy, $search)) $matching[] = $code;
            }
            $rendered = ['e.event_type' => $matching];
            if (self::matches(self::DEFAULT_TEXT, $search)) {
                $rendered = ['or', $rendered, ['e.event_type' => null], ['not in', 'e.event_type', array_keys(self::TEXT)]];
            }
            $query->andWhere(['or', ['like', 'n.title', $search], ['like', 'n.body', $search],
                ['and', ['n.title' => '', 'n.body' => ''], $rendered]]);
        }
        return $query;
    }

    private static function matches(array $copy, string $search): bool
    {
        return mb_stripos($copy[0], $search) !== false || mb_stripos($copy[1], $search) !== false;
    }

    public static function page(Connection $db, int $user, int $page, string $search, string $status, string $type, callable $present): array
    {
        if ($page < 1 || $page > 1000000 || mb_strlen($search, 'UTF-8') > 120 || !in_array($status, ['all', 'read', 'unread'], true)
            || ($type !== '' && !in_array($type, WorldNotifications::EVENTS, true))) throw new GameError('INVALID_FILTER', 'Некорректный фильтр уведомлений.', 422);
        $query = self::forUser($user, $search);
        if ($status === 'unread') $query->andWhere(['n.read_at' => null]);
        if ($status === 'read') $query->andWhere(['not', ['n.read_at' => null]]);
        if ($type !== '') $query->andWhere(['n.notification_type' => $type]);
        $pagination = new ListPage($page);
        $total = (int)(clone $query)->count('*', $db);
        $rows = $query->orderBy(['n.id' => SORT_DESC])->offset($pagination->offset())->limit(ListPage::SIZE)->all($db);
        return ['items' => array_map($present, $rows), 'unread_count' => self::unreadCount($db, $user),
            '_meta' => $pagination->metadata($total), 'server_time' => time()];
    }

    public static function unreadCount(Connection $db, int $user): int
    {
        return (int)(new Query())->from('game_notification')->where(['user_id' => $user, 'read_at' => null])->count('*', $db);
    }

    public static function present(array $row): array
    {
        $title = $row['title'];
        $body = $row['body'];
        if ($title === '' && $body === '') {
            [$title, $body] = self::TEXT[$row['source_type'] ?? ''] ?? self::DEFAULT_TEXT;
        }
        return ['id' => (int)$row['id'], 'type' => $row['notification_type'], 'title' => $title, 'body' => $body,
            'created_at' => (int)$row['created_at'], 'read_at' => $row['read_at'] === null ? null : (int)$row['read_at']];
    }
}
