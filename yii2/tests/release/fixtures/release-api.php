<?php
/** CLI setup for the database shared with the loopback HTTP fixture. */
$fixture = getenv('ABLAKIN_HTTP_FIXTURE');
if (PHP_SAPI !== 'cli' || !$fixture || !is_file($fixture . '/http-fixture')) {
    throw new RuntimeException('An isolated API fixture is required.');
}
$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';
require $root . '/common/config/bootstrap.php';
$app = new yii\console\Application([
    'id' => 'release-api-test', 'basePath' => $root, 'runtimePath' => $fixture,
    'controllerNamespace' => 'console\controllers',
    'components' => ['db' => require __DIR__ . '/http-fixture-db.php'],
    'modules' => ['world' => ['class' => common\modules\world\Module::class]],
]);
$db = $app->db;
switch ($argv[1] ?? '') {
    case 'http-user':
        $db->createCommand()->createTable('user', ['id' => 'integer PRIMARY KEY', 'auth_key' => 'text', 'email' => 'text',
            'confirmed_at' => 'integer', 'blocked_at' => 'integer', 'latest_activity' => 'timestamp',
            'last_login_at' => 'integer'])->execute();
        $db->createCommand()->insert('user', ['id' => 1, 'auth_key' => 'http-fixture-member', 'confirmed_at' => 1])->execute();
        break;
    case 'prepare':
        if (!$db->getTableSchema('user')) {
            $db->createCommand()->createTable('user', ['id' => 'integer NOT NULL PRIMARY KEY'])->execute();
        }
        break;
    case 'ground-release':
        require_once $root . '/console/controllers/DiscardUpgrade.php';
        $guard = \console\controllers\DiscardUpgrade::class;
        $run = fn() => $guard::run($db, [$guard::VERSION]);
        $before = fn() => !$db->schema->getTableSchema('world_cleanup', true)
            && !$db->schema->getTableSchema('world_ground_item', true)->getColumn('voluntary')
            && !(new yii\db\Query())->from('migration')->exists($db);
        $lock = Yii::createObject(fixtureDatabase());
        $open = $lock->beginTransaction();
        $lock->createCommand('SELECT * FROM world_ground_item')->queryAll();
        try {
            $run();
            throw new RuntimeException('Contended upgrade proceeded.');
        } catch (yii\db\Exception $e) {
            if ($e->getCode() !== '55P03' && ($e->errorInfo[0] ?? '') !== '55P03') throw $e;
        } finally {
            $open->rollBack();
        }
        if (!$before()) throw new RuntimeException('Lock timeout left changes.');
        fixtureTrigger($db, 'no_new_version', 'INSERT', 'migration', null);
        try {
            $run();
            throw new RuntimeException('Skipped history accepted.');
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'History update failed.') throw $e;
        } finally {
            dropFixtureTrigger($db, 'no_new_version', 'migration');
        }
        if (!$before() || !$run()) throw new RuntimeException('Atomic DDL retry failed.');
        // An open tab can still use the old column list. Native drops opt in explicitly.
        $db->createCommand()->insert('world_ground_item',['inventory_id'=>18,'node_id'=>1])->execute();
        $db->createCommand()->insert('world_ground_item',['inventory_id'=>19,'node_id'=>1,'voluntary'=>1])->execute();
        if ($guard::run($db, [])) throw new RuntimeException('Repeated DDL.');
        echo json_encode((new yii\db\Query())->select('voluntary')->from('world_ground_item')->orderBy('inventory_id')->column($db));
        break;
    case 'old-canteen':
        $db->createCommand('CREATE TABLE craft_inventory (id INTEGER PRIMARY KEY, item_quantity INTEGER)')->execute();
        $db->createCommand()->insert('craft_inventory',['id'=>1,'item_quantity'=>3])->execute();
        break;
    case 'read-estate':
        echo json_encode([(int)(new yii\db\Query())->from('world_estate_receipt')->count('*',$db)]);
        break;
    case 'read-aid':
        echo json_encode([(int)(new yii\db\Query())->from('world_aid_choice')->count('*',$db),
            (int)(new yii\db\Query())->from('world_aid_entry')->count('*',$db)]);
        break;
    case 'read-freight':
        echo json_encode([(int)(new yii\db\Query())->from('world_pantry_trip')->count('*',$db),
            (int)(new yii\db\Query())->from('world_pantry_fare')->count('*',$db)]);
        break;
    case 'read-cargo':
        echo json_encode((int)(new yii\db\Query())->from('world_drying_cargo')->count('*',$db));
        break;
    case 'read-reserve':
        echo json_encode([(int)(new yii\db\Query())->from('world_reserve_entry')->count('*',$db),
            (int)(new yii\db\Query())->from('world_reserve_pair')->count('*',$db)]);
        break;
    case 'read-pantry':
        echo json_encode([(int)(new yii\db\Query())->from('craft_inventory')->sum('item_quantity',$db),
            (int)(new yii\db\Query())->from('world_pantry_job')->count('*',$db),
            (int)(new yii\db\Query())->from('world_pantry_input')->count('*',$db),
            (int)(new yii\db\Query())->from('world_pantry_portion')->count('*',$db)]);
        break;
    case 'read-paid-roots':
        echo json_encode((int)(new yii\db\Query())->from('world_paid_root_unit')->count('*',$db));
        break;
    case 'read-haul':
        echo json_encode((int)(new yii\db\Query())->from('world_canteen_trip')->count('*',$db));
        break;
    case 'read-canteen':
        echo json_encode([(int)(new yii\db\Query())->from('craft_inventory')->sum('item_quantity',$db),
            (int)(new yii\db\Query())->from('world_canteen_lot')->count('*',$db)]);
        break;
    case 'old-walk':
        $db->createCommand('CREATE TABLE world_presence (user_id INTEGER PRIMARY KEY, node_id INTEGER NOT NULL, revision INTEGER, walk_arrives_at BIGINT, walk_to_x_mm BIGINT)')->execute();
        $db->createCommand()->insert('world_presence', ['user_id'=>17, 'node_id'=>1, 'revision'=>9, 'walk_arrives_at'=>2100000000, 'walk_to_x_mm'=>-8000])->execute();
        break;
    case 'read-walk':
        echo json_encode((new yii\db\Query())->from('world_presence')->one($db));
        break;
    case 'old-ground':
        $db->createCommand('CREATE TABLE world_ground_item (inventory_id INTEGER PRIMARY KEY, node_id INTEGER NOT NULL)')->execute();
        $db->createCommand()->insert('world_ground_item', ['inventory_id'=>17, 'node_id'=>1])->execute();
        break;
    case 'read-ground':
        echo json_encode((new yii\db\Query())->from('world_ground_item')->one($db));
        break;
    case 'square-world':
        require __DIR__ . '/city-square.php';
        break;
    case 'hide-square-city':
        $db->createCommand()->update('world_node', ['visibility' => 'private'], ['code' => 'north-city'])->execute();
        break;
    case 'city-terrain':
        echo json_encode((new yii\db\Query())->select(['id', 'code', 'position_x', 'position_y', 'terrain_v1'])
            ->from('world_node')->where(['node_type' => 'SETTLEMENT'])->orderBy('id')->all($db), JSON_THROW_ON_ERROR);
        break;
    case 'square-placements':
        $template = common\modules\world\models\NodeTemplate::requireOne(['code' => 'city-square']);
        $result = [];
        foreach (common\modules\world\models\Node::find()->where(['node_type' => ['SETTLEMENT', 'PLOT']])->orderBy('id')->all() as $node) {
            $result[$node->code] = ['id' => (int)$node->id, 'permitted' => $template->permits($node)];
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
        break;
    case 'contest-admin':
        // Minimal pre-upgrade catalog and contest columns read by the admin page.
        $db->createCommand()->createTable('craft_item', ['code' => 'varchar(80)', 'name' => 'varchar(80)',
            'active' => 'integer', 'stack_size' => 'integer', 'storage_kind' => 'varchar(20)'])->execute();
        $db->createCommand()->createTable('referral_contest', ['id' => 'integer PRIMARY KEY', 'week' => 'varchar(10)',
            'title' => 'varchar(120)', 'starts_at' => 'integer', 'ends_at' => 'integer', 'closed_at' => 'integer',
            'fund_json' => 'text'])->execute();
        break;
    case 'register-bot':
        (new common\services\auth\TelegramSettings($db))->registerBot('1234', 'release_test_bot');
        break;
    case 'history':
        // Creation must succeed: a status probe must not create migration history.
        $db->createCommand()->createTable('migration', ['version' => 'varchar(180) PRIMARY KEY', 'apply_time' => 'integer'])->execute();
        foreach (array_slice($argv, 2) as $version) {
            $db->createCommand()->insert('migration', ['version' => $version, 'apply_time' => 1])->execute();
        }
        break;
    case 'mark-applied':
        $db->createCommand()->insert('migration', ['version' => $argv[2], 'apply_time' => 1])->execute();
        break;
    case 'migrate':
        foreach (array_slice($argv, 2) as $name) {
            if (!preg_match('/^m\d{6}_\d{6}_\w+$/D', $name)) throw new InvalidArgumentException('Invalid migration name.');
            $path = $root . '/console/migrations/' . $name . '.php';
            if (!is_file($path)) $path = $root . '/console/world-migrations/' . $name . '.php';
            require_once $path;
            if ((new $name(['db' => $db]))->up() === false) throw new RuntimeException("Migration $name failed.");
        }
        break;
    case 'world':
        // Minimal pre-upgrade world with a public node at hierarchy level one.
        $db->createCommand('CREATE TABLE craft_meta (id INTEGER PRIMARY KEY)')->execute();
        $db->createCommand()->insert('craft_meta', ['id' => 1])->execute();
        $db->createCommand('ALTER TABLE world_node ADD COLUMN hierarchy_level INTEGER')->execute();
        $db->createCommand()->insert('world_node', ['id' => 1, 'root_id' => 1, 'code' => 'world-test',
            'slug' => 'world', 'node_type' => 'WORLD', 'name' => 'Тестовый мир', 'hierarchy_level' => 1,
            'created_at' => 1, 'updated_at' => 1])->execute();
        $db->createCommand()->insert('world_node_closure', ['ancestor_id' => 1, 'descendant_id' => 1, 'distance' => 0])->execute();
        $db->createCommand()->update('world_registry', ['active_world_id' => 1, 'world_read' => 1,
            'schema_version' => common\modules\world\models\domain\WorldFlags::SCHEMA_VERSION], ['id' => 1])->execute();
        break;
    case 'event':
        $db->transaction(static function () use ($db, $argv) {
            $op = bin2hex(random_bytes(16));
            $db->createCommand()->insert('game_operation', ['id' => $op, 'type' => 'release.fixture', 'created_at' => time()])->execute();
            common\modules\world\models\domain\WorldActivity::record($db, $op, null, 1, 'world.mining.completed', [], null, $argv[2]);
        });
        break;
    case 'pilot-member':
        $db->createCommand()->insert('world_membership', ['user_id'=>1, 'world_id'=>1, 'starter_site_id'=>1,
            'joined_at'=>time()-86400, 'grace_until'=>time()])->execute();
        break;
    case 'pilot-peer':
        $db->createCommand()->insert('user', ['id'=>2, 'auth_key'=>'pilot-peer', 'confirmed_at'=>1])->execute();
        $db->createCommand()->insert('world_membership', ['user_id'=>2, 'world_id'=>1, 'starter_site_id'=>1,
            'joined_at'=>time()-86400, 'grace_until'=>time()])->execute();
        break;
    case 'pilot-since':
        echo json_encode(common\modules\world\models\domain\PlayerDays::coverage($db), JSON_THROW_ON_ERROR);
        break;
    case 'pilot-days':
        echo json_encode((new yii\db\Query())->select(['kind','first_at','action'])->from('world_player_day')
            ->where(['world_id'=>1, 'user_id'=>(int)($argv[2] ?? 1)])->orderBy('kind')->all($db), JSON_THROW_ON_ERROR);
        break;
    case 'claim-and-exit':
        $outbox = new common\modules\world\support\Outbox($db);
        $outbox->dispatch(['world.mining.completed'=>['world.activity.v1']]);
        $lease = (new common\modules\world\support\JobQueue($db))->claim(['outbox.delivery']);
        if (!$lease) throw new RuntimeException('Missing delivery lease');
        echo $lease['id'];
        break;
    case 'expire-lease':
        $db->createCommand()->update('game_job', ['lease_until'=>time()-1],
            ['id'=>(int)$argv[2], 'status'=>'running', 'type'=>'outbox.delivery'])->execute();
        break;
    case 'delivery-status':
        echo json_encode((new yii\db\Query())->select(['status','attempts','fencing_token'])->from('game_job')
            ->where(['id'=>(int)$argv[2]])->one($db), JSON_THROW_ON_ERROR);
        break;
    case 'worker':
        exit($app->runAction('world-worker/run', [10, 0]));
    case 'status':
        exit($app->runAction('release/migration-status', array_slice($argv, 2)));
    default:
        throw new InvalidArgumentException('Unknown release fixture command.');
}
