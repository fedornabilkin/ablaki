<?php
use common\modules\world\models\domain\WorldActivity;
use common\modules\world\models\domain\PublicAtlas;
use common\modules\world\support\GameError;
use yii\db\Query;

/** Exercise HTTP and the projection used by RealtimeController on a disposable snapshot. */
function checkPublicPlacement(int $site, int $child): void
{
    $db = Yii::$app->db;
    foreach ([null, 'fresh-member', 'craft-test'] as $who) {
        economyCheck(fixtureApiRequest('GET', 'v1/world/atlas', $who, ['id'=>(string)$child])[0] === 200, 'public path can be opened');
    }
    $tx = $db->beginTransaction();
    try {
        $row = (new Query())->from('world_node')->where(['id'=>$site])->one($db);
        $cell = ['parent_id'=>$row['parent_id'], 'x'=>$row['position_x'], 'y'=>$row['position_y']];
        $atlas = new PublicAtlas($db);
        $feed = new WorldActivity($db);
        $event = ['type'=>'world.character.departed','version'=>1,'world_id'=>(int)$row['root_id'],
            'node_id'=>$child, 'node_name'=>'Открытая площадка', 'server_time'=>time(), 'actor'=>null, 'items'=>[]];
        $feed->append('atlas-placement-test', 'object', $event, null);
        $latest = static fn() => $feed->history(0, 'chronicle', null)['items'][0];
        $plain = static function () use ($latest) {
            $entry = $latest();
            economyCheck(array_key_exists('map_node_id', $entry) && $entry['map_node_id'] === null
                && $entry['node_id'] === $entry['world_id'] && $entry['node_id'] > 0 && $entry['node_name'] === 'Открытая площадка', 'unmapped story is text only');
        };
        $denied = static function ($id) use ($atlas) {
            try { $atlas->page($id); }
            catch (GameError $error) { return $error->status === 404; }
            return false;
        };
        $deny = static function () use ($site, $child, $row, $denied, $atlas) {
            economyCheck($denied($site) && $denied($child), 'incomplete placement is not an access grant');
            economyCheck(!in_array($site, array_column($atlas->page((int)$row['parent_id'])['items'], 'id')), 'invalid placement absent from parent');
        };
        $outside = $db->beginTransaction();
        try {
            $db->createCommand()->update('world_node', ['visibility'=>'private','label'=>'NEVER_PUBLIC'], ['id'=>$site])->execute();
            $city = (int)$row['parent_id'];
            $read = static function () use ($atlas, $city, $row, $denied, $site, $child) {
                $view = json_decode(json_encode($atlas->page($city), JSON_THROW_ON_ERROR));
                economyCheck($denied($site) && $denied($child) && !str_contains(json_encode($view),'NEVER_PUBLIC'),
                    'outdoor views never authorize the private camp or a public descendant');
                foreach ($view->exteriors as $shape) {
                    if ($shape->x===$row['position_x'] && $shape->y===$row['position_y']) return $shape;
                }
                return null;
            };
            $shape = $read();
            economyCheck($shape && isset($shape->yard) && count((array)$shape)===3 && count((array)$shape->yard)===2,
                'an open camp anchor exposes only an anonymous outdoor view');
            $point = (new Query())->select(['x'=>'position_x','y'=>'position_y'])->from('world_node')->where(['id'=>$child])->one($db);
            $find = static function () use ($read, $point) {
                foreach ($read()->yard->items as $item) if ($item->x===$point['x'] && $item->y===$point['y']) return (array)$item;
                return null;
            };
            economyCheck($find()===$point+['kind'=>'forest'], 'ordinary outdoor object uses its public template only');
            $db->createCommand()->update('world_node', ['visibility'=>'private','label'=>'NEVER_PUBLIC'], ['id'=>$child])->execute();
            economyCheck($find()===$point, 'a private object contributes a nameless shape only');
            $db->createCommand()->update('world_map_cell',['state'=>'closed'],['parent_id'=>$site]+$point)->execute();
            economyCheck(!$find(), 'closed positions have no shape');
            $db->createCommand()->update('world_map_cell',['x'=>900000],$cell)->execute();
            economyCheck(!$read(), 'a missing parent anchor hides the whole yard');
        } finally {
            $outside->rollBack();
        }
        foreach (['closed','discovered'] as $state) {
            $db->createCommand()->update('world_map_cell', ['state'=>$state], $cell)->execute();
            $deny();
        }
        $db->createCommand()->update('world_map_cell', ['state'=>'open', 'x'=>900000], $cell)->execute();
        $deny();
        $plain();
        $db->createCommand()->update('world_map_cell', ['x'=>$cell['x']], ['parent_id'=>$cell['parent_id'],'y'=>$cell['y'],'x'=>900000])->execute();
        $story = $latest();
        economyCheck($story['map_node_id'] === $child && $story['node_id'] === $child, 'public target rechecked after restoration');
        $db->createCommand()->update('world_node', ['node_type'=>'CHEST'], ['id'=>$child])->execute();
        $plain();
        $replay = $feed->history(0, 'chronicle', null, null, $story['cursor'] - 1);
        economyCheck($replay['items'] === [$latest()], 'replay and initial page agree on public targets');
        $db->createCommand()->delete('world_node_closure', ['descendant_id'=>$site, 'ancestor_id'=>$row['parent_id']])->execute();
        economyCheck($denied($site), 'partial ancestry must not bypass placement checks');
    } finally {
        $tx->rollBack();
    }
}
