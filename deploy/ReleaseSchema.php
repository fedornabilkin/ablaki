<?php
use yii\db\{Connection, Query};

/** The reviewed two-file upgrade only. Run before any new application process. */
final class ReleaseSchema
{
    private const CHANNEL = 'm261231_080000_telegram_channel';
    private const WALK = 'm261231_120000_walk_path';
    private const FILES = [
        self::CHANNEL => ['migrations', '44335af08fe3942c9ab096efd5f2153538a624253010967b6b620a7f3adfedc4'],
        self::WALK => ['world-migrations', 'a5034ea134357a4d54bc6a7704ae3a8192e39e36cbd2f34eb0432a480224e554'],
    ];

    private static function requireState(bool $pass): void
    {
        if (!$pass) throw new RuntimeException('Unexpected release schema. Stop before switching code.');
    }

    private static function channelTables(): array
    {
        $config = ['revision'=>'int4','version'=>'int4','enabled'=>'bool','channel_id'=>'varchar(17)',
            'url'=>'varchar(128)','items_json'=>'text'];
        $identity = ['user_id'=>'int4','identity_hash'=>'varchar(64)','version'=>'int4',
            'revision'=>'int4','channel_id'=>'varchar(17)','bot_id'=>'varchar(16)'];
        return [
            'telegram_campaign'=>[['id'=>'int4','retry_at'=>'int4'] + $config, ['id']],
            'telegram_campaign_log'=>[$config + ['actor_id'=>'int4','created_at'=>'int4'], ['revision']],
            'telegram_channel_check'=>[$identity + ['identity_id'=>'int4','binding_revision'=>'int4',
                'proof'=>'varchar(32)','expires_at'=>'int4'], ['user_id']],
            'telegram_channel_receipt'=>[$identity + ['operation_id'=>'varchar(64)','items_json'=>'text',
                'created_at'=>'int4'], ['version','user_id']],
        ];
    }

    private static function check(Connection $db, string $version, bool $present): void
    {
        if ($version === self::WALK) {
            $table = $db->schema->getTableSchema('world_presence', true);
            $col = $table?->getColumn('walk_path_json');
            self::requireState($table?->getColumn('walk_arrives_at') && ($present
                ? $col?->allowNull && $col->dbType === 'text' && $col->defaultValue === null
                : $col === null));
            return;
        }
        foreach (self::channelTables() as $name=>[$expected, $key]) {
            $table = $db->schema->getTableSchema($name, true);
            if (!$present) { self::requireState($table === null); continue; }
            // Yii lists PK members by physical column order on PostgreSQL.
            $primary = $table?->primaryKey ?? [];
            sort($primary); sort($key);
            self::requireState($primary === $key && count($table->columns) === count($expected));
            foreach ($expected as $field=>$type) {
                $c = $table->getColumn($field);
                self::requireState($c && !$c->allowNull && ($c->dbType === 'varchar' ? "varchar($c->size)" : $c->dbType) === $type);
            }
        }
        if (!$present) return;
        $unique = array_values($db->schema->findUniqueIndexes($db->schema->getTableSchema('telegram_channel_receipt')));
        self::requireState(in_array(['operation_id'],$unique,true) && in_array(['version','identity_hash'],$unique,true));
        $campaign = (new Query())->from('telegram_campaign');
        self::requireState((int)$campaign->count('*',$db) === 1 && $campaign->where([
            'id'=>1, 'enabled'=>false, 'revision'=>0, 'version'=>0, 'channel_id'=>'', 'url'=>'',
            'items_json'=>'{}', 'retry_at'=>0,
        ])->exists($db));
    }

    public static function run(Connection $db, string $yii, bool $apply): array
    {
        self::requireState($db->driverName === 'pgsql' && (int)$db->createCommand(
            'SELECT current_setting(\'server_version_num\')::integer / 10000')->queryScalar() === 16);
        $previous = array_merge(glob("$yii/console/world-migrations/m*.php"), glob("$yii/console/migrations/m*telegram*.php"));
        $required = array_diff(array_map(fn($p)=>basename($p,'.php'), $previous),array_keys(self::FILES));
        self::requireState(count($required) === 93);
        foreach (self::FILES as $version=>[$dir,$sha]) {
            $file = "$yii/console/$dir/$version.php";
            self::requireState(hash_file('sha256', $file) === $sha);
            require_once $file;
        }
        $done = [];
        foreach (self::FILES as $version=>$_) {
            $done[$version] = $db->transaction(static function () use ($db,$apply,$version,$required) {
                if (!$apply) $db->createCommand('SET TRANSACTION READ ONLY')->execute();
                $db->createCommand("SET LOCAL lock_timeout='1s'")->execute();
                $db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
                if ($apply) $db->createCommand('LOCK TABLE {{%migration}} IN SHARE ROW EXCLUSIVE MODE')->execute();
                $history = (new Query())->select('version')->from('{{%migration}}')->column($db);
                self::requireState(!array_diff($required,$history));
                $present = in_array($version,$history,true);
                if ($version === self::CHANNEL) {
                    $walk = in_array(self::WALK,$history,true);
                    self::requireState($present || !$walk);
                    self::check($db,self::WALK,$walk);
                }
                self::check($db, $version, $present);
                if ($present) return false;
                self::requireState($apply);
                (new $version(['db'=>$db,'compact'=>true]))->safeUp();
                self::check($db, $version, true);
                self::requireState($db->createCommand()->insert('{{%migration}}', [
                    'version'=>$version, 'apply_time'=>time(),
                ])->execute() === 1);
                return true;
            });
        }
        return $done;
    }
}
