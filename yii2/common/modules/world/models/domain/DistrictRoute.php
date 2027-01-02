<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection, Query};

/** Resolve both addresses in the active world. No route is inferred from the camera. */
final class DistrictRoute
{
    public function __construct(private Connection $db,private int $world) {}

    public function settlement(int $node): ?array
    {
        $cities=(new Query())->select(['s.id','s.name'])->from(['c'=>'world_node_closure'])
            ->innerJoin(['s'=>'world_node'],'s.id=c.ancestor_id')
            ->where(['c.descendant_id'=>$node,'s.node_type'=>'SETTLEMENT','s.root_id'=>$this->world,
                's.status'=>'active','s.visibility'=>'public'])->limit(2)->all($this->db);
        return count($cities)===1 ? $cities[0] : null;
    }

    public function resident(int $user,int $city): bool
    {
        return (new Query())->from(['m'=>'world_membership'])->innerJoin(['c'=>'world_node_closure'],'c.descendant_id=m.starter_site_id')
            ->innerJoin(['n'=>'world_node'],'n.id=m.starter_site_id AND n.root_id=m.world_id')
            ->where(['m.world_id'=>$this->world,'m.user_id'=>$user,'c.ancestor_id'=>$city,'n.status'=>'active'])->exists($this->db);
    }

    public function kitchen(int $node): ?array
    {
        $row=Node::visibleTo(0)->andWhere(['id'=>$node,'root_id'=>$this->world,'node_type'=>'BUILDING',
            'status'=>'active','operational_status'=>'active','visibility'=>'public',
            'template_id'=>(new Query())->select('id')->from('world_template')->where(['code'=>'field-kitchen'])])
            ->asArray()->one($this->db);
        return $row && NodeAvailability::activePath($this->db,$node) ? $this->settlement($node) : null;
    }

    /** Same passage and survey as an actual movement. The fee is per half regional cell,
     * 6–9 transport units and three units of loading. Never shorten the actual walk. */
    public function plan(int $origin,int $dest,int $carrier): ?array
    {
        // A missing/stale physical address must never become a payable shortcut.
        $visible=(new PublicAtlas($this->db))->storyTargets($this->world,[$origin,$dest]);
        if (!isset($visible[$origin],$visible[$dest])) return null;
        $from=$this->kitchen($origin);
        $to=$this->kitchen($dest);
        if (!$from || !$to || $from['id']===$to['id'] || !NpcCanteen::catalog($this->db,$origin)) return null;
        $walk=new WorldWalk($this->db);
        $start=['node_id'=>$origin,'position'=>$walk->anchor($origin),'journey'=>null];
        $end=WorldWalk::route($start['position'],$walk->anchor($dest),$dest,false);
        $points=(new WalkPassage($this->db,$carrier))->path($start,$end,$segments,$via);
        if ($via || $points===[] || ($points===null && (new YardCrossing($this->db))->barrier($start,$end))) return null;
        $distance=$points ? WorldWalk::length($points) : $end['distance_mm'];
        $step=intdiv(WalkGeometry::step(['node_type'=>'REGION'],null),2);
        $units=max(6,(int)ceil($distance/$step));
        if ($distance<=0 || $units>9) return null;
        $fee=Money::parse('1')->add(Money::parse('0.25')->multiply($units));
        $fingerprint=[$this->world,$origin,$from['id'],$dest,$to['id'],$start,$end,$points,$segments,$fee->decimal()];
        return ['route'=>hash('sha256',json_encode($fingerprint,JSON_THROW_ON_ERROR)),
            'distance_mm'=>(int)round($distance),'seconds'=>$points ? (int)ceil($distance/$end['speed_mm_s']) : $end['duration_seconds'],
            'fee'=>$fee->decimal()];
    }
}
