<?php
namespace common\modules\world\support;

use yii\db\Connection;

/** A wake-up hint only. The gateway always reads committed, authorized state. */
final class RealtimeWake
{
    public static function afterCommit(Connection $db, bool $ground = false, int $movement = 0): void
    {
        $finish = static function ($event) use ($db, &$finish, $ground, $movement) {
            $db->off(Connection::EVENT_COMMIT_TRANSACTION, $finish);
            $db->off(Connection::EVENT_ROLLBACK_TRANSACTION, $finish);
            if ($event->name !== Connection::EVENT_COMMIT_TRANSACTION) return;
            $port = (int)(getenv('WORLD_SOCKET_PORT') ?: 5275);
            if ($port < 1 || $port > 65535 || !function_exists('stream_socket_client')) return;
            $host = getenv('WORLD_SOCKET_WAKE_HOST') ?: (is_file('/.dockerenv') ? 'world-socket' : '127.0.0.1');
            $socket = @stream_socket_client("udp://$host:$port", $errno, $error, 0.05);
            if ($socket) { @fwrite($socket, $movement ? 'walk:'.$movement : ($ground ? 'ground' : 'changed')); fclose($socket); }
        };
        $db->on(Connection::EVENT_COMMIT_TRANSACTION, $finish);
        $db->on(Connection::EVENT_ROLLBACK_TRANSACTION, $finish);
    }
}
