<?php
// This entry point only accepts the PG16 server verified by test_cluster on the test host.
define('YII_DEBUG',false);
define('YII_ENV','prod');
define('YII_ENABLE_ERROR_HANDLER',false);
if (!chdir('/web/yii2') || is_file('common/config/postgresql-production.json') || is_file('common/runtime/financial-maintenance/world-activation-verified.json') || getenv('PG_DB_HOST')==='ablaki-pg-production') exit(20);
require 'vendor/autoload.php';
require 'vendor/yiisoft/yii2/Yii.php';
require 'common/config/bootstrap.php';
[$script,$mode,$ip,$name,$role] = $argv;
if (!in_array($mode,['preview','apply','verify'],true) || $ip!==gethostbyname(getenv('PG_DB_HOST'))
    || $name!==getenv('PG_DB_NAME') || $role!==getenv('PG_DB_USER') || $name==='ablaki_production') exit(21);
$cfg=require 'common/config/main.php';
$app=new yii\console\Application(['id'=>'centre-test','basePath'=>getcwd(),'runtimePath'=>'/tmp','modules'=>['world'=>$cfg['modules']['world']],'components'=>['db'=>$cfg['components']['db'],'authManager'=>$cfg['components']['authManager']]]);
$db=$app->db;
$db->open();
$db->createCommand('SET default_transaction_read_only=on')->execute();
$identity=$db->createCommand("SELECT host(inet_server_addr()),current_database(),current_user,inet_server_port(),current_setting('server_version_num')::int/10000")->queryOne();
if (array_values($identity)!==[$ip,$name,$role,5432,16]) exit(22);
$write=$mode==='apply';
if ($write) $db->createCommand('SET default_transaction_read_only=off')->execute();
$batch=new CentreBatch($db);
$batch->begin($write);
try {
    if ($mode==='verify') {
        $result=$batch->preview()['counts'];
        $result['bound']=$result['renderable']=$result['checked_moves']=$result['checked_gifts']=0;
        $maps=(new yii\db\Query())->select('n.*')->from(['n'=>'world_node'])->innerJoin(['c'=>'world_node'],'c.id=n.parent_id')
            ->where(['c.status'=>'active','c.node_type'=>'PLOT','c.plot_kind'=>'campsite','n.status'=>'active'])->indexBy('id')->all($db);
        $focus=static function($row,$id) use (&$focus) {
            $r=(array)$row;
            if ($r['id']==$id) return $r;
            foreach ($r['children'] as $child) if ($found=$focus($child,$id)) return $found;
            return null;
        };
        $result['hidden']=$result['entry_denied']=$result['physical_binding']=$result['restricted_bound']=0;
        $domain=new TerritoryCentre($db);
        $placements=new common\modules\world\models\domain\PlacementProvisioner($db);
        foreach ($maps as $id=>$row) {
            $reader=new common\modules\world\models\domain\WorldQuery($db,new common\modules\world\models\domain\WorldAccessPolicy((int)$row["owner_user_id"]));
            $id=(int)$id;
            if (!common\modules\world\models\Node::visibleTo((int)$row["owner_user_id"])->andWhere(["id"=>$id])->exists($db)) { ++$result["hidden"]; continue; }
            // Physical occupancy and entry permissions are different checks. No change of identity.
            $camp=(new Query())->from('world_node')->where(['id'=>$row['parent_id']])->one($db);
            $cells=(new Query())->from('world_map_cell')->where(['parent_id'=>$id])->all($db);
            $bound=$domain->binding($row,$camp,$cells,$placements->equipmentCells($id))===$id;
            if ($bound) ++$result['physical_binding'];
            try { $node=$focus($reader->snapshot($id),$id); }
            catch (common\modules\world\support\GameError $e) {
                if ($e->reason!=='CASINO_ENTRY_DENIED' || $e->status!==403) throw $e;
                ++$result['entry_denied'];
                if ($bound) ++$result['restricted_bound'];
                continue;
            }
            if (($node['map']['centre_node_id']??null)===$id) {
                ++$result['bound'];
                if (count(array_filter($node['map']['cells'],static function($cell) {
                    $c=(array)$cell;
                    return !$c['x'] && !$c['y'] && $c['state']==='open';
                }))===1) ++$result['renderable'];
            }
        }
        $plans=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
        foreach ($plans as $plan) {
            $ok=(new yii\db\Query())->from('world_node')->where(['id'=>$plan['node'],'parent_id'=>$plan['parent'],
                'owner_user_id'=>$plan['owner'],'position_x'=>$plan['x'],'position_y'=>$plan['y'],
                'footprint_json'=>$plan['polygon'],'status'=>'active'])->exists($db);
            if ($ok) ++$result['checked_moves'];
            foreach ($plan['grants'] as $g) {
                if ((new yii\db\Query())->from('world_map_cell')->where(['parent_id'=>$plan['parent'],'x'=>$g['x'],'y'=>$g['y'],
                    'state'=>'open','price'=>'0.0000'])->exists($db)) ++$result['checked_gifts'];
            }
        }
    } else {
        $result=$write ? $batch->apply(json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR)) : $batch->preview();
    }
    $json=json_encode($result,JSON_THROW_ON_ERROR);
    $db->transaction->commit();
    echo $json;
} catch (Throwable $e) {
    if ($db->transaction) $db->transaction->rollBack();
    // Static code locations only. Never send message, SQL, stack arguments or identifiers.
    $files = [];
    foreach (array_merge([['file'=>$e->getFile(),'line'=>$e->getLine()]], $e->getTrace()) as $f) {
        $base=basename($f['file']??'');
        if (preg_match('/^[a-zA-Z]+[.]php$/D',$base) || $base==='Command line code') {
            $files[]=str_replace('Command line code','batch.php',$base).':'.(int)$f['line'];
        }
    }
    echo 'ABORT '.implode(' ',array_slice($files,0,9));
    exit(0);
}
