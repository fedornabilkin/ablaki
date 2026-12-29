<?php
use common\modules\world\models\domain\{CampSurvey, CampSurveyBackfill, SurveyLine};
use yii\db\Query;

// Within the disposable exploration fixture. Keep one paid map, a partial interior and an old discovery.
(static function ($db, $site, $child, $room, $read, $strip): void {
    $target = ['parent_id' => $site, 'x' => 2, 'y' => 0];
    $db->createCommand()->update('world_map_cell', ['survey_json' => null], $target)->execute();
    $db->createCommand()->delete('world_map_cell', ['parent_id' => $child, 'x' => -2, 'y' => 0])->execute();
    $db->createCommand()->update('world_map_cell', ['state' => 'discovered'], ['parent_id' => $child, 'x' => -1, 'y' => 0])->execute();

    // Two legacy predecessors, no saved entry direction. Preserve the branch with a paid interior.
    foreach ([[1,1], [2,1], [1,2], [2,2]] as [$x, $y]) {
        $db->createCommand()->insert('world_map_cell', ['parent_id'=>$site, 'x'=>$x, 'y'=>$y,
            'state'=>'open', 'created_at'=>time(), 'updated_at'=>time()])->execute();
    }
    $cells = static fn() => (new Query())->from('world_map_cell')->indexBy('id')->orderBy('id')->all($db);
    $versions = static fn() => (new Query())->select('revision')->from('world_node')->orderBy('id')->column($db);
    $accounts = static fn() => (new Query())->select(['id','amount','reserved'])->from('economy_account')->orderBy('id')->all($db);
    $before = $cells();
    $balances = $accounts();
    $versionsBefore = $versions();
    $grant = new CampSurveyBackfill($db);
    $plan = $grant->run();
    economyCheck($plan['parent_updates'] > 0 && $plan['real_updates'] >= 2 && $before === $cells()
        && $versionsBefore === $versions(), 'survey backfill preview is read only');
    $done = $grant->run(true);
    $after = $cells();
    foreach ($before as $id => $cell) {
        $current = $after[$id];
        $allowed = ['survey_json' => true];
        if ($cell['parent_id'] == $child && $cell['x'] == -1 && $cell['y'] == 0) $allowed['state'] = true;
        if (array_diff_key($cell, $allowed) !== array_diff_key($current, $allowed)
            || ($cell['parent_id'] == $room && $current !== $cell)) throw new RuntimeException('Changed cell or purchase history');
    }
    $map = $read(9004);
    $old = current(array_filter($map['maps'], static fn($m) => $m['x'] === 2 && $m['y'] === 0));
    $corner = current(array_filter($map['maps'], static fn($m) => $m['x'] === 2 && $m['y'] === 2));
    economyCheck($corner['grid'] === SurveyLine::entry(1,0), 'two legacy neighbours grant exactly one horizontal corner strip');
    $purchases = $strip($map)['below'];
    economyCheck($old['grid'] === SurveyLine::entry(1,0) && array_column($purchases, 'grid', 'index')[12][17] === '2'
        && $read(9001) === null, 'old discovery gains a strip, paid interior and privacy survive');
    $states = (new Query())->select('state')->from('world_map_cell')->where(['parent_id'=>$child, 'y'=>0])->orderBy('x')->column($db);
    economyCheck($states === ['open','open','open','discovered','discovered']
        && $done['level7_owned'] >= 2 && $done['level7_verified'] === 25*$done['level6_verified'],
        'real map merges only the strip and retains paid level seven positions');
    // The real building supersedes its parent's stored grid. Both the hint and server check must agree.
    $test = $db->beginTransaction();
    try {
        $db->createCommand()->delete('world_map_cell', $target)->execute();
        $node = (new Query())->from('world_node')->where(['id'=>$site])->one($db);
        $survey = CampSurvey::forNode($db, $node);
        $point = ['x'=>2, 'y'=>0];
        $hint = static fn() => current(array_filter($read(9004)['blocked'], static fn($p) => $p['x']===2 && $p['y']===0));
        economyCheck(!$hint() && $survey->entry($point) === SurveyLine::entry(1,0), 'real completed row enables exploration');
        $db->createCommand()->delete('world_map_cell', ['parent_id'=>$child, 'x'=>2, 'y'=>0])->execute();
        try {
            $survey->entry($point);
            throw new RuntimeException('Allowed exploration over a missing real cell');
        } catch (\common\modules\world\support\GameError $error) {
            economyCheck($error->reason === 'MAP_SURVEY_REQUIRED' && str_contains($hint()['reason'], '4 из 5'),
                'real incomplete row blocks both the atlas and server despite a complete stored parent row');
        }
    } finally { $test->rollBack(); }
    $revision = $versions();
    $again = $grant->run(true);
    economyCheck(!$again['parent_updates'] && !$again['real_updates'] && !$again['new_level6']
        && $after === $cells() && $revision === $versions() && $balances === $accounts(),
        'repeat grants neither rewrite cells nor charge balances or change revisions');
})($db, $site, $child->id, $room->id, $read, $strip);
