<?php

use common\modules\world\models\domain\WorldNotificationView;

require dirname(__DIR__, 2) . '/common/modules/world/models/domain/WorldNotificationView.php';

$row = ['id' => '18', 'notification_type' => 'construction', 'source_type' => 'world.construction.finished',
    'created_at' => '23', 'read_at' => null, 'title' => '', 'body' => ''];
$notice = WorldNotificationView::present($row);
if ($notice !== ['id' => 18, 'type' => 'construction', 'title' => 'Строительство завершено',
    'body' => 'Постройка готова к использованию.', 'created_at' => 23, 'read_at' => null]) {
    throw new RuntimeException('An unread construction notice must have typed fields and its event-specific text.');
}
foreach ([['', 'Только текст'], ['Только заголовок', '']] as [$title, $body]) {
    $old = WorldNotificationView::present(array_replace($row, ['title' => $title, 'body' => $body, 'read_at' => '31']));
    if ($old['title'] !== $title || $old['body'] !== $body || $old['read_at'] !== 31) {
        throw new RuntimeException('Partially populated historical notices must preserve both original fields.');
    }
}
echo "PASS notification copy, nullable timestamps and legacy records\n";
