<?php
require __DIR__ . '/world-finds.php';

use common\modules\world\models\Node;
use common\modules\world\models\domain\{AbsencePeriods, AbsenceSummary, CharacterAutomation, EconomyRuntime, WorldActivity};
use common\services\user\UserActivity;
use yii\db\Query;

require_once $yiiRoot . '/console/world-migrations/m261201_210000_world_absence.php';
(new m261201_210000_world_absence(['db' => $db]))->up();
$tx = $db->beginTransaction();
try {
    $user = $freshUser;
    $world = EconomyRuntime::world($db);
    $key = ['user_id' => $user, 'world_id' => $world];
    $start = time() + 100;
    $end = $start + 1000;
    $summary = new AbsenceSummary($db);
    $places = new AbsencePeriods($db);
    $activity = new WorldActivity($db);
    $node = static fn($code) => (int)Node::requireOne(['code' => $code])->id;
    $city = $node('north-city');
    $neighbour = $node('npc-bot-north-site');
    $mine = $node('npc-bot-forest');
    $site = $node('npc-public-dump');
    $at = static fn($time) => $db->createCommand()->update('user', ['latest_activity' => UserActivity::date($time)], ['id' => $user])->execute();
    $db->createCommand()->delete('world_absence', $key)->execute();
    $db->createCommand()->delete('world_absence_stay', $key)->execute();
    $db->createCommand()->delete('world_presence', ['user_id' => $user])->execute();
    $at($start - 20);
    UserActivity::touch($db, $user, $start);
    economyCheck($summary->page($user)['period'] === null, 'a brief break produces no report');
    $places->depart($user, $world, $site, $start - 1, $start - 1);
    $places->depart($user, $world, $neighbour, $start + 550, $start + 570);
    $places->depart($user, $world, $city, $start + 560, $start + 580);
    $emit = static function ($node, $time, $audience = null) use ($db, $activity) {
        $context = WorldActivity::context($db, $node);
        $context['audience_user_id'] = $audience;
        $activity->consume(['activity' => $context], ['id' => bin2hex(random_bytes(16)), 'event_type' => 'world.construction.finished', 'created_at' => $time]);
    };
    $emit($site, $start + 100);
    $emit($neighbour, $start + 110);
    $emit($mine, $start + 120);
    $emit($city, $start + 130); // Parent.
    $emit($mine, $start + 140, 123); // Private to somebody else when published.
    $emit($site, $start + 555); // In transit.
    $emit($mine, $start + 575); // Interrupted before arrival.
    $emit($city, $start + 600);
    $context = WorldActivity::context($db, $site) + ['diary_user' => $user];
    $activity->consume(['activity' => $context, 'items' => []],
        ['id' => bin2hex(random_bytes(16)), 'event_type' => 'world.source.completed', 'created_at' => $start + 300]);
    $emit($site, $end + 1);
    CharacterAutomation::log($db, $world, $user, 'source_completed', $site, $start + 300,
        ['items' => ['classic-log' => 3], 'quantity' => 3, 'earned_cr' => '0.0123', 'experience' => 2]);
    CharacterAutomation::log($db, $world, $user, 'rest', $site, $start);
    UserActivity::touch($db, $user, $end);
    UserActivity::touch($db, $user, $end);
    $page = $summary->page($user);
    $id = $page['period']['id'];
    require_once $yiiRoot.'/console/world-migrations/m261202_000000_absence_notifications.php';
    $db->createCommand()->delete('game_job',['type'=>AbsenceSummary::JOB,'business_key'=>(string)$id])->execute();
    $backfill = new m261202_000000_absence_notifications(['db'=>$db]);
    $backfill->safeUp();
    $backfill->safeUp();
    $queue = new \common\modules\world\support\JobQueue($db);
    $digestJob = $queue->claim([AbsenceSummary::JOB]);
    economyCheck($digestJob && $queue->perform($digestJob, [$summary, 'notify']), 'return queues and completes a private digest');
    $events = (new Query())->from('game_outbox')->where(['event_type'=>'world.absence.summary','user_id'=>$user]);
    $digest = $events->one($db);
    $notifications = new \common\modules\world\models\domain\WorldNotifications($db,new \common\modules\world\models\domain\WorldFlags($db,$app->getModule('world')));
    $payload = json_decode($digest['payload_json'],true);
    $notifications->consume($payload,$digest);
    $notifications->consume($payload,$digest);
    $center = new \common\modules\world\models\domain\NotificationCenter($db);
    $digestItems = static fn()=>array_values(array_filter($center->listing($user,null)['items'],static fn($item)=>$item['type']==='absence'));
    $items = $digestItems();
    economyCheck(count($items)===1 && str_contains($items[0]['body'],'Завершённые работы — 1') && str_contains($items[0]['body'],'Завершённые постройки рядом — 4') && $items[0]['target'] === '/notifications/absence/'.$id, 'one compact notice contains only visible totals, even on redelivery');
    $help = ['body'=>'Проверьте запасы.'];
    $bus = new \common\modules\world\support\CommandBus($db, new \common\modules\world\models\domain\WorldFlags($db, $app->getModule('world')));
    $outbox = new \common\modules\world\support\Outbox($db);
    $alerts = (new Query())->from('game_notification')->where(['user_id'=>$user, 'notification_type'=>'autonomy', 'body'=>$help['body']]);
    $emitHelp = static function (int $at, ?int $since) use ($db, $user, $site, $bus, $help) {
        $op = CharacterAutomation::operation($db, $user, $site);
        $eventId = $bus->emit($op, $user, 'world.automation.stuck', $help + ($since === null ? [] : ['absent_since'=>$since]));
        $db->createCommand()->update('game_outbox', ['created_at'=>$at], ['id'=>$eventId])->execute();
        return $eventId;
    };
    $deliver = static fn($eventId) => $outbox->deliver(['event_id'=>$eventId, 'consumer'=>'notification'], ['notification'=>[$notifications, 'consume']]);
    $old = $emitHelp($start+650, null); // A queued request from before the release.
    $current = $emitHelp($end+650, $end);
    $deliver($current);
    $deliver($old);
    $previousNotice = (clone $alerts)->andWhere(['source_event_id'=>$old]);
    $center->read($user, (int)$previousNotice->select('id')->scalar($db));
    $deliver($emitHelp($start+700, $start));
    $deliver($emitHelp($end+700, $end));
    $deliver($old);
    economyCheck((int)$alerts->count('*',$db)===2 && $previousNotice->select('read_at')->scalar($db) !== null
        && (clone $alerts)->andWhere(['source_event_id'=>$current, 'read_at'=>null])->exists($db),
        'out-of-order deliveries and a legacy event leave one help notice per absence with independent read status');
    $center->read($user,$items[0]['id']);
    $archive = \common\modules\world\models\domain\WorldNotificationView::page($db,$user,1,'','read','absence',
        [\common\modules\world\models\domain\WorldNotificationView::class,'present']);
    economyCheck(!$digestItems() && count($archive['items'])===1, 'read digest leaves the bell and stays in the archive');
    economyCheck($page['period']['start'] === $start && $page['period']['end'] === $end && $page['total'] === 5, 'one fixed absence across tabs with only visible facts');
    $sections = array_count_values(array_column($page['items'], 'section'));
    economyCheck($sections['here'] === 2 && $sections['nearby'] === 2 && $sections['personal'] === 1, 'own place, adjacent site and its child follow the historical stay');
    $work = array_values(array_filter($page['items'], static fn($row) => $row['section'] === 'personal'))[0];
    economyCheck($work['earned_cr'] === '0.0123' && $work['experience'] === 2 && $work['items'][0]['quantity'] === 3, 'exact private output and wage');
    economyReject(static fn() => $summary->page(9001, $id), 'ABSENCE_NOT_FOUND');
    economyReject(static fn() => $summary->acknowledge(9001, $id, $page['version']), 'ABSENCE_NOT_FOUND');
    economyCheck(!$summary->page($user, $id)['period']['read'], 'reading in a second browser does not acknowledge the report');
    $summary->acknowledge($user, $id, $page['version']);
    economyCheck($summary->page($user, $id)['period']['read'], 'explicit receipt persists');
    for ($i = 1; $i <= 35; $i++) CharacterAutomation::log($db, $world, $user, 'lunch', null, $start + 450);
    $emit($mine, $start + 150);
    $summary->acknowledge($user, $id, $page['version']);
    $first = $summary->page($user, $id);
    economyCheck(!$first['period']['read'] && $first['total'] === 41 && count($first['items']) === 30, 'late facts reopen the interval and a stale receipt cannot swallow them');
    CharacterAutomation::log($db, $world, $user, 'dose', null, $start + 200);
    $second = $summary->page($user, $id, $first['next']);
    $rows = array_merge($first['items'], $second['items']);
    economyCheck($second['next'] === null && count(array_unique(array_column($rows, 'id'))) === 41 &&
        count(array_filter($rows, static fn($r) => $r['supplement'])) === 36, 'snapshot pagination covers tied timestamps once and excludes later inserts');
    $db->createCommand()->update('world_node', ['visibility' => 'private', 'owner_user_id' => 9001], ['id' => $neighbour])->execute();
    economyCheck($summary->page($user, $id)['total'] === 39, 'revoking access removes the whole neighbouring branch including its count');
    $activity->append(bin2hex(random_bytes(16)), 'personal', ['type' => 'world.item.found', 'version' => 1,
        'server_time' => $start + 200, 'node_id' => $mine, 'world_id' => $world,
        'node_name' => 'Закрытая шахта', 'actor' => null, 'items' => [['code' => 'ore', 'name' => 'Руда', 'quantity' => 1]]], $user);
    $history = $summary->page($user, $id);
    $details = array_merge($history['items'], $summary->page($user, $id, $history['next'])['items']);
    $found = array_values(array_filter($details, static fn($r) => $r['kind'] === 'world.item.found'))[0];
    economyCheck($found['event']['items'][0]['quantity'] === 1 && $found['place'] === null && $found['node_id'] === null
        && !isset($found['event']['node_name']), 'personal items remain visible without leaking a private place');
    CharacterAutomation::log($db, $world, $user, 'no_elixir', $city, $start + 560, ['home_eta' => $start + 580]);
    CharacterAutomation::log($db, $world, $user, 'no_elixir', $site, $start + 550, ['home_eta' => $start + 570]);
    $returns = array_values(array_filter($summary->page($user, $id)['items'], static fn($r) => $r['kind'] === 'no_elixir'));
    economyCheck($returns[0]['home_arrived_at'] === $start + 580 && !isset($returns[1]['home_arrived_at']), 'only an actual stay confirms arrival at lodging');
    UserActivity::touch($db, $user, $end + 1001);
    $empty = $summary->page($user);
    economyCheck($empty['older'] === $id && $summary->page($user, $id)['newer'] === $empty['period']['id'], 'previous reports remain available across returns');
    UserActivity::touch($db, $user, $end + 2002);
    $empty = $summary->page($user);
    economyCheck($empty['total'] === 0 && !$empty['period']['read'], 'empty absence can be opened and explicitly read');
    $summary->notify(['period'=>$empty['period']['id']],['owner_user_id'=>$user]);
    $summary->notify(['period'=>$id],['owner_user_id'=>9001]);
    economyCheck((int)$events->count('*',$db)===1 && !$digestItems(), 'empty periods and cross-owner jobs never create another digest');
    $summary->acknowledge($user, $empty['period']['id'], $empty['version']);
    economyCheck($summary->page($user)['period']['read'], 'empty report receipt survives a second browser');
    // A single item left at arrival is worth reporting even if nothing entered the bag.
    $when = $end + 5000;
    $db->createCommand()->update('world_node', ['visibility' => 'public'], ['id' => $neighbour])->execute();
    $db->createCommand()->insert('world_absence', $key + ['started_at' => $when - 900, 'ended_at' => $when + 1])->execute();
    $period = (int)$db->getLastInsertID();
    $before = $activity->history($user, 'personal', null)['cursor'];
    $story = ['version' => 1, 'server_time' => $when, 'node_id' => $mine, 'world_id' => $world,
        'node_name' => 'Старое название', 'actor' => null, 'items' => [['code' => 'ore', 'name' => 'Руда', 'quantity' => 1]]];
    $activity->append(bin2hex(random_bytes(16)), 'personal', ['type' => 'world.item.left'] + $story, $user);
    $summary->notify(['period' => $period], ['owner_user_id' => $user]);
    $digest = (clone $events)->orderBy(['created_at' => SORT_DESC])->all($db);
    $notice = array_values(array_filter($digest, static fn($e) => json_decode($e['payload_json'],true)['period_id'] === $period));
    economyCheck(count($notice) === 1 && $summary->page($user, $period)['total'] === 1,
        'a lone uncollected find is included in both absence report and digest');
    $payload = json_decode($notice[0]['payload_json'], true);
    for ($i = 0; $i < 2; $i++) $notifications->consume($payload, $notice[0]);
    $bells = array_values(array_filter($digestItems(), static fn($v) => $v['target'] === '/notifications/absence/'.$period));
    economyCheck(count($bells) === 1 && $bells[0]['body'] === 'Оставлено на земле из-за нехватки места — 1.',
        'redelivery creates just one bell and never counts a left item as collected');
    foreach (['world.item.found', 'world.item.lost'] as $type) {
        $activity->append(bin2hex(random_bytes(16)), 'personal', ['type' => $type] + $story, $user);
    }
    $recent = static fn($viewer) => $activity->history($viewer, 'personal', null, null, $before)['items'];
    $visible = $recent($user);
    economyCheck(count($visible) === 3 && array_column($visible, 'map_node_id') === [$mine,$mine,$mine]
        && $visible[0]['node_name'] === Node::requireOne($mine)->name && !$recent(9001),
        'all three personal outcomes use the current accessible place, never another account');
    $db->createCommand()->update('world_node', ['visibility' => 'private'], ['id' => $neighbour])->execute();
    foreach ([$recent($user), array_slice($activity->history($user, 'personal', null)['items'], 0, 3)] as $hidden) {
        economyCheck(count(array_filter($hidden, static fn($r) => array_key_exists('map_node_id', $r)
            && $r['map_node_id'] === null && $r['node_id'] === $world && $r['node_name'] === ''
            && $r['items'][0]['name'] === 'Руда')) === 3, 'revocation redacts location on initial and cursor reads, keeping the items');
    }
    echo "World absence checks passed.\n";
} finally {
    $tx->rollBack();
}
