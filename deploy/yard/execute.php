<?php
use yii\db\Query;
use common\services\user\FinancialMaintenance as Maintenance;

if (PHP_SAPI!=='cli') exit(2);
define('YII_DEBUG',false);
define('YII_ENABLE_ERROR_HANDLER',false);
define('YII_ENV','prod');
umask(0077);
$phase='bootstrap';
set_exception_handler(static function (Throwable $e) use (&$phase): void {
    // No queries, IDs, logs, prices per player or connection details leave the host.
    $line=basename($e->getFile())==='Standard input code'?$e->getLine():0;
    $code=$e instanceof yii\db\Exception ? ($e->errorInfo[0]??'') : '';
    echo 'YARD_STOP ',$phase,' ',$line,' ',preg_match('/^[A-Z0-9]{5}$/D',$code)?$code:'guard',"\n";
    exit(1);
});
$root = '/web/yii2';
require $root.'/vendor/autoload.php';
require $root.'/vendor/yiisoft/yii2/Yii.php';
require $root.'/common/config/bootstrap.php';
require $root.'/console/config/bootstrap.php';
$config = productionDatabaseConfig(\yii\helpers\ArrayHelper::merge(
    require $root.'/common/config/main.php',getLocalConfig($root.'/common/config/main-local.php'),
    require $root.'/console/config/main.php',getLocalConfig($root.'/console/config/main-local.php')
));
$db = Yii::createObject($config['components']['db']);
$app = new \yii\console\Application(['id'=>'centres-check','basePath'=>$root.'/console','components'=>['db'=>$db]]);
$app->setModule('user',['class'=>\dektrium\user\Module::class]);
$app->setModule('world',['class'=>\common\modules\world\Module::class]);
$mode=getenv('YARD_MODE');
$sha=(string)getenv('YARD_SHA');
$phase='context';
if (!in_array($mode,['preview','apply','verify'],true) || getenv('PG_DB_HOST')!=='ablaki-pg-production'
    || getenv('WORLD_TEST_MODE')==='1' || getenv('WORLD_TERRITORY_DEMO')
    || $db->driverName!=='pgsql' || PHP_VERSION!=='8.3.36') throw new LogicException();
$read=$mode!=='apply';
if ($read) $db->createCommand('SET default_transaction_read_only=on')->execute();
$db->createCommand("SET statement_timeout='5s'")->execute();
$db->createCommand("SET lock_timeout='650ms'")->execute();
$db->createCommand("SET idle_in_transaction_session_timeout='15s'")->execute();
$valid=$db->createCommand("SELECT (current_database()='ablaki_production' AND current_user='ablaki_app'
    AND current_setting('server_version_num')::int/10000=16 AND NOT pg_is_in_recovery()
    AND EXISTS (SELECT 1 FROM ablaki_cutover.receipt WHERE id=1 AND completed IS NOT NULL)
    AND current_setting('transaction_read_only')=:ro)::int",[':ro'=>$read?'on':'off'])->queryScalar();
if ((int)$valid!==1) throw new LogicException();
$phase='schema';
$days=(new Query())->from('migration')->where(['version'=>'m261222_060000_world_player_days'])->exists($db);
if ($days!==($db->schema->getTableSchema('world_player_day')!==null) || $days!==($mode!=='preview')
    || !(new Query())->from('migration')->where(['version'=>'m261229_080000_camp_survey'])->exists($db))
    throw new LogicException();
$sites=(new Query())->select('id')->from('world_node')->where(['node_type'=>'PLOT','plot_kind'=>'campsite','status'=>'active'])
    ->orderBy('id')->column($db);
