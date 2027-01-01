<?php
/** Exercise the HTTP contract inside the ordinary offline grower's rollback fixture. */
use WorldInteractionFixture\Clock;
use yii\db\Query;

$fibre = (new Query())->from('craft_item')->where(['code'=>'classic-fibre'])->one($db);
$store->move($freshUser, $fibre, 2);
$mulchCase = $db->beginTransaction();
$atWater = Clock::$at;
$appBeforeMulch = Yii::$app;
try {
    require_once __DIR__.'/api-dispatch.php';
    require __DIR__.'/world-api-application.php';
    $gardener = new \common\modules\world\models\domain\WorldCultivation($db, new \common\modules\world\models\domain\WorldFlags($db,Yii::$app->getModule('world')),new \common\modules\world\models\domain\WorldAccessPolicy($freshUser));
    $inspect = static fn() => (object)$gardener->inspect($freshUser,(int)$bed->id)['cycle'];
    $path = 'v1/world/beds/'.$bed->id.'/';
    $request = static fn($action, $payload = [], $token = 'fresh-member') =>
        fixtureApiRequest('POST', $path.$action, $token, [], $payload);
    $quoted = static fn($preview, $key) => ['quote_id'=>$preview->quote_id, 'expected_revisions'=>(array)$preview->expected_revisions, 'request_key'=>'garden-mulch-'.$key];
    $count = static fn($code) => (int)(new Query())->from(['i'=>'craft_inventory'])->innerJoin(['c'=>'craft_item'],'c.id=i.item_id')
        ->where(['i.storage_id'=>$backpack['id'],'c.code'=>$code])->sum('i.item_quantity',$db);
    $original = [$count('classic-fibre'), $count('classic-water')];
    $state = $inspect();
    economyCheck($state->mulch_fibre === 2 && $state->watering_step === 2, 'only after first water');
    economyCheck($request('mulch-preview',[],null)[0] === 401 && $request('mulch-preview',[],'second-member')[0] >= 400,'only the owner can mulch');
    $emptyBag = $db->beginTransaction();
    try {
        $store->move($freshUser, $fibre, -$original[0]);
        $shortage = $request('mulch-preview')[2];
        economyCheck(!$shortage->terms->materials[0]->available && $request('mulch',$quoted($shortage,'short'))[0] === 409
            && $inspect()->water_due_at === $state->water_due_at, 'no free covering without fibre');
    } finally { $emptyBag->rollBack(); }
    $m = $request('mulch-preview')[2];
    $send = $quoted($m,'one');
    putenv('WORLD_GARDEN_MULCH_FIBRE');
    economyCheck($request('mulch',$send)[0] >= 400, 'disabled in flight');
    putenv('WORLD_GARDEN_MULCH_FIBRE=2');
    Clock::$at = $state->water_deadline_at;
    economyCheck($request('mulch-preview')[0] >= 400 && $inspect()->yield_factor_bps === 5000,'no retroactive rescue');
    Clock::$at = $state->water_due_at;
    $water = $quoted($request('water-preview')[2],'water');
    $second = $quoted($request('mulch-preview')[2],'second');
    $send = $quoted($request('mulch-preview')[2],'success');
    $cancel = $quoted($request('cancel-preview')[2],'cancel');
    foreach (['cancel'=>$cancel,'water'=>$water] as $alternative=>$command) {
        $race = $db->beginTransaction();
        try {
            economyCheck($request($alternative,$command)[0] === 200 && $request('mulch',$send)[0] >= 400
                && $count('classic-fibre') === $original[0], 'stale mulch after '.$alternative);
        } finally { $race->rollBack(); }
    }
    [$status, , $first] = $request('mulch',$send);
    economyCheck($status === 200 && $request('mulch',$send)[2]->operation_id === $first->operation_id, 'one mulch receipt after response loss');
    economyCheck($request('water',$water)[0] >= 400 && $request('mulch',$second)[0] >= 400 && $request('cancel',$cancel)[0] >= 400, 'concurrent quotes invalidated');
    $covered = $inspect();
    economyCheck($covered->mulched && $covered->water_due_at === null && $count('classic-fibre') === $original[0]-2
        && $count('classic-water') === $original[1], 'only fibre consumed');
    Clock::$at = $state->ready_at;
    economyCheck($inspect()->yield_factor_bps === 10000, 'second watering penalty avoided');
    economyCheck($request('cancel',$quoted($request('cancel-preview')[2],'clear'))[0] === 200 && $count('classic-fibre') === $original[0]-2, 'no refund after clearing');
} finally {
    $mulchCase->rollBack();
    putenv('WORLD_GARDEN_MULCH_FIBRE=2');
    Clock::$at = $atWater;
    Yii::$app = $appBeforeMulch;
}
