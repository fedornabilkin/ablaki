<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\WorldTime;
use common\modules\world\support\GameError;
use yii\db\{Connection,Query};

/** Transport is a claim on existing paid units, never another copy of the roots.
 * Serialised by the same user/registry locks as the pantry and canonical inventory. */
final class DryingCargo
{
    private const TABLE='world_drying_cargo';

    public function __construct(private Connection $db, private int $world, private int $user, private int $node) {}

    public static function installed(Connection $db): bool
    {
        return $db->getTableSchema(self::TABLE)!==null;
    }

    // Any debit from a mixed stack consumes its oldest paid units first. Protect the
    // stack against debits, including movements, until release. Additions are harmless.
    public static function holds(array $ids): Query
    {
        return (new Query())->select(['inventory_id'=>'i.id','quantity'=>'i.item_quantity'])->from(['i'=>'craft_inventory'])
            ->where(['i.id'=>$ids])->andWhere(['exists',(new Query())->from(['c'=>self::TABLE])
                ->innerJoin(['p'=>'world_presence'],'p.user_id=c.user_id AND p.revision=c.revision AND p.node_id=c.node_id')
                ->where('c.active_inventory=i.id')->andWhere(['>','c.expires_at',time()])]);
    }

    private function active(): ?array
    {
        if (!self::installed($this->db)) return null;
        return (new Query())->from(self::TABLE)->where(['user_id'=>$this->user,'node_id'=>$this->node,
            'world_id'=>$this->world,'closed_at'=>null])->andWhere(['>','expires_at',time()])->one($this->db) ?: null;
    }

    public static function rerouted(Connection $db, int $user, ?string $op): void
    {
        if (self::installed($db)) {
            $db->createCommand()->update(self::TABLE,['active_inventory'=>null,'active_root'=>null,'closed_at'=>time(),
                'reason'=>'rerouted','close_op'=>$op],['user_id'=>$user,'closed_at'=>null])->execute();
        }
    }

    public function release(string $token, string $op, string $reason): void
    {
        if (!self::installed($this->db) || $this->db->createCommand()->update(self::TABLE,[
            'active_inventory'=>null,'active_root'=>null,'closed_at'=>time(),'reason'=>$reason,'close_op'=>$op],
            ['operation'=>$token,'user_id'=>$this->user,'node_id'=>$this->node,'world_id'=>$this->world,
                'closed_at'=>null])->execute()!==DryingPlan::ROOTS) $this->changed();
    }

    private function changed(): never
    {
        throw new GameError('PANTRY_CHANGED','Проверьте маршрут и оплаченные партии заново.',409);
    }

    private function enoughTime(int $arrival, int $expires): bool
    {
        return WorldTime::gameAt($this->db,$expires-1)-WorldTime::gameAt($this->db,$arrival)>=180;
    }

    /** No account, coordinates, units or transfer IDs leave this boundary. */
    public function view(array &$dry): ?array
    {
        if (!self::installed($this->db)) return null;
        $presence=new WorldPresence($this->db);
        if (!$presence->timed()) return null;
        $held=$this->active();
        if (!$held && !isset($dry['terms'])) return null;
        $current=$presence->current($this->user);
        if ($held) {
            $arrival=(int)$held['arrives_at'];
            $expires=(int)$held['expires_at'];
            $same=(int)$held['revision']===$current['revision'];
            $walking=$same && ($current['journey']['target_node_id']??null)===$this->node;
            $arrived=$same && !$current['journey'] && $current['node_id']===$this->node && time()>=$arrival;
            if (!$arrived || !$this->enoughTime(time(),$expires) || ($dry['terms']??null)!==$held['terms']) {
                $dry=['roots'=>$dry['roots'],'problem'=>$walking ? 'IN_TRANSIT' : ($dry['problem']??'CARGO_CHANGED')];
            } else {
                $dry['terms']=hash('sha256','unload|'.$held['operation'].'|'.$dry['terms']);
            }
            return ['state'=>$walking ? 'walking' : ($arrived ? 'arrived' : 'interrupted'),
                'token'=>$held['operation'],'arrives_at'=>$arrival,'expires_at'=>$expires];
        }
        if ($current['node_id']===$this->node || !$current['position']) return null;
        if ($current['journey'] || $presence->working($this->user,time())) {
            $dry=['roots'=>$dry['roots'],'problem'=>'CARGO_BUSY'];
            return null;
        }
        $route=$presence->state($this->user,$this->node)['destination']??[];
        $seconds=$route['duration_seconds']??0;
        if (isset($route['blocked']) || !$seconds) {
            $dry=['roots'=>$dry['roots'],'problem'=>'NO_ROUTE'];
            return null;
        }
        $expires=min(array_column($dry['units'],'harvested_at'))+GardenHarvest::FRESH_SECONDS;
        if (!$this->enoughTime(time()+$seconds,$expires)) {
            $dry=['roots'=>$dry['roots'],'problem'=>'TOO_LATE'];
            return null;
        }
        $token=hash('sha256',implode('|',['carry-v1',$dry['terms'],$this->node,$current['revision'],$route['distance_mm'],$seconds]));
        return ['state'=>'offer','token'=>$token,'seconds'=>$seconds,'price'=>$dry['price'],'expires_at'=>$expires];
    }

    public function depart(array $dry, string $token, string $op): array
    {
        $offer=$this->view($dry);
        if (($offer['state']??null)!=='offer' || !hash_equals($offer['token'],$token)) $this->changed();
        $presence=new WorldPresence($this->db);
        $where=$presence->current($this->user);
        $arrival=$presence->visit($this->user,$this->node,$where['revision'],false,false,$op)['current'];
        $journey=$arrival['journey']??null;
        if (!$journey || $journey['target_node_id']!==$this->node
            || $journey['arrives_at']-$journey['started_at']!==$offer['seconds']
            || !$this->enoughTime($journey['arrives_at'],$offer['expires_at'])) $this->changed();
        $rows=[];
        foreach ($dry['units'] as $unit) {
            $rows[]=[$this->world,$this->user,$this->node,$arrival['revision'],$op,$dry['terms'],$unit['id'],$unit['id'],
                $unit['active_inventory'],$journey['arrives_at'],$offer['expires_at']];
        }
        $this->db->createCommand()->batchInsert(self::TABLE,['world_id','user_id','node_id','revision','operation','terms',
            'root_id','active_root','active_inventory','arrives_at','expires_at'],$rows)->execute();
        return ['changed_storage_ids'=>[$dry['id']]];
    }

    public function confirm(array $quote, string $token, string $op): void
    {
        $held=$this->active();
        if (!$held) return;
        $view=$this->view($quote);
        if (($view['state']??null)!=='arrived' || !isset($quote['terms']) || !hash_equals($quote['terms'],$token)) $this->changed();
        $this->release($held['operation'],$op,'delivered');
    }

    public function reserved(): bool
    {
        return $this->active()!==null;
    }
}