if (count($sites)!==5) throw new LogicException();
$operator=new YardBatch($db,$sites);
$initial=['maps'=>41,'clear'=>23,'node'=>14,'slot'=>4,'new'=>15,'surveyed'=>3];
$final=['maps'=>41,'clear'=>41,'node'=>0,'slot'=>0,'new'=>0,'surveyed'=>0];
$check=function (array $plan,bool $after) use ($db,$initial,$final) {
    if ($plan['counts']!==($after?$final:$initial)) throw new LogicException();
    if (!$after && count(array_unique(array_column($plan['plans'],'camp')))!==3) throw new LogicException();
    foreach ($plan['plans'] as $p) {
        $old=$p['kind']==='node'?$plan['before']['world_node'][$p['node']]:['position_x'=>0,'position_y'=>0];
        if ($old['position_x']!=0 || $old['position_y']!=0 || count($p['grants'])!==1
            || abs($p['x'])+abs($p['y'])!==1 || $p['x']!=$p['grants'][0]['x'] || $p['y']!=$p['grants'][0]['y'])
            throw new LogicException();
    }
    $totals=$db->createCommand("WITH RECURSIVE tree(id,lvl) AS (
        SELECT id,5 FROM world_node WHERE node_type='PLOT' AND plot_kind='campsite' AND status='active'
        UNION ALL SELECT n.id,t.lvl+1 FROM world_node n INNER JOIN tree t ON t.id=n.parent_id
         WHERE n.status<>'archived' AND t.lvl<7
    ) SELECT lvl,count(*) FILTER (WHERE state='open'),count(*) FILTER (WHERE state='discovered'),
        count(*) FILTER (WHERE price>0) FROM world_map_cell c JOIN tree t ON t.id=c.parent_id GROUP BY lvl ORDER BY lvl")
        ->queryAll(PDO::FETCH_NUM);
    if (array_map('intval',array_merge(...$totals))!==[5,61,12,40,6,$after?151:133,$after?23:26,5,7,450,0,0])
        throw new LogicException();
};
$phase='plan';
$plan=$operator->preview();
$phase='counts';
$check($plan,$mode==='verify');
if ($mode==='preview') {
    echo "YARD_PREVIEW 5 41 23 14 4 15 3 45 450\n";
} else {
    $phase='pause';
    $gate=new WriterGate($sha);
    $dir=Maintenance::directory().'/yard-'.$sha;
    if ($mode==='apply') {
        $phase='journal';
        if (!mkdir($dir,0700)) throw new LogicException();
        $journal=new YardJournal($dir);
        $seal=$journal->save('before',$plan);
        $phase='transaction';
        $forward=$operator->apply($gate,$journal,$seal);
        $phase='confirmed';
        if (!$forward) throw new LogicException();
        $db->close();
        $db->createCommand('SET default_transaction_read_only=on')->execute();
        if ($operator->resolve($journal,$seal,$forward)!=='applied') throw new LogicException();
        echo "YARD_APPLIED 14 4 18\n";
    } else {
        $phase='verify';
        $journal=new YardJournal($dir);
        $seal=hash_file('sha256',$dir.'/before.json');
        $forward=hash_file('sha256',$dir.'/forward.json');
        $receipt=$journal->load('forward',$forward);
        if (!hash_equals($receipt['window'],$gate->window()) || $operator->resolve($journal,$seal,$forward)!=='applied')
            throw new LogicException();
        foreach ($journal->load('before',$seal)['plans'] as $p) {
            if ($p['kind']!=='slot') continue;
            $row=static fn($t,$w)=>(new Query())->from($t)->where($w)->one($db);
            $store=$row('craft_storage',['id'=>$p['store'],'node_id'=>$p['parent'],'owner_user_id'=>$p['owner']]);
            $slot=$row('world_slot',['storage_id'=>$p['store'],'position'=>$p['slot']]);
            if (!$row('craft_inventory',['id'=>$p['inventory'],'storage_id'=>$p['store'],'slot'=>$p['slot'],
                'user_id'=>$p['owner'],'item_id'=>$p['item']])) throw new LogicException();
            (new common\modules\world\modules\craft\models\domain\EquipmentPlacementPolicy($db))
                ->assertAllowed($row('craft_item',['id'=>$p['item']]),$store,$slot);
        }
        echo "YARD_VERIFIED 41 0 0 151 23 45 450\n";
    }
}
