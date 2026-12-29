<?php

use common\modules\world\models\Node;
use common\modules\world\models\domain\{SurveyLine, CampInteriorGrants, AutomationElixir, NpcCanteen, NpcInfrastructure, WorldFood};

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $site = $api->site;
    $token = 'fresh-member';
    require __DIR__.'/../territory-pilot.php';
    $point = ['x' => 1, 'y' => 0];
    $api->quoted("nodes/$site/map-explore", $point + ['top_up' => false], $token);
    // Navigation HTTP wraps a separate financial snapshot. Read the same projection in this fixture transaction.
    $read = static function (int $user) use ($site, $db): ?array {
        $query = new \common\modules\world\models\domain\WorldQuery($db, new \common\modules\world\models\domain\WorldAccessPolicy($user));
        $branch = $query->snapshot($site);
        while ($branch['id'] !== $site) {
            $branch = current(array_filter($branch['children'], static fn ($n) => $n['id'] === $site || $n['children']));
            if (!$branch) throw new RuntimeException('Missing camp');
        }
        return $branch['map']['exploration']['survey'] ?? null;
    };
    $survey = $read(9004);
    $strip = static fn ($view) => current(array_filter($view['maps'], static fn ($m) => $m['x'] === 1 && $m['y'] === 0));
    economyCheck($survey['level'] === 5 && $strip($survey)['grid'] === '0000000000222000000000000'
        && $read(9001) === null, 'only the owner sees three free cells immediately after exploration');
    require __DIR__.'/../territory-price.php';
    $path = "nodes/$site/map-explore";
    $next = ['x' => 2, 'y' => 0, 'top_up' => false, 'use_elixir' => true];
    $blocked = $api->request("$path-preview", $next, $token, 422);
    economyCheck($blocked->code === 'MAP_SURVEY_REQUIRED' && str_contains($blocked->message, '3 из 5'), 'three free cells do not open the next camp cell');
    $inside = ['path' => [$point], 'top_up' => false];
    $api->request("$path-preview", $inside + $next, $token, 422);
    $api->request("$path-preview", $inside + ['x' => 3, 'y' => 0], $token, 422);
    $api->request("$path-preview", $inside + $point, 'craft-test', 403);
    $api->quoted($path, $inside + ['x' => 1, 'y' => 0], $token);
    $api->supply('world-explorer-elixir', 1, 9004);
    $api->quoted($path, $inside + $next, $token);
    $api->supply('world-explorer-elixir', 1, 9004);
    $edge = ['x' => 2, 'y' => 0];
    $explored = $api->quoted("nodes/$site/map-explore", $edge + ['top_up' => false, 'use_elixir' => true], $token);
    economyCheck($explored->cell->x === 2 && $explored->cell->state === 'discovered', 'the elixir explores the next ring without purchasing it');
    economyCheck($strip($read(9004))['grid'] === '0000000000222110000000000', 'the other two are explored without buying');
    $deep = ['path' => [$point, ['x' => 0, 'y' => 0]], 'top_up' => true, 'x' => 0, 'y' => 1];
    economyCheck($api->request("$path-preview", $deep, $token, 422)->code === 'MAP_CELL_EXPLORED', 'the seventh level is already explored');
    $api->request("nodes/$site/map-buy-preview", ['path' => [$point, $point]] + $deep, $token, 422);
    $below = array_column($strip($read(9004))['below'], 'grid', 'index');
    economyCheck($below === array_fill(10, 3, SurveyLine::OWNED), 'three acquired cells grant exactly 75 owned positions');
    $api->request("nodes/$site/map-buy-preview", $deep, $token, 422);
    $provision = $db->beginTransaction();
    try {
        $template = \common\modules\world\models\NodeTemplate::requireOne(['code' => 'forest-plot']);
        $make = static function ($parent, $code, $p) use ($db, $template) {
            $kind = $code === 'survey-one' ? $template : \common\modules\world\models\NodeTemplate::requireOne(['code' => 'mini-storage-level-' . (1 + (int)$parent->hierarchy_level)]);
            $node = \common\modules\world\models\NodeFactory::create($kind, $parent, 9004, '', $code,
                $code === 'survey-two' ? ['x'=>-2,'y'=>0] : $p, 'constructing');
            // Recreate a pre-reservation collision without bypassing the normal factory in gameplay.
            if ($code === 'survey-two') $node->updateAttributes(['position_x'=>0]);
            $node->status = 'active';
            $node->updateAttributes(['status' => 'active']);
            (new \common\modules\world\models\domain\PlacementProvisioner($db))->openObjectMap($node);
            return $node;
        };
        foreach ([[1,0],[-1,0],[0,1],[0,-1]] as [$dx,$dy]) {
            $side = $db->beginTransaction();
            try {
                $where = ['parent_id'=>$site, 'x'=>$dx, 'y'=>$dy];
                $entry = \common\modules\world\models\domain\SurveyLine::entry($dx,$dy);
                $values = ['state'=>'open','survey_json'=>json_encode(['grid'=>$entry,'entry'=>$entry])];
                if (!$db->createCommand()->update('world_map_cell',$values,$where)->execute()) {
                    $db->createCommand()->insert('world_map_cell',$values+$where+['created_at'=>time(),'updated_at'=>time()])->execute();
                }
                $test = $make(Node::requireOne($site), 'side-test', ['x'=>$dx,'y'=>$dy]);
                $rows = (new \yii\db\Query())->from('world_map_cell')->where(['parent_id'=>$test->id])->all($db);
                economyCheck(count($rows) === 3 && !array_filter($rows,static fn($p) => $p['state']!=='open'
                    || $entry[12+$p['x']+5*$p['y']]!=='2' || (float)$p['price']!==0.0), 'three granted positions face the origin after construction');
                $presence = new \common\modules\world\models\domain\WorldPresence($db);
                if ($presence->timed()) {
                    $db->createCommand()->delete('world_presence',['user_id'=>9004])->execute();
                    $db->createCommand()->insert('world_presence',['user_id'=>9004,'node_id'=>$site,'revision'=>9,'seen_at'=>time()])->execute();
                    foreach ([$test->id=>true,$api->city()=>false] as $dest=>$local) {
                        try { $presence->requireAt(9004,$dest,true); throw new RuntimeException('Expected travel'); }
                        catch (\common\modules\world\support\GameError $e) {
                            economyCheck($e->reason==='TRAVEL_REQUIRED' && (($e->details['local_revision']??null)===9)===$local, 'only a local start offers an exact automatic revision');
                        }
                    }
                }
            } finally { $side->rollBack(); }
        }
        $parentCell = ['parent_id'=>$site] + $point;
        $receipt = json_decode((new \yii\db\Query())->select('survey_json')->from('world_map_cell')->where($parentCell)->scalar($db), true);
        $receipt['below'][12] = ['grid'=>substr_replace(SurveyLine::KNOWN, '2', 17, 1), 'transactions'=>[17=>['price'=>'1.0000']]];
        $db->createCommand()->update('world_map_cell', ['survey_json'=>json_encode($receipt)], $parentCell)->execute();
        $child = $make(Node::requireOne($site), 'survey-one', $point);
        $states = static fn ($id) => array_count_values((new \yii\db\Query())->select('state')->from('world_map_cell')
            ->where(['parent_id' => $id])->column($db));
        $counts = $states($child->id);
        economyCheck(($counts['open'] ?? 0) === 3 && ($counts['discovered'] ?? 0) === 2, 'real child inherits explored strip');
        $check = $db->beginTransaction();
        try {
            $r = $api->quoted("nodes/{$child->id}/map-buy",['x'=>1,'y'=>0,'top_up'=>false],$token);
            economyCheck($r->amount==='0.0000','physical L6 on a paid historic parent has no second fee');
        } finally { $check->rollBack(); }
        $room = $make($child, 'survey-two', ['x' => 0, 'y' => 0]);
        require __DIR__.'/../territory-centre.php';
        $counts = $states($room->id);
        economyCheck($counts === ['open'=>25], 'legacy paid interior and free positions are all owned');
        $other = $make($child, 'survey-three', ['x' => -1, 'y' => 0]);
        economyCheck($states($other->id) === ['open'=>25], 'new interior has 25 owned positions');
        $inside = ['parent_id'=>$room->id];
        $paid = static fn() => (new \yii\db\Query())->from('world_map_cell')->where($inside+['x'=>0,'y'=>1])->one($db);
        $before = $paid();
        economyCheck((float)$before['price'] === 1.0, 'old virtual payment survives provisioning');
        $db->createCommand()->delete('world_map_cell', $inside+['price'=>0])->execute();
        $db->createCommand()->insert('world_map_cell', $inside+['x'=>1,'y'=>0,'state'=>'discovered','created_at'=>time(),'updated_at'=>time()])->execute();
        $legacy = \common\modules\world\models\domain\CampSurvey::forNode($db, $room->getAttributes());
        $bed = ['node_type'=>'BED'] + $room->getAttributes();
        foreach ([0,1] as $unlocked) {
            $interior = \common\modules\world\models\domain\CampSurvey::forNode($db, ['unlocked'=>$unlocked] + $bed);
            $visible = $interior->withInheritedCells([['x'=>1,'y'=>0,'state'=>'discovered']]);
            economyCheck(count($visible) === ($unlocked ? 25 : 1) && $visible[0]['state'] === ($unlocked ? 'open' : 'discovered'),
                'L7 survey respects separate garden entitlement');
        }
        $projected = $legacy->withInheritedCells([$before,['x'=>1,'y'=>0,'state'=>'discovered']]);
        economyCheck(array_count_values(array_column($projected, 'state')) === ['open'=>25]
            && count($states($room->id)) === 2, 'read-only projection of missing and discovered positions');
        $api->request("nodes/{$room->id}/map-buy-preview", ['x'=>1,'y'=>0,'top_up'=>true], $token, 422);
        $grant = new CampInteriorGrants($db);
        $preview = $grant->run();
        economyCheck($preview['added'] >= 23 && $preview['opened'] >= 1 && count($states($room->id)) === 2, 'preview does not write');
        economyCheck($grant->run(true) === $preview && $states($room->id) === ['open'=>25]
            && $grant->run(true)['changed'] === 0 && $paid() === $before, 'replay preserves purchases and adds nothing');
        require __DIR__.'/../camp-survey-grants.php';
    } finally { $provision->rollBack(); }
    $rename = ['expected_name' => Node::requireOne($site)->name, 'name' => 'Западная стоянка'];
    $label = $api->direct("objects/$site/rename", $rename);
    economyCheck($label->node->name === $rename['name'] && in_array($api->city(), $label->changed_node_ids, true), 'the parent sees the new site name');

    $api->supply('world-cooked-carrot', 2, 9004);
    $food = ['code' => 'world-cooked-carrot', 'health_revision' => WorldFood::state($db, 9004)['revision']];
    $meal = $api->direct('economy/food', $food);
    economyCheck($meal->health->revision === $food['health_revision'] + 1
        && $api->request('economy/food', $food, $token, 409, 'fixture-stale-food')->code === 'HEALTH_CHANGED',
        'eating advances the health revision and does not consume another portion on retry');

    $api->manager('p-admin');
    $api->publishProfile();
    $db->createCommand()->insert('user', ['id' => 9051, 'username' => 'bot'])->execute();
    $db->createCommand()->insert('persone', ['id' => 9051, 'user_id' => 9051, 'credit' => '5000.0000', 'balance' => '0.0000'])->execute();
    (new NpcInfrastructure($db))->install(9001);
    $node = (int)NpcCanteen::place($db)['id'];
    $db->createCommand()->insert('world_presence', ['user_id' => 9004, 'node_id' => $node, 'revision' => 1, 'seen_at' => time()])->execute();
    $offer = AutomationElixir::offer($db, $node);
    $elixir = $api->direct('economy/buy-elixir', ['node_id' => $node, 'unit_price' => $offer['unit_price']]);
    economyCheck($elixir->paid_cr === $offer['unit_price'] && $elixir->quantity === 1, 'exactly one dose at the displayed price');
};
