<?php

use yii\db\Connection;
use yii\db\Query;

/** Use the migrated world fixture supplied by world-domain-regression. */
function checkNotificationApiCases(Connection $db, string $token): void
{
    // The legacy listing opens its own financial read snapshot.
    $inbox = 'v1/notifications';
    [$status, , $legacyPage] = fixtureApiRequest('GET', 'v1/world/notifications', $token);
    [$badgeStatus, , $badge] = fixtureApiRequest('GET', "$inbox/unread-count", $token);
    economyCheck($status === 200 && $badgeStatus === 200 && (array)$badge === ['unread_count' => $legacyPage->unread_count],
        'the legacy page agrees with the single-field unread badge');
    $tx = $db->beginTransaction();
    try {
        $request = static function (string $method, string $path, int $expected, array $body = [], array $headers = []) use ($token) {
            [$status, , $json] = fixtureApiRequest($method, $path, $token, [], $body, $headers);
            if ($status !== $expected) throw new RuntimeException("$method $path: expected $expected, got $status");
            return $json;
        };
        $operation = (new Query())->select('id')->from('game_operation')->scalar($db);
        if (!$operation) throw new RuntimeException('Missing world fixture operation.');
        $insertNotice = static function (int $owner) use ($db, $operation): int {
            $event = bin2hex(random_bytes(16));
            $db->createCommand()->insert('game_outbox', ['id' => $event, 'operation_id' => $operation,
                'user_id' => $owner, 'event_type' => 'world.construction.finished', 'event_version' => 1,
                'payload_json' => '{}', 'created_at' => 1])->execute();
            $db->createCommand()->insert('game_notification', ['user_id' => $owner, 'source_event_id' => $event,
                'notification_type' => 'construction', 'title' => '', 'body' => '', 'created_at' => 1])->execute();
            return (int)$db->getLastInsertID();
        };

        $before = $badge->unread_count;
        $first = $insertNotice(9001);
        $second = $insertNotice(9001);
        $batch = $insertNotice(9001);
        $foreign = $insertNotice(9002);
        $page = $request('GET', $inbox, 200);
        economyCheck(array_slice(array_column($page->items, 'id'), 0, 3) === [$batch, $second, $first]
            && $page->unread_count === $before + 3, 'inbox lists new notices in order and counts only the current player');
        $badge = $request('GET', "$inbox/unread-count", 200);
        economyCheck((array)$badge === ['unread_count' => $page->unread_count], 'the cursor page agrees with the badge after delivery');
        [$code, , $previous] = fixtureApiRequest('GET', $inbox, $token, ['cursor' => "$batch:$second"]);
        economyCheck($code === 200 && $previous->items[0]->id === $first && $previous->next_cursor === null
            && fixtureApiRequest('GET', $inbox, $token, ['cursor' => "$batch:$second", 'page' => 1])[0] === 422,
            'the inbox cursor excludes the boundary and cannot be combined with numbered pages');
        $read = $request('POST', "$inbox/$first/read", 200);
        checkApiJsonSchema($read->item, 'object id:integer type:string title:string body:string created_at:integer read_at:integer target:null', 'read notification');
        economyCheck($read->item->id === $first && $read->unread_count === $before + 2, 'reading one notice decrements the unread badge');
        economyCheck($request('POST', "$inbox/$first/read", 200) == $read, 'repeating a read preserves timestamp and badge');
        $legacy = $request('POST', "v1/world/notifications/$second/read", 200);
        economyCheck($legacy->id === $second && is_int($legacy->read_at) && $request('GET', "$inbox/unread-count", 200)->unread_count === $before + 1,
            'the world read URL and the inbox share read state');
        foreach (["$inbox/$foreign/read", "v1/world/notifications/$foreign/read"] as $path) {
            economyCheck($request('POST', $path, 404)->code === 'NOTIFICATION_NOT_FOUND', 'another player cannot mark a private notice');
        }

        $headers = ['Idempotency-Key' => 'fixture-notifications-read-all'];
        $all = $request('POST', "$inbox/read-all", 200, [], $headers);
        economyCheck($all->read_count === $before + 1 && $all->through_id === $batch && $all->unread_count === 0,
            'bulk read acknowledges precisely the current unread notices');
        $latest = $insertNotice(9001);
        economyCheck($request('POST', "$inbox/read-all", 200, [], $headers) == $all, 'bulk retry returns the original receipt');
        $page = $request('GET', $inbox, 200);
        economyCheck($page->items[0]->id === $latest && $page->items[0]->read_at === null && $page->unread_count === 1,
            'a later notification survives a retried bulk read');
        $foreignUnread = (new Query())->from('game_notification')->where(['id' => $foreign, 'user_id' => 9002, 'read_at' => null])->exists($db);
        economyCheck($foreignUnread, 'individual and bulk reads preserve the other player’s notice');

        $url = 'v1/world/notification-preferences';
        $preference = static function ($json) {
            foreach ($json->items as $pref) {
                if ($pref->type === 'construction' && $pref->channel === 'in_app') return $pref;
            }
            throw new RuntimeException('Missing construction preference');
        };
        $before = $preference($request('GET', $url, 200));
        $body = ['type' => 'construction', 'channel' => 'in_app', 'enabled' => !$before->enabled,
            'expected_revision' => $before->revision, 'timezone' => 'Europe/Moscow', 'quiet_start_minute' => 1380, 'quiet_end_minute' => 360];
        $saved = $preference($request('POST', $url, 200, $body));
        economyCheck($saved->revision === $before->revision + 1 && $saved->enabled === $body['enabled']
            && $saved->quiet_start_minute === 1380 && $saved->quiet_end_minute === 360 && $saved->timezone === 'Europe/Moscow',
            'preferences persist overnight quiet hours and advance the revision');
        economyCheck($preference($request('POST', $url, 200, $body)) == $saved, 'repeating the same preference does not advance its revision');
        $body['enabled'] = !$saved->enabled;
        economyCheck($request('POST', $url, 409, $body)->code === 'REVISION_CHANGED' && $preference($request('GET', $url, 200)) == $saved,
            'a conflicting stale preference cannot overwrite the saved revision');
    } finally {
        $tx->rollBack();
    }
}
