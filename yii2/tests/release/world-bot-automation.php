<?php
require __DIR__ . '/world-absence.php';

use common\modules\world\models\domain\{AutomationElixir, CharacterAutomation, EconomyRuntime, NpcElixirSupply, WorldPresence};
use common\services\user\UserActivity;
use WorldInteractionFixture\Clock;
use yii\db\Query;

$tx = $db->beginTransaction();
try {
    $world = EconomyRuntime::world($db);
    $policy = (new Query())->from('world_npc_policy')->where(['world_id' => $world])->one($db);
    $bot = (int)$policy['bot_user_id'];
    $key = ['user_id' => $bot, 'world_id' => $world];
    $start = (new DateTimeImmutable('tomorrow 08:00', new DateTimeZone('Europe/Moscow')))->getTimestamp();
    Clock::$at = $start;
    $db->createCommand()->update('world_node', ['settings_json' => '{}'], ['id' => $world])->execute();
    $db->createCommand()->update('world_night_policy', ['activated_at' => $start + 86400], ['world_id' => $world])->execute();
    $db->createCommand()->update('user', ['latest_activity' => UserActivity::date($start - 1000)], ['id' => $bot])->execute();
    $supply = new NpcElixirSupply($db);
    $engine = new CharacterAutomation($db);
    $count = static fn() => AutomationElixir::count($db, $bot);
    $jobs = static fn() => (new Query())->from('game_job')->where(['type' => CharacterAutomation::JOB, 'owner_user_id' => $bot])->count('*', $db);
    $emptyWorld = $db->beginTransaction();
    try {
        $db->createCommand()->update('world_npc_policy',['last_refill_at'=>0],['id'=>$policy['id']])->execute();
        $maintenance = new \common\modules\world\models\domain\NpcMaintenance($db);
        $maintenance->discover();
        $queue = new \common\modules\world\support\JobQueue($db);
        $job = $queue->claim(['world.npc.maintain']);
        economyCheck($job && $queue->perform($job,[$maintenance,'perform']), 'maintenance enrolls the resident bot without a human visit');
        Clock::$at += 600;
        $engine->discover();
        do {
            $job = $queue->claim([CharacterAutomation::JOB]);
            economyCheck($job && $queue->perform($job,[$engine,'perform']), 'the offline worker runs with no visitors');
        } while ((int)$job['owner_user_id'] !== $bot);
        $journey = (new WorldPresence($db))->current($bot)['journey'];
        economyCheck($journey && $count() === 0 && !$engine->view($bot)['until_at'], 'the resident starts walking with no visit or elixir');
        Clock::$at = $journey['arrives_at'] + 30;
        $engine->perform(['world'=>$world,'user'=>$bot],['owner_user_id'=>$bot]);
        $secondLeg = (new WorldPresence($db))->current($bot)['journey'];
        if ($secondLeg) {
            economyCheck($secondLeg['target_node_id'] !== $journey['target_node_id'], 'separate intermediate arrival');
            economyCheck($secondLeg['from'] === $journey['to'] && $secondLeg['arrives_at'] > Clock::$at
                && $engine->view($bot)['phase'] === 'food_travel', 'a yard approach is not a harvest or a teleport');
            Clock::$at = $secondLeg['arrives_at'] + 30;
            $journey = $secondLeg;
            $engine->perform(['world'=>$world,'user'=>$bot],['owner_user_id'=>$bot]);
        }
        economyCheck($engine->view($bot)['phase'] === 'dig', 'the unattended bot works its public bed after arrival');
        $operations = (new Query())->select('id')->from('game_operation')->where(['user_id'=>$bot,'created_at'=>Clock::$at]);
        $dig = (new Query())->from('game_outbox')->where(['event_type'=>'world.crop.dig','user_id'=>$bot,'operation_id'=>$operations])->one($db);
        economyCheck((bool)$dig, 'the unattended garden step emits its crop event');
        $journal = new \common\modules\world\models\domain\WorldActivity($db);
        $journal->consume(json_decode($dig['payload_json'],true,512,JSON_THROW_ON_ERROR),$dig);
        $entries = $journal->history(0,'chronicle',null)['items'];
        $story = array_values(array_filter($entries,static fn($entry)=>$entry['id']===$dig['id'].':object'));
        $source = (new Query())->from('world_activity')->where(['source_id'=>(string)$dig['id'], 'scope'=>'object'])->one($db);
        $payload = json_decode($source['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        economyCheck((int)$source['node_id'] === $journey['target_node_id'] && $payload['node_id'] === $journey['target_node_id'],
            'the garden action still refers to the exact bed reached by the bot');
        economyCheck(count($story) === 1 && $story[0]['actor'] === ['id'=>$bot,'name'=>'bot']
            && $story[0]['node_name'] === $payload['node_name'], 'visitors see the bot named on its public garden action');
        economyCheck($story[0]['node_id'] === $world && $story[0]['node_id'] !== $payload['node_id'] && $story[0]['map_node_id'] === null,
            'a garden bed is not a public atlas target and exposes no bed ID');
    } finally { $emptyWorld->rollBack(); Clock::$at=$start; }
    $engine->discover();
    economyCheck($count() === 0 && !$supply->deliver($bot, true, $start), 'worker discovery and the NPC itself never grant elixirs');
    economyCheck($supply->deliver($freshUser, false, $start) && $count() === 1, 'a visible human visit grants the first ordinary dose');
    economyCheck(!$supply->deliver(9001, true, $start) && !$supply->deliver($freshUser, false, $start + 3*86400) && $count() === 1, 'another browser or a long gap cannot stockpile a second dose');
    $site = (new Query())->select('starter_site_id')->from('world_membership')->where($key)->scalar($db);
    economyCheck((int)$site === (int)$policy['site_node_id'] && !EconomyRuntime::admission($db, $bot)['allowed'], 'NPC enrolls at its existing site without interactive permissions');
    Clock::$at += 600;
    $engine->discover();
    economyCheck($jobs() > 0, 'the ordinary queue discovers the offline bot');
    $tick = static fn() => $engine->perform(['world' => $world, 'user' => $bot], ['owner_user_id' => $bot]);
    $tick();
    $state = $engine->view($bot);
    $travel = (new WorldPresence($db))->current($bot);
    $bed = (int)(new Query())->select('id')->from('world_node')->where(['code'=>'npc-bot-garden-bed'])->scalar($db);
    $yard = (int)(new Query())->select('parent_id')->from('world_node')->where(['id'=>$bed])->scalar($db);
    if (($travel['journey']['target_node_id'] ?? null) === $yard) {
        economyCheck($state['phase']==='food_travel' && $count()===0 && $state['until_at']>Clock::$at, 'the first leg spends one dose');
        $before = $travel['journey'];
        Clock::$at = $before['arrives_at'] + 30;
        $tick();
        $travel = (new WorldPresence($db))->current($bot);
        economyCheck($before['to']===$travel['journey']['from'] && $state['until_at']===$engine->view($bot)['until_at'],
            'the same dose covers the next segment from the authorised yard');
    }
    economyCheck($bed && $state['phase'] === 'food_travel' && (int)($travel['journey']['target_node_id'] ?? 0) === $bed
        && $count() === 0 && $state['until_at'] > Clock::$at,
        'the bot consumes one dose and walks to its public garden bed');
    Clock::$at = $travel['journey']['arrives_at'] + 30;
    $tick();
    economyCheck($engine->view($bot)['phase'] === 'dig' && (new Query())->from('world_bed')->where(['node_id'=>$bed])->andWhere(['not', ['dug_at'=>null]])->exists($db),
        'the arrived bot actually prepares the public bed');
    $trial = $db->beginTransaction();
    try {
        $db->createCommand()->update('world_npc_policy', ['elixir_supplied_at' => $start - 172800], ['id' => $policy['id']])->execute();
        economyCheck(!$supply->deliver($freshUser, false, $state['until_at'] - 1)
            && !$supply->deliver($freshUser, false, $state['until_at'] + 3599)
            && $supply->deliver($freshUser, false, $state['until_at'] + 3600), 'even an overdue delivery preserves an hour off after the actual dose');
    } finally { $trial->rollBack(); }
    economyCheck(!$supply->deliver($freshUser, true, $start + 86399), 'interactive actions respect the daily cooldown');
    Clock::$at = $start + 86400;
    economyCheck(!$supply->deliver($freshUser, false, Clock::$at) && $supply->deliver($freshUser, true, Clock::$at), 'a real game action can supply a dose after one day');
    $tick();
    economyCheck($engine->view($bot)['until_at'] === 0 && $count() === 1, 'a newly granted dose cannot pay for time before the triggering visit');
    AutomationElixir::move($db, $bot, -1, CharacterAutomation::operation($db, $bot));
    Clock::$at += 172799;
    $engine->discover();
    economyCheck($count() === 0 && !$supply->deliver($freshUser, false, Clock::$at), 'an unattended world and an early passive visit award nothing');
    Clock::$at++;
    economyCheck($supply->deliver($freshUser, false, Clock::$at) && $count() === 1, 'first human visit at 48 hours awards one dose');
    $db->createCommand()->update('world_npc_policy', ['enabled' => 0], ['id' => $policy['id']])->execute();
    economyCheck(!$supply->deliver($freshUser, true, Clock::$at + 172800), 'disabled NPC infrastructure suppresses supply');
    echo "World bot automation checks passed.\n";
} finally {
    Clock::$at = null;
    $tx->rollBack();
}
