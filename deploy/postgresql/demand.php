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
    foreach (explode(' ','active eligible shift_buyers eligible_hungry hungry low_hp meal_need needs_external edible has_money market_path market_via afford_any afford_root afford_two afford_two_route root_need_two_route priced_roots priced_supply any_own_root kitchen_path kitchen_offer kitchen_afford kitchen_eligible kitchen_dry waiting_food food_travel admitted') as $key) $out[$key]=0;
    $out['other_states']=count($rows);
    $stage=4;
    foreach ($rows as $row) {
        $u=(int)$row['user_id'];
        if (!EconomyRuntime::admission($db,$u)['allowed']) continue;
        $out['admitted']++;
        if (max((int)$row['joined_at'],UserActivity::timestamp($row['latest_activity'])??0)+$rules['absence_seconds']>$now
            || in_array($row['phase'],['manual','paused','no_elixir'],true)) continue;
        $out['eligible']++;
        if ((int)$row['tick_at']<$now-90) continue;
        $out['active']++;
        $out['shift_buyers']+=(int)$shift;
        $out['waiting_food']+=(int)($row['phase']==='waiting_food');
        $out['food_travel']+=(int)($row['phase']==='food_travel');
        $stage=5;
        $food=WorldFood::state($db,$u);
        $hungry=WorldFood::hungry($db,$u);
        $out['hungry']+=(int)$hungry;
        $out['low_hp']+=(int)($food['hp']<60);
        $ate=$food['last_food_at'] && (WorldFood::mealWindow($food['last_food_at'],$db)['current']['starts_at']??0)===($meal['current']['starts_at']??-1);
        $need=$hungry || $food['hp']<60 || ($lunch && !$ate);
        $out['meal_need']+=(int)$need;
        $out['edible']+=(int)$food['can_eat'];
        $out['needs_external']+=(int)($need && !$food['can_eat']);
        $stage=6;
        $money=Money::parse((string)(new Query())->select('credit')->from('persone')->where(['user_id'=>$u])->scalar($db));
        $out['has_money']+=(int)($money->compare(Money::parse('0'))>0);
        $walk=$route($u,$marketNode);
        $out['market_path']+=(int)($walk===1);
        $out['market_via']+=(int)($walk===2);
        $out['afford_any']+=(int)!!array_filter($prices,fn($p)=>$money->compare($p)>=0);
        if (isset($prices['world-carrot'])) {
            $one=$prices['world-carrot'];
            $out['afford_root']+=(int)($money->compare($one)>=0);
            $two=$money->compare($one->add($one))>=0;
            $out['afford_two']+=(int)$two;
            $out['afford_two_route']+=(int)($two && $walk===1);
            $out['root_need_two_route']+=(int)($two && $walk===1 && $need && !$food['can_eat']);
        }
        $stage=7;
        $codes=['world-carrot','world-carrot-seed','classic-water','classic-herb','classic-fibre'];
        $lots=$source->supplyLots($u,$codes,true);
        $out['priced_supply']+=(int)!!array_filter($lots,fn($x)=>$x['available']>0);
        $out['priced_roots']+=(int)!!array_filter($lots,fn($x)=>$x['code']==='world-carrot' && $x['available']>0);
        $out['any_own_root']+=(int)!!array_filter($source->supplyLots($u,['world-carrot'],false),fn($x)=>$x['available']>0);
        $stage=8;
        if ($kitchen) {
            $way=$route($u,$kitchen);
            $out['kitchen_path']+=(int)($way===1);
            $menu=WorldFood::kitchen($db,$u,$kitchen);
            $out['kitchen_dry']+=(int)!!($menu['pantry']['reserve']['meal']??null);
            $out['kitchen_offer']+=(int)!!$menu['offer'];
            $price=$menu['offer']['unit_price']??NpcCanteen::catalog($db,$kitchen)['unit_price']??null;
            $afford=$price && $money->compare(Money::parse($price))>=0;
            $out['kitchen_afford']+=(int)$afford;
            $out['kitchen_eligible']+=(int)($afford && $way===1 && $menu['offer'] && $need && !$food['can_eat'] && $meal['current'] && !$menu['meal_used']);
        }
        $stage=4;
    }
    $tx->rollBack();
    echo json_encode($out,JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    if ($tx->isActive) $tx->rollBack();
    echo json_encode(['audit_stage_failed'=>$stage,'audit_line'=>$error->getLine(),
        'audit_data_error'=>(int)($error instanceof yii\db\Exception)]);
}
