<?php

use common\modules\world\models\Command;
use common\modules\world\models\domain\EconomyRuntime;
use yii\db\Query;

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $api->manager();
    $input = ['code' => 'fixture_builder', 'name' => 'Строитель', 'reason' => 'Условия профессии'];
    $api->request('achievements/publish-preview', $input, 'fresh-member', 403);
    $achievement = $api->quoted('achievements/publish', $input);
    $level = ['achievements' => [], 'limits' => []];
    $profession = $api->quoted('professions/publish', $input + ['sources' => [],
        'levels' => [['required_xp' => 0] + $level, ['required_xp' => 2] + $level]]);
    $id = $profession->profession_id;
    $api->quoted("professions/$id/enroll", [], 'fresh-member');
    $track = (new Query())->from('actor_profession')->where(['profession_id' => $id]);
    economyCheck($achievement->achievement_id > 0 && (int)$track->one($db)['level'] === 1, 'a new track starts at the first published level');
    $db->createCommand()->update('actor_profession', ['xp' => 2], ['profession_id' => $id])->execute();
    $api->quoted("professions/$id/level-up", [], 'fresh-member');
    economyCheck((int)$track->one($db)['level'] === 2, 'the same actor advances one level');

    $city = $api->city();
    $api->fund($city, 9004, '100');
    $goal = ['code' => 'day-2'];
    $pool = $api->direct('economy/goals/fund', $goal + ['settlement_id' => $city, 'participants' => 1], 'craft-test');
    Command::run(9004, 'fixture-goal-events', 'fixture.goals', [], static function ($op) use ($db) {
        foreach (['daily_supply_claimed', 'carrot_harvested', 'built:mine', 'crafted:world-stone-pickaxe',
            'source:mine-stone', 'source:gather-coal', 'source:gather-ore', 'own-source:mining', 'built:forge',
            'crafted:classic-bench', 'crafted:classic-furnace', 'crafted:classic-ingot'] as $fact) {
            EconomyRuntime::fact($db, 9004, $fact, 1, $op);
        }
        return [];
    });
    $claim = $api->direct('economy/goals/claim', $goal);
    economyCheck($claim->earned_cr === $pool->reserved_cr
        && $api->request('economy/goals/claim', $goal, 'fresh-member', 409, 'fixture-duplicate-goal')->code === 'GOAL_NOT_READY',
        'a goal pays the exact reserve once, even with a new key');
};
