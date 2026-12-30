<?php
namespace console\controllers;

use yii\db\Connection;
use yii\db\Query;

/** A single additive change. No setup, reclassification of old lots or world jobs. */
final class DiscardUpgrade
{
    public const VERSION = 'm261230_191000_voluntary_discard';

    public static function run(Connection $db, array $pending): bool
    {
        $file = dirname(__DIR__) . '/world-migrations/' . self::VERSION . '.php';
        if ($db->driverName !== 'pgsql' || ($pending && $pending !== [self::VERSION])
            || hash_file('sha256', $file) !== '83e78e8354dabcc104c05f46152fdeaf1a83718993472f88550eaa454e7ccf40') {
            throw new \RuntimeException('Expected only the checked ground migration.');
        }
        require_once $file;
        return $db->transaction(static function () use ($db, $pending): bool {
            $db->createCommand("SET LOCAL lock_timeout='1500ms'")->execute();
            $db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
            $db->createCommand('LOCK TABLE {{%migration}} IN SHARE ROW EXCLUSIVE MODE')->execute();
            $history = (new Query())->from('{{%migration}}')->where(['version' => self::VERSION]);
            if ($history->exists($db) === (bool)$pending) {
                throw new \RuntimeException('Migration history changed. Retry from a fresh read.');
            }
            if ($pending) {
                $db->createCommand('LOCK TABLE world_ground_item IN ACCESS EXCLUSIVE MODE')->execute();
                if ($db->schema->getTableSchema('world_ground_item', true)->getColumn('voluntary')
                    || $db->schema->getTableSchema('world_cleanup', true)) {
                    throw new \RuntimeException('Unrecorded schema found. Review before continuing.');
                }
                (new \m261230_191000_voluntary_discard(['db' => $db, 'compact' => true]))->safeUp();
                if ($db->createCommand()->insert('{{%migration}}', ['version' => self::VERSION, 'apply_time' => time()])->execute() !== 1) {
                    throw new \RuntimeException('History update failed.');
                }
            }
            $intent = $db->schema->getTableSchema('world_ground_item', true)->getColumn('voluntary');
            $tasks = $db->schema->getTableSchema('world_cleanup', true);
            if (!$intent?->allowNull || $intent->type !== 'smallint' || $intent->defaultValue !== null
                || !$tasks || $tasks->primaryKey !== ['user_id'] || !$history->exists($db)
                || !in_array(['lot_id'], array_values($db->schema->findUniqueIndexes($tasks)), true)) {
                throw new \RuntimeException('Unexpected ground schema.');
            }
            foreach (['user_id'=>'integer','lot_id'=>'bigint','expires_at'=>'integer','city_id'=>'bigint','cargo_json'=>'text'] as $name=>$type) {
                $column = $tasks->getColumn($name);
                if ($column?->type !== $type || $column->allowNull !== in_array($name, ['cargo_json','lot_id'], true)) {
                    throw new \RuntimeException('Invalid cleanup column.');
                }
            }
            return (bool)$pending;
        });
    }
}
