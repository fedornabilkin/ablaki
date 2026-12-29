<?php
/** Read-only production preflight; no application actions or credential output. */
defined('YII_DEBUG') or define('YII_DEBUG', false);
defined('YII_ENV') or define('YII_ENV', 'prod');
set_exception_handler(static function (Throwable $error): void {
    fwrite(STDERR, 'Production preflight failed: ' . get_class($error) . "\n"); exit(1);
});
$root = '/web/yii2';
require $root . '/vendor/autoload.php';
require $root . '/vendor/yiisoft/yii2/Yii.php';
require $root . '/common/config/bootstrap.php';
require $root . '/console/config/bootstrap.php';
$config = yii\helpers\ArrayHelper::merge(
    require $root . '/common/config/main.php', getLocalConfig($root . '/common/config/main-local.php'),
    require $root . '/console/config/main.php', getLocalConfig($root . '/console/config/main-local.php')
);
$config = productionDatabaseConfig($config);
$db = Yii::createObject($config['components']['db']);
if (!$db instanceof yii\db\Connection || $db->driverName !== 'pgsql') throw new RuntimeException('Unexpected database driver.');
$db->open();
$db->createCommand('SET default_transaction_read_only=on')->execute();
$db->createCommand('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY')->execute();
try {
    $db->createCommand("SET LOCAL lock_timeout='500ms'")->execute();
    $db->createCommand("SET LOCAL statement_timeout='5s'")->execute();
    $db->createCommand("SET LOCAL idle_in_transaction_session_timeout='15s'")->execute();
    $report = $db->createCommand("SELECT (current_setting('transaction_read_only')='on')::int AS read_only,
        (current_setting('server_version_num')::int/10000=16)::int AS pg16,
        (current_database()='ablaki_production')::int AS expected_db")->queryOne();
    if (array_sum($report) !== 3) throw new RuntimeException();
    $history = $db->createCommand('SELECT version FROM {{%migration}}')->queryColumn();
    $old = array_map(static fn($f) => basename($f, '.php'), glob($root.'/console/world-migrations/m*.php'));
    if (!$old) throw new RuntimeException();
    $report['missing_prior_migrations'] = count(array_diff($old, $history));
    $report['already_applied'] = count(array_intersect($history, ['m261222_060000_world_player_days',
        'm261228_200000_world_terrain', 'm261229_080000_camp_survey']));
    $report += $db->createCommand(<<<'SQL'
WITH w AS (SELECT n.* FROM world_registry z JOIN world_node n ON n.id=z.active_world_id WHERE z.id=1 AND n.code='ablaki'),
p AS (SELECT p.bot_user_id FROM world_npc_policy p JOIN w ON w.id=p.world_id JOIN "user" u ON u.id=p.bot_user_id WHERE enabled=1 AND u.username='bot'),
n AS (SELECT a.* FROM world_node a JOIN w ON a.root_id=w.id),
r AS (SELECT n.*,floor((position_x+2)/5.0)::int AS cx,floor((position_y+2)/5.0)::int AS cy FROM n WHERE node_type='REGION' AND status='active'),
d AS (SELECT n.* FROM n JOIN world_node_closure c ON c.descendant_id=n.id JOIN r ON r.id=c.ancestor_id)
SELECT (SELECT count(*) FROM p) AS bot,
 (SELECT count(*) FROM w WHERE owner_user_id=(SELECT bot_user_id FROM p)) AS bot_world,
 (SELECT count(*) FROM n) AS nodes,
 (SELECT count(*) FROM n WHERE parent_id=(SELECT id FROM w) AND status<>'archived') AS branches,
 (SELECT count(*) FROM n WHERE node_type='COUNTRY') AS countries,
 (SELECT count(*) FROM r) AS regions,
 (SELECT count(*) FROM r JOIN w ON r.parent_id=w.id WHERE r.code IN ('north','south') AND r.footprint_json IS NULL
 AND r.owner_user_id=(SELECT bot_user_id FROM p) AND r.visibility='public' AND r.depth=1 AND r.hierarchy_level=2) AS standard_regions,
 (SELECT count(*) FROM d) AS descendants,
 (SELECT max(depth) FROM d) AS max_depth,
 (SELECT count(*) FROM d WHERE plot_kind='campsite' AND status='active') AS camps,
 (SELECT count(*) FROM r WHERE cx=0 AND cy=0) AS central_regions,
 (SELECT count(DISTINCT (cx,cy)) FROM r) AS distinct_country_slots,
 (SELECT count(*) FROM r,w WHERE cx NOT BETWEEN w.map_origin_x AND w.map_origin_x+w.map_width-1 OR cy NOT BETWEEN w.map_origin_y AND w.map_origin_y+w.map_height-1) AS outside_world,
 (SELECT count(*) FROM r JOIN world_map_cell m ON m.parent_id=r.parent_id AND m.x=r.position_x AND m.y=r.position_y WHERE m.state='open') AS open_original,
 (SELECT count(*) FROM r JOIN world_map_cell m ON m.parent_id=r.parent_id AND m.x=r.cx AND m.y=r.cy AND m.state<>'open') AS protected_target,
 (SELECT count(*) FROM r JOIN economy_subject s ON s.node_id=r.id JOIN economy_parent_rule e ON e.subject_id=s.id JOIN economy_parent_history h ON h.id=e.history_id JOIN economy_subject f ON f.id=h.parent_subject_id WHERE f.node_id=(SELECT id FROM w)) AS financial_world,
 (SELECT count(*) FROM world_template WHERE code='country') AS templates,
 (SELECT count(*) FROM world_node WHERE code IN ('severia','yuzhnorechye')) AS code_conflicts,
 (SELECT count(*) FROM world_map_cell WHERE price>0 AND state='open') AS paid_cells,
 (SELECT count(*) FROM world_presence WHERE walk_arrives_at>extract(epoch FROM now())) AS pending_walks,
 (SELECT count(*) FROM world_map_cell m JOIN d ON m.parent_id=d.id) AS cells
SQL)->queryOne();
} finally { $db->createCommand('ROLLBACK')->execute(); }
echo json_encode(array_map('intval',$report), JSON_THROW_ON_ERROR),"\n";
