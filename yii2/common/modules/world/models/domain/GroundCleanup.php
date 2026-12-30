<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage};
use common\modules\world\support\GameError;
use yii\db\{Connection, Query};
use yii\web\HttpException;

/** One decision under the automation worker's owner and world locks. Never reserve against a player. */
final class GroundCleanup
{
    public function __construct(private readonly Connection $db) {}

    private function save(array $key, array $values): void
    {
        // The world lock serialises this decision. PostgreSQL has two distinct unique indexes.
        if ((new Query())->from('world_cleanup')->where($key)->exists($this->db)) {
            $this->db->createCommand()->update('world_cleanup',$values,$key)->execute();
        } else {
            $this->db->createCommand()->insert('world_cleanup',$key+$values)->execute();
        }
    }

    private function city(int $node): int
    {
        return (int)(new Query())->from(['b'=>'world_node_closure'])
            ->innerJoin(['n'=>'world_node'], 'n.id=b.ancestor_id')
            ->where(['n.node_type'=>'SETTLEMENT','n.status'=>'active','b.descendant_id'=>$node])
            ->orderBy('b.distance')->select('n.id')->scalar($this->db);
    }

    public function step(int $user, int $site, string $operation, bool $bot, int $seen): ?array
    {
        $db = $this->db;
        if (!$db->getTransaction()) throw new \LogicException('Worker transaction required');
        if (!$db->getTableSchema('world_cleanup')) return null;
        $key = ['user_id'=>$user];
        $job = (new Query())->from('world_cleanup')->where($key)->one($db);
        if (!$job && !(new Query())->from('world_ground_item')->where(['voluntary'=>1])->exists($db)) return null;
        $presence = new WorldPresence($db);
        $current = $presence->current($user);
        if (!$current['node_id'] || !isset($current['position']) || $current['journey'] || $presence->working($user,time())) return null;
        $city = $this->city($site);
        if (!$city || $city !== $this->city($current['node_id'])) return null;
        $dump = (int)(new Query())->select('id')->from('world_node')
            ->where(['parent_id'=>$city,'code'=>'npc-public-dump','plot_kind'=>'dump','status'=>'active','visibility'=>'public'])->scalar($db);
        if (!$dump) return null;
        $ground = new WorldGround($db,$operation);
        try {
            return $db->transaction(function () use ($db,$user,$presence,$current,$city,$dump,$job,$key,$ground,$bot,$seen) {
                $now = time();
                $travel = function (int $node) use ($user,$presence,$current) {
                    $presence->visit($user,$node,$current['revision'], false, offline: true);
                    return ['travel',$node,null];
                };
                if ($job && ((int)$job['city_id'] !== $city || (!$job['cargo_json'] && $job['expires_at'] <= $now))) {
                    $db->createCommand()->delete('world_cleanup',$key)->execute();
                    $job = null;
                }
                if ($job && $job['cargo_json']) {
                    $cargo = json_decode($job['cargo_json'],true,flags: JSON_THROW_ON_ERROR);
                    // No automatic disposal after manual intervention or any change to the carried stack.
                    if ($seen >= $cargo['picked'] || !(new Query())->from('craft_inventory')
                        ->where(['id'=>$cargo['id'],'user_id'=>$user,'revision'=>$cargo['revision'],'item_id'=>$cargo['item']])->exists($db)) {
                        $db->createCommand()->delete('world_cleanup',$key)->execute();
                        return null;
                    }
                    if ($current['node_id'] !== $dump) return $travel($dump);
                    $ground->interact($user,$dump,$cargo['id'],$cargo['revision'],$cargo['count'],true);
                    $db->createCommand()->delete('world_cleanup',$key)->execute();
                    return ['cleanup_delivered',$dump,null];
                }
                $lots = (new Query())->select(['g.*','i.item_id','i.item_quantity','i.revision'])
                    ->from(['g'=>'world_ground_item'])->innerJoin(['i'=>'craft_inventory'],'i.id=g.inventory_id')
                    ->innerJoin(['b'=>'world_node_closure'],'b.descendant_id=g.node_id')
                    ->innerJoin(['n'=>'world_node'],'n.id=g.node_id')
                    ->leftJoin(['claim'=>'world_cleanup'],'claim.lot_id=g.inventory_id')
                    ->where(['g.voluntary'=>1,'b.ancestor_id'=>$city,'n.status'=>'active','n.visibility'=>'public',
                        'g.world_id'=>$current['position']['world_id'],'i.user_id'=>null])
                    ->andWhere(['<>','g.node_id',$dump])->andWhere(['>','i.item_quantity',0])
                    ->andWhere(['or',['claim.user_id'=>null],['claim.user_id'=>$user],['<=','claim.expires_at',$now]]);
                if ($job) $lots->andWhere(['g.inventory_id'=>$job['lot_id']]);
                elseif (!$bot) $lots->andWhere(['<=','g.created_at',$now-90]);
                $rows = $lots->orderBy(['g.created_at'=>SORT_ASC,'g.inventory_id'=>SORT_ASC])->limit(12)->all($db);
                if (!$rows && $job) $db->createCommand()->delete('world_cleanup',$key)->execute();
                if (!$rows) return null;
                $pack = $ground->pack($user);
                $inventory = new CanonicalInventory(new CraftStorage($db));
                foreach ($rows as $lot) {
                    $node = (int)$lot['node_id'];
                    if (!NodeAvailability::activePath($db,$node) || $this->city($node) !== $city) continue;
                    $anchor = (new WorldWalk($db))->anchor($node);
                    if ($lot['x_mm'] != $anchor['x_mm'] || $lot['y_mm'] != $anchor['y_mm']) continue;
                    $item = (new Query())->from('craft_item')->where(['id'=>$lot['item_id']])->one($db);
                    if (!$item || !$item['destroyable'] || $item['code'] === ShelterCatalog::CODE) continue;
                    $plan = $inventory->planCraft([], $pack, [], [], $item, (int)$lot['item_quantity']);
                    // One destination stack per trip. Tracked equipment must not merge with the carrier's own units.
                    $grant = $plan['grant'][0] ?? null;
                    if (!$grant || ($grant['inventory_id'] && (new Query())->from('craft_equipment_instance')
                        ->where(['inventory_id'=>$lot['inventory_id']])->exists($db))) continue;
                    if ($current['node_id'] !== $node) {
                        $travel($node);
                        $arrival = $presence->current($user)['journey']['arrives_at'] ?? $now;
                        $db->createCommand()->delete('world_cleanup',['and',['lot_id'=>$lot['inventory_id']],['<=','expires_at',$now]])->execute();
                        $values = ['city_id'=>$city,'lot_id'=>$lot['inventory_id'],'expires_at'=>$arrival+120];
                        $this->save($key, $values);
                        return ['travel',$node,null];
                    }
                    $ground->interact($user,$node,(int)$lot['inventory_id'],(int)$lot['revision'],$grant['quantity'],false);
                    $received = (new Query())->from('craft_inventory')->where(['storage_id'=>$pack['id'],'user_id'=>$user,
                        'slot'=>$grant['position'],'item_id'=>$lot['item_id']])->one($db);
                    if (!$received) throw new \RuntimeException('Untracked cleanup cargo');
                    $cargo = ['picked'=>$now,'id'=>(int)$received['id'],'revision'=>(int)$received['revision'],
                        'item'=>(int)$lot['item_id'],'count'=>$grant['quantity']];
                    $values = ['city_id'=>$city,'lot_id'=>null,'expires_at'=>0,'cargo_json'=>json_encode($cargo,JSON_THROW_ON_ERROR)];
                    $this->save($key, $values);
                    return ['cleanup_collected',$node,null];
                }
                return null;
            });
        } catch (GameError|HttpException $e) {
            // A changed right, full pack or stale claim must not poison the automation queue.
            $db->createCommand()->delete('world_cleanup',$key)->execute();
            return null;
        }
    }
}
