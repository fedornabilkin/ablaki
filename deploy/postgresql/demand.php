<?php
// Existing test only. No commands, sessions or writes. No per-account fields leave this process.
use common\modules\world\models\domain\{WorldFood,WorldFlags,EconomyRuntime,WorldPresence,NpcMarket,MarketPricing,WorldNights,NightCalendar,NpcCanteen,GardenHarvest};
use common\modules\world\models\WorldTime;
use common\modules\world\modules\economy\value\Money;
use common\services\user\UserActivity;
use yii\db\Query;
define('YII_DEBUG',false);
define('YII_ENV','prod');
chdir('/web/yii2');
require 'vendor/autoload.php';
require 'vendor/yiisoft/yii2/Yii.php';
require 'common/config/bootstrap.php';
require 'console/config/bootstrap.php';
$config=yii\helpers\ArrayHelper::merge(require 'common/config/main.php',getLocalConfig('common/config/main-local.php'),
    require 'console/config/main.php',getLocalConfig('console/config/main-local.php'));
$config['components']['cache']=['class'=>yii\caching\DummyCache::class];
$config['bootstrap']=[];
$app=new yii\console\Application($config);
$db=$app->db;
if ($db->driverName!=='pgsql' || $db->createCommand('SHOW default_transaction_read_only')->queryScalar()!=='on') exit(2);
$tx=$db->beginTransaction();
$db->createCommand('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY')->execute();
if ($db->createCommand('SHOW transaction_read_only')->queryScalar()!=='on') exit(3);
$stage=1;
try {
    $world=EconomyRuntime::world($db);
    $rev=EconomyRuntime::current($db);
    $rules=$rev['profile']['automation'];
    $flags=new WorldFlags($db,$app->getModule('world'));
    $now=time();
    $meal=WorldFood::mealWindow($now,$db);
    $night=NightCalendar::currentOrNext((new WorldNights($db,$flags))->policy($world),$now);
    $date=(new DateTimeImmutable('@'.WorldTime::gameAt($db,$now)))->setTimezone(new DateTimeZone('Europe/Moscow'));
    $minutes=(int)$date->format('H')*60+(int)$date->format('i');
    $lunch=$minutes>=720 && $minutes<720+$rules['lunch_minutes'] && $night['started_at']>$now;
    $shift=$minutes>=60*$rules['shift_start_hour'] && $minutes<60*$rules['shift_end_hour'] && $night['started_at']>$now && !$lunch;
    $out=['checked_at'=>$now,'shift_now'=>(int)$shift,'lunch_now'=>(int)$lunch,'night_now'=>(int)($night['started_at']<=$now),
        'night_start'=>$night['started_at'],'night_end'=>$night['ended_at'],'meal_open'=>(int)!!$meal['current'],
        'meal_next'=>$meal['next']['starts_at'],'next_shift'=>WorldTime::realAt($db,
            ($minutes<60*$rules['shift_start_hour']?$date:$date->modify('+1 day'))->setTime($rules['shift_start_hour'],0)->getTimestamp())];
    $stage=2;
    $market=NpcMarket::locations(true)->one($db);
    $marketNode=(int)$market['node_id'];
    $bot=(int)$market['bot_user_id'];
    $kitchen=(int)(NpcCanteen::place($db)['id']??0);
    $presence=new WorldPresence($db);
    $source=new GardenHarvest($db,$flags);
    $route=static function(int $u,int $n) use ($presence): int {
        if (!$n) return 0;
        try {
            $dest=$presence->state($u,$n)['destination']??null;
            return !$dest ? 0 : (!isset($dest['blocked']) ? 1 : (!empty($dest['via']) ? 2 : 0));
        } catch (common\modules\world\support\GameError $e) {
            if ($e->status>=500) throw $e;
            return 0;
        }
    };
    $out['operator_market_route']=$route($bot,$marketNode);
    $out['operator_available_at_market']=0;
    foreach ($source->supplyLots($bot,['world-carrot'],false) as $lot) {
        if ((int)$lot['node_id']===$marketNode) $out['operator_available_at_market']+=$lot['available'];
    }
    $goods=(new NpcMarket($db))->showcase($marketNode)['items'];
    $prices=[];
    foreach ($goods as $item) {
        $code=$item['item_code'];
        if (!in_array($code,['world-carrot','classic-water','classic-fibre','classic-herb'],true)) continue;
        $prices[$code]=Money::parse(MarketPricing::unit($rev['profile']['items'][$code]['reference_price_cr'],$rev['raw_profile']['market'])['buy_cr']);
    }
    $stage=3;
    $rows=(new Query())->select(['m.user_id','m.joined_at','u.latest_activity','s.phase','s.tick_at','s.until_at'])
        ->from(['m'=>'world_membership'])->innerJoin(['u'=>'user'],'u.id=m.user_id')
        ->innerJoin(['a'=>'game_actor'],'a.user_id=m.user_id')->innerJoin(['s'=>'world_automation'],'s.user_id=m.user_id AND s.world_id=m.world_id')
        ->where(['m.world_id'=>$world,'a.kind'=>'player'])->andWhere(['<>','m.user_id',$bot])
        ->andWhere(['or',['u.blocked_at'=>null],['u.blocked_at'=>0]])->limit(21)->all($db);
    if (count($rows)>20) exit(4);
    $out=['checked_at'=>$now];
    $stage=9;
    foreach (array_merge([$bot],array_column($rows,'user_id')) as $u) {
        $u=(int)$u;
        $botCheck=$u===$bot;
        if (!$botCheck && !(new Query())->from('world_automation')->where(['world_id'=>$world,'user_id'=>$u,'phase'=>'waiting_food'])
            ->andWhere(['>=','tick_at',$now-90])->exists($db)) continue;
        $prefix=$botCheck?'operator_':'waiting_';
        $add=static function($name,$inc)use(&$out,$prefix){$out[$prefix.$name]=($out[$prefix.$name]??0)+(int)$inc;};
        $food=WorldFood::state($db,$u);
        $add('checked',1);
        $add('disorder',(bool)$food['disorder_until']);
        $add('edible',$food['can_eat']);
        $add('low',$food['hp']<60);
        $stage=10;
        $codes=[];
        foreach ($food['foods'] as $dish) {
            if ($dish['repeat_remaining']) $codes[]=$dish['code'];
            if ($dish['code']==='world-cooked-carrot') {
                $add('recipe_open',$dish['repeat_remaining']>0);
                if ($botCheck) $add('cooldown_ends',$dish['restores_at']??0);
            }
        }
        $needs=[];
        foreach ($rev['profile']['recipes'] as $recipe) if (in_array($recipe['output'],$codes,true)) $needs+= $recipe['ingredients'];
        $lots=$source->supplyLots($u,array_keys($needs),true);
        $add('raw_carrot_recipe',isset($needs['world-carrot']));
        $add('any_priced_needed_ingredient',!!array_filter($lots,fn($l)=>$l['available']>0));
        $add('own_carrots',!!array_filter($source->supplyLots($u,['world-carrot'],false),fn($l)=>$l['available']>0));
        $stage=11;
        $inv=new common\modules\world\modules\craft\models\domain\CanonicalInventory(new common\modules\world\modules\craft\models\domain\CraftStorage($db));
        $bag=$inv->backpack($u);
        $target=(new common\modules\world\modules\craft\models\domain\StorageAccessPolicy($db))->storage($u,(int)$bag['id'],true);
        $carrot=(new Query())->from('craft_item')->where(['code'=>'world-carrot','active'=>1])->one($db);
        $add('one_fits',$inv->planCraft([],$target,[],[],$carrot,1)['output_fits']);
        $add('two_fit',$inv->planCraft([],$target,[],[],$carrot,2)['output_fits']);
        $add('bag_for_recipe',(int)(new Query())->from('craft_inventory')->where(['storage_id'=>$bag['id'],'item_id'=>$carrot['id']])->sum('item_quantity',$db)>=2);
        $way=$route($u,$marketNode);
        $add('one_leg',$way===1);
        $add('via',$way===2);
        if (!$botCheck) {
            $money=Money::parse((string)(new Query())->select('credit')->from('persone')->where(['user_id'=>$u])->scalar($db));
            $one=$prices['world-carrot']??null;
            $add('one_affordable',$one && $money->compare($one)>=0);
            $add('two_affordable',$one && $money->compare($one->add($one))>=0);
            $add('kitchen_route',$route($u,$kitchen)===1);
            $add('kitchen_affordable',$money->compare(Money::parse(NpcCanteen::catalog($db,$kitchen)['unit_price']))>=0);
            $add('seed_offer',!!$source->supplyLots($u,['world-carrot-seed'],true));
        }
        $stage=12;
    }
    $stage=13;
    $npc=(new common\modules\world\models\domain\NpcElixirSupply($db))->resident($world,$bot);
    $bed=(new Query())->select(['b.node_id','b.garden_node_id'])->from(['b'=>'world_bed'])->innerJoin(['n'=>'world_node'],'n.id=b.node_id')
        ->where(['n.root_id'=>$world,'n.code'=>'npc-bot-garden-bed','n.status'=>'active','b.unlocked'=>1])->one($db);
    $state=(new common\modules\world\models\domain\WorldCultivation($db,$flags,new common\modules\world\models\domain\WorldAccessPolicy($bot)))->inspect($bot,(int)$bed['node_id']);
    $out['bed_free']=(int)($state['writable']&&!$state['cycle']);
    $out['bed_started']=(int)!!$state['cycle'];
    $stage=14;
    $prod=new common\modules\world\models\domain\NpcProductionStock($db,$npc);
    $qty=(int)(new Query())->from('world_crop_revision')->where(['status'=>'published','yield_item_id'=>$carrot['id']])->max('yield_quantity',$db);
    $out['bed_target']=(int)!!$prod->target((int)$bed['garden_node_id'],['world-carrot'=>$qty],true,$state['shared']);
    $out['seed_recipe']=(int)(new Query())->from('craft_recipe')->where(['active'=>1,'code'=>'starter-carrot-seeds'])->exists($db);
    $out['operator_src']=(int)(new Query())->from('world_automation_log')->where(['user_id'=>$bot,'world_id'=>$world,'kind'=>'food_travel'])->andWhere(['>=','created_at',1798902341])->count('*',$db);
    $tx->rollBack();
    echo json_encode($out,JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if ($tx->isActive) $tx->rollBack();
    echo json_encode(['audit_stage_failed'=>$stage,'audit_line'=>$error->getLine(),
        'audit_data_error'=>(int)($error instanceof yii\db\Exception)]);
}
