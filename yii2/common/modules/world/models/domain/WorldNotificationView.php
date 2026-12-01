<?php
namespace common\modules\world\models\domain;

use yii\db\Query;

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
