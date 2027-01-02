<?php
namespace console\controllers;

use Yii;
use yii\db\Query;
use yii\db\Transaction;

/** Explicit checks and additive updates for established checkouts; never resets data. */
class ReleaseController extends \yii\console\Controller
{
    private function context(): void
    {
        if (getenv('WORLD_TEST_SETUP') !== 'confirmed-test-checkout' || getenv('WORLD_TEST_MODE') !== '1') {
            throw new \RuntimeException('Test release context is required.');
        }
    }

    private function testGeographyContext(): void
    {
        $this->context();
        $db = Yii::$app->db;
        if (getenv('WORLD_INSTALL') !== 'confirmed-world-install' || realpath(Yii::getAlias('@app')) !== '/web/yii2/console'
            || $db->driverName !== 'pgsql' || !$db->createCommand("SELECT current_database() NOT IN ('postgres','ablaki_production')
                AND current_user <> 'ablaki_app' AND current_setting('server_version_num')::int/10000=16
                AND current_setting('data_directory')='/data/postgres/pgdata'
                AND to_regclass('ablaki_cutover.receipt') IS NULL AND NOT pg_is_in_recovery()")->queryScalar()) {
            throw new \RuntimeException('Verified test PostgreSQL 16 checkout required.');
        }
    }

    /** Test checkout only. Never run as an application startup or production migration. */
    public function actionTestCountryCapital(): int
    {
        $this->testGeographyContext();
        $this->output(['country_capital'=>(new \common\modules\world\models\domain\TestCountryCapital(Yii::$app->db))->run()]);
        return 0;
    }

    public function actionTestCanteenLots(): int
    {
        return $this->testFoodSchema('m270101_160000_canteen_lots', ['world_canteen_lot'=>'sale_op','world_canteen_freight'=>'source_transfer']);
    }

    public function actionTestCanteenTrip(): int
    {
        return $this->testFoodSchema('m270101_170000_canteen_trip', [
            'world_canteen_lot'=>'sale_op','world_canteen_freight'=>'source_transfer','world_canteen_trip'=>'active_inventory',
        ]);
    }

    public function actionTestSpace(): int
    {
        $this->testGeographyContext();
        $db = Yii::$app->db;
        $version = 'm270102_181000_world_space_v1';
        require_once dirname(__DIR__).'/world-migrations/'.$version.'.php';
        $applied = $db->transaction(function () use ($db, $version) {
            $db->createCommand("SET LOCAL lock_timeout='2s'")->execute();
            $db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
            $db->createCommand('SELECT pg_advisory_xact_lock(270102,181000)')->queryScalar();
            $pending = $this->pending();
            if ($pending && $pending !== [$version]) throw new \RuntimeException('Unexpected spatial migration list.');
            if ($pending) {
                (new $version(['db'=>$db,'compact'=>true]))->safeUp();
                $db->createCommand()->insert('{{%migration}}', ['version'=>$version,'apply_time'=>time()])->execute();
            }
            $db->createCommand('SELECT node_id, levels, x_mm, z_mm FROM world_space_v1 WHERE 1=0')->queryAll();
            return (bool)$pending;
        });
        $this->output(['space_schema'=>true,'applied'=>$applied]);
        return 0;
    }

    public function actionTestEstate(): int
    {
        return $this->testFoodSchema('m270102_030000_estate_receipts', [
            'world_estate_receipt'=>'ready_at','world_build'=>'job_kind','world_aid_entry'=>'need',
        ]);
    }

    public function actionTestAid(): int
    {
        return $this->testFoodSchema('m270102_020000_district_aid', [
            'world_aid_choice'=>'after_transfer', 'world_aid_entry'=>'need','world_canteen_lot'=>'transfer_id',
        ]);
    }

    public function actionTestFreight(): int
    {
        return $this->testFoodSchema('m270102_010000_district_freight', [
            'world_pantry_portion'=>'sale_op', 'world_pantry_trip'=>'active_carrier',
            'world_pantry_fare'=>'active_portion',
        ]);
    }

    public function actionTestCargo(): int
    {
        return $this->testFoodSchema('m270101_210000_drying_cargo', [
            'world_paid_root_unit'=>'active_inventory', 'world_pantry_input'=>'root_id',
            'world_drying_cargo'=>'active_root',
        ]);
    }

    public function actionTestReserve(): int
    {
        return $this->testFoodSchema('m270101_200000_canteen_reserve', [
            'world_paid_root_unit'=>'active_inventory', 'world_pantry_input'=>'root_id',
            'world_reserve_entry'=>'commitment','world_reserve_pair'=>'closed_op',
        ]);
    }

    public function actionTestPantry(): int
    {
        return $this->testFoodSchema(['m270101_180000_paid_root_units','m270101_190000_dry_pantry'], [
            'world_paid_root_unit'=>'active_inventory', 'world_pantry_job'=>'allowance',
            'world_pantry_input'=>'root_id', 'world_pantry_portion'=>'sale_op',
        ]);
    }

    private function testFoodSchema(string|array $versions, array $expected): int
    {
        $this->testGeographyContext();
        $db = Yii::$app->db;
        $pending = $this->pending();
        $versions=(array)$versions;
        if ($pending !== array_values(array_intersect($versions, $pending))) throw new \RuntimeException('Unexpected canteen migration list.');
        foreach ($versions as $version) require_once dirname(__DIR__).'/world-migrations/'.$version.'.php';
        $db->transaction(function () use ($db, $pending, $expected) {
            $db->createCommand("SET LOCAL lock_timeout='2s'")->execute();
            $db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
            foreach ($pending as $version) {
                (new $version(['db'=>$db,'compact'=>true]))->safeUp();
                $db->createCommand()->insert('{{%migration}}', ['version'=>$version,'apply_time'=>time()])->execute();
            }
            foreach ($expected as $table=>$key) {
                if (!$db->schema->getTableSchema($table,true)?->getColumn($key)) {
                    throw new \RuntimeException('Missing canteen schema.');
                }
            }
        });
        $this->output(['canteen_schema'=>true,'applied'=>(bool)$pending]);
        return 0;
    }

    public function actionTestWalkPath(): int
    {
        $this->testGeographyContext();
        $db = Yii::$app->db;
        $version = 'm261231_120000_walk_path';
        $pending = $this->pending();
        if ($db->driverName !== 'pgsql' || ($pending && $pending !== [$version])) {
            throw new \RuntimeException('Unexpected migration list for walk upgrade.');
        }
        require_once dirname(__DIR__).'/world-migrations/'.$version.'.php';
        $db->transaction(function () use ($db, $pending, $version) {
            $db->createCommand("SET LOCAL lock_timeout='2s'")->execute();
            $db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
            if ($pending) {
                $db->createCommand('LOCK TABLE world_presence IN ACCESS EXCLUSIVE MODE')->execute();
                $migration = new \m261231_120000_walk_path(['db'=>$db, 'compact'=>true]);
                $migration->safeUp();
                $db->createCommand()->insert('{{%migration}}', ['version'=>$version,'apply_time'=>time()])->execute();
            }
            if (!$db->schema->getTableSchema('world_presence',true)?->getColumn('walk_path_json')?->allowNull) {
                throw new \RuntimeException('Unexpected walk schema.');
            }
        });
        $this->output(['walk_schema'=>true, 'applied'=>(bool)$pending]);
        return 0;
    }

    public function actionTestDiscard(): int
    {
        $this->testGeographyContext();
        $db = Yii::$app->db;
        $version = 'm261230_191000_voluntary_discard';
        $pending = $this->pending();
        if ($db->driverName !== 'pgsql' || ($pending && $pending !== [$version])) {
            throw new \RuntimeException('Unexpected migration list for ground upgrade.');
        }
        require_once dirname(__DIR__).'/world-migrations/'.$version.'.php';
        $db->transaction(function () use ($db, $pending, $version) {
            $db->createCommand("SET LOCAL lock_timeout='2s'")->execute();
            $db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
            if ($pending) {
                $db->createCommand('LOCK TABLE world_ground_item IN ACCESS EXCLUSIVE MODE')->execute();
                $migration = new \m261230_191000_voluntary_discard(['db'=>$db, 'compact'=>true]);
                $migration->safeUp();
                $db->createCommand()->insert('{{%migration}}', ['version'=>$version,'apply_time'=>time()])->execute();
            }
            if (!$db->schema->getTableSchema('world_ground_item',true)->getColumn('voluntary')?->allowNull
                || !$db->schema->getTableSchema('world_cleanup',true)?->getColumn('cargo_json')) {
                throw new \RuntimeException('Unexpected ground schema.');
            }
        });
        $this->output(['discard_schema'=>true, 'applied'=>(bool)$pending]);
        return 0;
    }

    public function actionTestCampSurvey(): int
    {
        $this->testGeographyContext();
        $update = new \common\modules\world\models\domain\TestCampSurveyUpdate(Yii::$app->db);
        $this->output(['camp_survey' => $update->run($this->pending())]);
        return 0;
    }

    public function actionTestTerrain(): int
    {
        $this->testGeographyContext();
        $this->output(['terrain_v2' => (new \common\modules\world\models\domain\TestTerrainRefresh(Yii::$app->db))->run()]);
        return 0;
    }

    /** Explicitly restricted to the test checkout. Production requires a separately approved release. */
    public function actionTestSurveyGrants(string $mode = 'preview'): int
    {
        $this->testGeographyContext();
        if (!in_array($mode, ['preview', 'apply'], true) || $this->pending()) {
            throw new \RuntimeException('Check the installed schema and survey mode.');
        }
        $backfill = new \common\modules\world\models\domain\CampSurveyBackfill(Yii::$app->db);
        $preview = $backfill->run();
        $this->output(['survey_preview' => $preview]);
        if ($mode === 'apply') {
            $this->output(['survey_applied' => $backfill->run(true)]);
            $check = $backfill->run();
            $this->output(['survey_verified' => $check]);
            if ($check['parent_updates'] || $check['real_updates']) throw new \RuntimeException('Unfinished survey grants.');
        }
        return 0;
    }

    public function actionTestInteriors(string $mode = 'preview'): int
    {
        $this->testGeographyContext();
        if (!in_array($mode, ['preview','apply'], true) || $this->pending()) {
            throw new \RuntimeException('Check the installed schema and interior mode.');
        }
        $grant = new \common\modules\world\models\domain\CampInteriorGrants(Yii::$app->db);
        $this->output(['interiors_preview'=>$grant->run()]);
        if ($mode === 'apply') {
            $this->output(['interiors_applied'=>$grant->run(true)]);
            $check = $grant->run();
            $this->output(['interiors_verified'=>$check]);
            if ($check['changed']) throw new \RuntimeException('Unfinished interior grants.');
        }
        return 0;
    }

    public function actionTestGeography(): int
    {
        $this->testGeographyContext();
        $db = Yii::$app->db;
        $this->output(['test_geography'=>(new \common\modules\world\models\domain\TestWorldGeography($db))->run()]);
        return 0;
    }

    /** Not part of world-update. Only run from a separately approved, pinned release. */
    public function actionAtlas(string $mode = 'preview', string $expected = ''): int
    {
        $db = Yii::$app->db;
        $sha = (string)getenv('ATLAS_RELEASE_SHA');
        if (!preg_match('/^[a-f0-9]{40}$/D',$sha) || getenv('ATLAS_RELEASE_APPROVAL') !== "production-$mode-$sha"
            || getenv('WORLD_TEST_MODE') || PHP_SAPI !== 'cli' || $db->driverName !== 'pgsql'
            || $db->createCommand('SELECT current_database()')->queryScalar() !== 'ablaki_production'
            || !$db->createCommand('SELECT completed FROM ablaki_cutover.receipt WHERE id=1')->queryScalar()
            || (int)$db->createCommand('SHOW server_version_num')->queryScalar() >= 170000
            || getenv('ATLAS_RELEASE_SOURCE') !== hash_file('sha256',Yii::getAlias('@common/modules/world/models/domain/AtlasRollout.php'))) {
            throw new \RuntimeException('Expected an explicitly approved atlas release.');
        }
        $this->output((new \common\modules\world\models\domain\AtlasRollout($db))->run($mode,$expected));
        return 0;
    }

    private function output(array $result): void
    {
        $this->stdout(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }

    private function world(): bool
    {
        return class_exists(\common\modules\world\models\domain\WorldFlags::class);
    }

    private function pending(array $additional = []): array
    {
        $db = Yii::$app->db;
        $done = $db->schema->getTableSchema('{{%migration}}') ? (new Query())->select('version')->from('{{%migration}}')->column($db) : [];
        // Match the existing additive deployment installers. Historical migrations
        // outside this contract are not replayed by a routine world release.
        $required = ['m260924_120000_user_activity', 'm260920_190000_extend_classic_craft',
            'm260921_100000_craft_credit_switch', 'm260924_160000_craft_storage', 'm260926_100000_craft_repair',
            'm260926_110000_forum_privacy', 'm260930_120000_forum_theme_closed', 'm260930_130000_wall_description_approval'];
        if ($this->world()) foreach (glob(Yii::getAlias('@console/world-migrations/m*.php')) as $file) $required[] = basename($file, '.php');
        return array_values(array_diff(array_unique(array_merge($required, $additional)), $done));
    }

    /** Read the installed history after all release installers have finished. */
    public function actionMigrationStatus(string $additional = ''): int
    {
        $required = $additional === '' ? [] : explode(',', $additional);
        foreach (glob(Yii::getAlias('@console/migrations/m*_telegram_*.php')) as $file) {
            $required[] = basename($file, '.php');
        }
        $pending = $this->pending($required);
        $db = Yii::$app->db;
        $major = $db->driverName === 'pgsql' ? intdiv((int)$db->createCommand('SHOW server_version_num')->queryScalar(), 10000) : null;
        $this->output(['pending_migrations' => $pending, 'php' => PHP_VERSION, 'yii' => Yii::getVersion(), 'postgresql_major' => $major]);
        return $pending ? 2 : 0;
    }

    public function actionTestState(): int
    {
        $this->context();
        $state = ['ready' => false, 'php' => PHP_VERSION, 'world' => $this->world()];
        try {
            $db = Yii::$app->db;
            $db->createCommand('SELECT 1')->queryScalar();
            $state['pending_migrations'] = $this->pending();
            $ready = PHP_VERSION === '8.3.36' && !$state['pending_migrations'];
            if ($state['world']) {
                $flags = new \common\modules\world\models\domain\WorldFlags($db, Yii::$app->getModule('world'));
                $capabilities = $flags->capabilities();
                $storage = (new \common\modules\world\modules\craft\models\domain\StorageRollout($db))->status();
                $wallet = (new \common\modules\world\modules\economy\models\domain\WalletRollout($db))->status();
                $profile = \common\modules\world\models\domain\EconomyRuntime::current($db);
                $state += ['schema' => \common\modules\world\models\domain\WorldFlags::SCHEMA_VERSION, 'profile' => $profile ? (int)$profile['version'] : null,
                    'flags' => $capabilities, 'storage' => $storage['phase'] ?? null, 'wallet_ready' => $wallet['wallet_ready'] ?? false];
                foreach (['schema_ready', 'world_read', 'world_write', 'storage_v2', 'economy_tick'] as $flag) $ready = $ready && !empty($capabilities[$flag]);
                $ready = $ready && ($storage['phase'] ?? null) === 'active' && $wallet['wallet_ready'] && $profile !== null;
                $npc = new \common\modules\world\models\domain\NpcInfrastructure($db);
                $state['npc_ready'] = $npc->ready(); $ready = $ready && $state['npc_ready'];
            }
            $state['ready'] = $ready;
        } catch (\Throwable $error) {
            $state['reason'] = 'Database or installation is not ready';
        }
        $this->output($state);
        return $state['ready'] ? 0 : 2;
    }

    public function actionTestInstall(): int
    {
        $this->context();
        putenv('WORLD_INSTALL=confirmed-world-install');
        putenv('USER_ACTIVITY_INSTALL=confirmed-test-checkout');
        putenv('CRAFT_TEST_INSTALL=confirmed-test-checkout');
        putenv('FORUM_INSTALL=confirmed-test-checkout');
        foreach (['activity-setup/install', 'craft-setup/install-test', 'forum-setup/install'] as $action) {
            $exit = Yii::$app->runAction($action);
            if ($exit !== 0) return $exit;
        }
        return $this->world() ? Yii::$app->runAction('world-setup/test-ready') : 0;
    }

    public function actionTestNpc(string $author = 'fedornabilkin'): int
    {
        $this->context();
        if (!$this->world()) return 0;
        $user = (new Query())->select('id')->from('user')->where(['username' => $author])->scalar(Yii::$app->db);
        if (!$user) throw new \RuntimeException('NPC setup requires an existing administrator.');
        $db = Yii::$app->db;
        $npc = new \common\modules\world\models\domain\NpcInfrastructure($db);
        $result = $npc->install((int)$user);
        if (isset(\common\modules\world\models\domain\EconomyRuntime::current($db)['raw_profile']['market'])) {
            $city = (int)$npc->policy()['city_node_id'];
            $node = \common\modules\world\models\domain\NpcMarket::at($city, true)->one($db);
            if ($node) {
                $reader = new \common\modules\world\models\domain\WorldQuery($db, new \common\modules\world\models\domain\WorldAccessPolicy(0));
                $market = $reader->node((int)$node['node_id']);
                if ($market['parent_id'] !== $city || !in_array('market', $market['extensions'], true)) {
                    throw new \RuntimeException('Open market missing from the public city map.');
                }
                $result['market_node_id'] = (int)$node['node_id'];
            }
        }
        $this->output($result);
        return 0;
    }

    public function actionTestWorker(int $limit = 200): int
    {
        $this->context();
        try { return Yii::$app->runAction('world-worker/run', [$limit]); }
        catch (\Throwable $error) {
            // No environment, arguments, SQL body or stack trace in release logs.
            $this->output(['worker_ready' => false, 'error' => get_class($error),
                'reason' => mb_substr(preg_split('/\R/u', $error->getMessage())[0], 0, 700), 'file' => basename($error->getFile()), 'line' => $error->getLine()]);
            return 2;
        }
    }

    private function protectedState(): string
    {
        $db = Yii::$app->db;
        $state = [];
        foreach (['persone' => ['id', 'credit'], 'economy_account' => ['id', 'amount', 'reserved'], 'world_starter_reserve' => ['id', 'payout_cr', 'commitment_id'],
            'world_build' => ['id', 'node_id', 'status', 'labor_budget', 'required_seconds', 'worked_seconds'], 'craft_inventory' => ['id', 'item_id', 'item_quantity', 'storage_id']] as $table => $columns) {
            if ($db->schema->getTableSchema($table)) $state[$table] = (new Query())->select($columns)->from($table)->orderBy('id')->all($db);
        }
        return json_encode($state, JSON_THROW_ON_ERROR);
    }

    /** Existing worlds only: no seed, inventory backfill, wallet conversion or flag changes. */
    public function actionWorldUpdate(int $publishProfile = 0, string $author = ''): int
    {
        if (getenv('WORLD_RELEASE') === 'confirmed-test-checkout') {
            $this->context();
        } else {
            $directory = \common\services\user\FinancialMaintenance::directory();
            if (getenv('WORLD_RELEASE') !== 'confirmed-production-checkout'
                || realpath(Yii::getAlias('@app')) !== '/web/yii2/console'
                || !\common\services\user\FinancialMaintenance::paused()) {
                throw new \RuntimeException('Paused production release context is required.');
            }
            $probe = fopen($directory . '/writers.lock', 'r');
            if (!$probe || flock($probe, LOCK_SH | LOCK_NB)) throw new \RuntimeException('External exclusive writer lease is required.');
            fclose($probe);
            $db = Yii::$app->db;
            if ($db->driverName === 'pgsql' &&
                $db->createCommand('SELECT current_database()')->queryScalar() === 'ablaki_production' &&
                $db->createCommand('SELECT completed FROM ablaki_cutover.receipt WHERE id=1')->queryScalar()) {
                $db->createCommand("SET lock_timeout='60s'")->execute();
                $locked = $db->createCommand('SELECT pg_try_advisory_lock(7260927, 120402)')->queryScalar();
                $unlock = 'SELECT pg_advisory_unlock(7260927, 120402)';
            } elseif ($db->driverName === 'mysql' && $db->createCommand('SELECT DATABASE()')->queryScalar() === 'ablaki') {
                $db->createCommand('SET SESSION lock_wait_timeout=60')->execute();
                $db->createCommand('SET SESSION innodb_lock_wait_timeout=60')->execute();
                $locked = $db->createCommand("SELECT GET_LOCK('ablaki.world.release', 0)")->queryScalar();
                $unlock = "SELECT RELEASE_LOCK('ablaki.world.release')";
            } else {
                throw new \RuntimeException('Unexpected production database.');
            }
            if (!in_array($locked, [true, 't', '1', 1], true)) {
                throw new \RuntimeException('Another world release is still running.');
            }
            register_shutdown_function(static function () use ($db, $unlock): void {
                try { $db->createCommand($unlock)->queryScalar(); } catch (\Throwable $ignored) {}
            });
        }
        if (!in_array($publishProfile, [0, 1], true)) throw new \InvalidArgumentException('Use 0 or 1.');
        $db = Yii::$app->db;
        if (!(new Query())->from('world_registry')->where(['id' => 1])->exists($db)
            || !\common\modules\world\models\domain\EconomyRuntime::current($db)) {
            throw new \RuntimeException('An already installed world and published profile are required.');
        }
        $user = $this->publicationAuthor($author);
        $issues = (new \common\modules\world\support\WorldSchemaAudit($db))->installationIssues();
        if ($issues) throw new \RuntimeException(implode('; ', $issues));
        $before = $this->protectedState();
        $migrate = new \yii\console\controllers\MigrateController('world-release-migration', Yii::$app,
            ['migrationPath' => '@console/world-migrations', 'migrationNamespaces' => [], 'interactive' => false]);
        $exit = $migrate->runAction('up');
        if ($exit !== 0) return $exit;
        $db->schema->refresh();
        \common\modules\world\models\RegistryConfiguration::installed();
        $result = ['changed' => false, 'admin_profile_preserved' => true];
        if ($publishProfile) {
            $current = \common\modules\world\models\domain\EconomyRuntime::current($db);
            $profile = \common\modules\world\models\domain\EconomyProfile::forRelease($current['raw_profile']);
            $publisher = new \common\modules\world\models\domain\EconomyProfilePublisher($db);
            $preview = $publisher->preview($profile);
            $result = $publisher->publish($profile, $preview['digest'], (int)$user,
                'Production release: approved construction pacing, NPC market and rewards');
        }
        if (getenv('WORLD_RELEASE') === 'confirmed-test-checkout') {
            $result['pilot_funding'] = (new \common\modules\world\models\domain\PilotFunding($db))->snapshot();
            $root = \common\modules\world\models\Registry::worldId();
            $reader = new \common\modules\world\models\domain\WorldQuery($db, new \common\modules\world\models\domain\WorldAccessPolicy($user));
            $tree = (new \common\modules\world\modules\economy\models\domain\FinanceReadSnapshot($db))->run(fn() => $reader->snapshot($root));
            if ($tree['id'] !== $root || !$tree['children_loaded'] || !isset($tree['map']['cells'])) {
                throw new \RuntimeException('World root or its map is incomplete.');
            }
        }
        if ($before !== $this->protectedState()) throw new \RuntimeException('Release changed protected gameplay state. Keep operations paused for inspection.');
        if ($this->pending()) throw new \RuntimeException('Required migrations remain pending.');
        $this->output($result + ['world_ready' => true, 'protected_state_preserved' => true, 'money_created_cr' => '0.0000']);
        return 0;
    }

    private function publicationAuthor(string $username): int
    {
        // Match the original production activation: attribute publication to the
        // sole existing administrator, never to a hard-coded test account.
        $query = (new Query())->select('id')->from('user')
            ->where(['or', ['blocked_at' => null], ['blocked_at' => 0]]);
        if ($username !== '') $query->andWhere(['username' => $username]);
        else {
            // Yii RBAC stores user_id as a string; user.id is numeric (PostgreSQL
            // does not implicitly compare these types inside an IN subquery).
            $assigned = (new Query())->select('user_id')->distinct()->from('auth_assignment')->column(Yii::$app->db);
            $query->andWhere(['id' => array_map('intval', $assigned)]);
        }
        $administrators = [];
        foreach ($query->column(Yii::$app->db) as $candidate) {
            if (Yii::$app->authManager->checkAccess((int)$candidate, 'p-admin')) $administrators[] = (int)$candidate;
        }
        if (count($administrators) !== 1) throw new \RuntimeException('Select one existing active p-admin publication author explicitly.');
        return $administrators[0];
    }

    public function actionTestProfile(int $apply = 0, string $author = 'fedornabilkin'): int
    {
        $this->context();
        if (!in_array($apply, [0, 1], true)) throw new \InvalidArgumentException('Use 0 or 1.');
        if (!$this->world()) { $this->output(['world' => false]); return 0; }
        $db = Yii::$app->db;
        $current = \common\modules\world\models\domain\EconomyRuntime::current($db);
        \common\modules\world\modules\progression\models\domain\WorldAchievements::installTestDefault($db);
        $profile = \common\modules\world\models\domain\EconomyProfile::forRelease($current['raw_profile'] ?? null);
        $publisher = new \common\modules\world\models\domain\EconomyProfilePublisher($db);
        $preview = $publisher->preview($profile);
        if ($preview['already_current']) { $this->output(['profile' => $preview['current_version'], 'changed' => false]); return 0; }
        $current = \common\modules\world\models\domain\EconomyRuntime::current($db);
        if (!$apply && $current !== null) { $this->output(['profile' => $current['version'], 'admin_profile_preserved' => true]); return 0; }
        $user = (new Query())->select('id')->from('user')->where(['username' => $author])->scalar($db);
        if (!$user || !Yii::$app->authManager->checkAccess((int)$user, 'p-admin')) throw new \RuntimeException('Profile publication requires an existing p-admin author.');
        $result = $db->transaction(function () use ($db, $publisher, $profile, $user) {
            $before = $this->protectedState();
            $preview = $publisher->preview($profile);
            $result = $publisher->publish($profile, $preview['digest'], (int)$user, 'Automatic test release: bundled profile changed; no credit issuance');
            if ($before !== $this->protectedState()) throw new \RuntimeException('Profile changed protected gameplay state.');
            return $result;
        }, $db->driverName === 'sqlite' ? Transaction::SERIALIZABLE : Transaction::REPEATABLE_READ);
        $this->output($result + ['money_created_cr' => '0.0000', 'protected_state_preserved' => true]);
        return 0;
    }
}
