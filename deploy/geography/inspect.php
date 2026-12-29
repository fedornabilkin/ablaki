<?php
/** Aggregate validation only. The runner also sets PGOPTIONS before opening PHP. */
defined('YII_DEBUG') or define('YII_DEBUG',false);
define('YII_ENABLE_ERROR_HANDLER',false);
define('YII_ENV','prod');
set_exception_handler(static function (Throwable $e): void {
    $guard = $e instanceof LogicException && preg_match('/^country\.[a-z_]+$/D',$e->getMessage()) ? $e->getMessage() : 'unavailable';
    echo json_encode(['guard'=>$guard]),"\n";
    exit(1);
});
$root = '/web/yii2';
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
require $root.'/common/config/bootstrap.php';
require $root.'/console/config/bootstrap.php';
$config = productionDatabaseConfig(yii\helpers\ArrayHelper::merge(
    require $root.'/common/config/main.php',getLocalConfig($root.'/common/config/main-local.php'),
    require $root.'/console/config/main.php',getLocalConfig($root.'/console/config/main-local.php')
));
$db = Yii::createObject($config['components']['db']);
$app = new yii\console\Application(['id'=>'geography-check','basePath'=>$root.'/console','components'=>['db'=>$db]]);
$app->setModule('user',['class'=>dektrium\user\Module::class]);
$app->setModule('world',['class'=>common\modules\world\Module::class]);
if (!class_exists(CountryTransfer::class,false)) require __DIR__.'/CountryTransfer.php';
$db->createCommand('SET default_transaction_read_only=on')->execute();
$report = $db->createCommand("SELECT (current_setting('transaction_read_only')='on')::int AS read_only,
    (current_setting('server_version_num')::int/10000=16)::int AS pg16,
    (current_database()='ablaki_production')::int AS expected_db")->queryOne();
if (array_sum($report)!==3) throw new LogicException('country.connection');
$plan = [];
unset($plan['preview'],$plan['debited_cr'],$plan['issued_cr'],$plan['credited_cr']);
$report += $db->createCommand("SELECT
    count(*) FILTER(WHERE node_type='REGION' AND map_width=5 AND map_height=5 AND map_origin_x=-2 AND map_origin_y=-2) standard_regions,
    count(*) FILTER(WHERE node_type='SETTLEMENT') towns,
    count(*) FILTER(WHERE node_type='SETTLEMENT' AND map_width=5 AND map_height=5 AND map_origin_x=-2 AND map_origin_y=-2) standard_towns,
    count(*) FILTER(WHERE plot_kind='campsite' AND map_width=5 AND map_height=5 AND map_origin_x=-2 AND map_origin_y=-2) standard_camps
    FROM world_node WHERE root_id=(SELECT active_world_id FROM world_registry WHERE id=1) AND status='active'")->queryOne();
$report += $db->createCommand(<<<'SQL'
WITH w AS (SELECT active_world_id AS id FROM world_registry WHERE id=1),
towns AS (SELECT n.id,n.code,n.plot_limit,a.id acct FROM w JOIN world_node n ON n.root_id=w.id
 JOIN economy_subject s ON s.node_id=n.id JOIN economy_account a ON a.subject_id=s.id AND a.role='budget' AND a.currency='Cr'
 WHERE n.status='active' AND n.node_type='SETTLEMENT'),
contrib AS (SELECT t.code,sum(e.amount) paid FROM towns t JOIN economy_transfer e ON t.acct=e.destination_account_id WHERE e.kind='personal_investment' GROUP BY t.code)
SELECT (SELECT count(*) FROM towns) accounts,
 (SELECT count(*) FROM towns WHERE plot_limit=64) normal_size,
 (SELECT count(*) FROM towns WHERE code IN ('north-city','north-village','south-city','south-village')) codes,
 (SELECT count(*) FROM towns WHERE plot_limit IS NULL OR plot_limit<=0) no_limit,
 (SELECT count(*) FROM towns WHERE code IN ('north-city','north-village','south-city','south-village') AND plot_limit=64) matched,
 (SELECT sum(plot_limit) FROM towns) capacity,
 (SELECT count(*) FROM contrib WHERE code='north-city' AND paid=560) reference_matches,
 (SELECT count(*) FROM contrib WHERE paid>0) funded_towns,
 (SELECT count(*) FROM contrib WHERE paid>0 AND code='north-city') north_reference,
 (SELECT count(*) FROM towns WHERE plot_limit IS NULL) missing_capacity,
 (SELECT count(*) FROM towns WHERE plot_limit=0) zero_capacity,
 (SELECT count(*) FROM w JOIN world_node t ON t.root_id=w.id WHERE t.node_type='SETTLEMENT' AND t.status='active' AND t.owner_user_id=(SELECT bot_user_id FROM world_npc_policy WHERE world_id=w.id AND enabled=1)) npc_towns,
 (SELECT coalesce(sum(e.amount)*10000,0)::bigint FROM towns t JOIN economy_transfer e ON t.acct=e.destination_account_id JOIN world_npc_policy p ON p.bot_user_id=e.source_user_id AND p.enabled=1 JOIN w ON w.id=p.world_id WHERE e.kind='personal_investment') npc_seed_units,
 (SELECT count(*) FROM towns t JOIN economy_transfer e ON t.acct=e.destination_account_id WHERE e.kind='personal_investment') investment_count,
 (SELECT count(*) FROM towns t JOIN economy_transfer e ON t.acct=e.destination_account_id JOIN world_npc_policy p ON p.bot_user_id=e.source_user_id AND p.enabled=1 JOIN w ON w.id=p.world_id WHERE e.kind='personal_investment') npc_investment_count,
 (SELECT COUNT(*) FROM w JOIN world_node n ON n.root_id=w.id JOIN world_template t ON t.id=n.template_id WHERE n.node_type='SETTLEMENT' AND (t.defaults_json::jsonb->>'plot_limit')='64') template64,
 (SELECT count(*) FROM contrib WHERE paid=560) reference_amounts,
 (SELECT count(*) FROM towns t JOIN contrib c ON c.code=t.code WHERE c.paid=560 AND t.plot_limit=64) comparable,
 (SELECT count(*) FROM w JOIN world_node r ON r.parent_id=w.id JOIN world_node n ON n.parent_id=r.id WHERE n.status='active' AND r.node_type='REGION' AND n.node_type='SETTLEMENT') direct_towns,
 (SELECT count(*) FROM w JOIN world_node n ON n.root_id=w.id WHERE n.status='active' AND n.node_type='SETTLEMENT' AND n.plot_limit=64) all_standard_size,
 (SELECT sum(n.plot_limit) FROM w JOIN world_node n ON n.root_id=w.id WHERE n.status='active' AND n.node_type='SETTLEMENT') all_capacity,
 (SELECT count(*) FROM world_node WHERE code='ablakia') conflict,
 (SELECT count(*) FROM w JOIN world_node n ON n.parent_id=w.id WHERE abs(n.position_x)<=2 AND abs(n.position_y)<=2) central_regions,
 (SELECT count(*) FROM w JOIN world_map_cell m ON m.parent_id=w.id WHERE m.x=0 AND m.y=0 AND (state<>'open' OR price>0)) centre_blocked,
 (SELECT count(*) FROM w JOIN world_npc_policy p ON p.world_id=w.id JOIN persone u ON u.user_id=p.bot_user_id WHERE u.credit>=0 AND p.enabled=1) wallet,
 (SELECT count(*) FROM economy_registry WHERE id=1 AND wallet_ready IS TRUE) exact_wallet
SQL)->queryOne();
echo json_encode(array_map('intval',$report+$plan),JSON_THROW_ON_ERROR),"\n";
