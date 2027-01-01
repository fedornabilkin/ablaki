<?php
namespace common\modules\world\models\domain;

use yii\db\{Connection, Query};

/** A request-local graph of physical yards. Vertices include the map ID, even at coincident world positions. */
final class YardRoute
{
    private array $maps = [];
    private array $floor = [];
    private array $seams = [];
    private array $occupied = [];
    private array $transit = [];

    public function __construct(private Connection $db, private int $user, private array $origin) {}

    private static function key(int $id, int $x, int $y): string { return "$id:$x:$y"; }

    private function load(int $camp, array $ids): void
    {
        $query = (new Query())->from(['n'=>'world_node'])->where(['n.parent_id'=>$camp, 'n.status'=>'active',
            'n.node_type'=>['PLOT','BUILDING']]);
        if (count($ids)===1) $query->andWhere(['n.id'=>$ids]);
        $rows = (new WorldAccessPolicy($this->user))->filter($query)->select(['n.id','n.position_x','n.position_y',
            'n.map_origin_x','n.map_origin_y','n.map_width','n.map_height','n.footprint_json','n.settings_json'])
            ->limit(501)->all($this->db);
        if (!$rows || count($rows)>500) return;
        $cells = (new Query())->from('world_map_cell')->where(['parent_id'=>[$camp,...array_column($rows,'id')],
            'state'=>['open','discovered']])->select(['parent_id','x','y'])->limit(5001)->all($this->db);
        if (count($cells)>5000) return;
        foreach ($cells as $p) $this->floor[self::key($p['parent_id'],$p['x'],$p['y'])]=true;
        $tiles=[];
        foreach ($rows as $n) {
            $id=(int)$n['id']; $x=(int)$n['position_x']; $y=(int)$n['position_y'];
            if (!isset($this->floor[self::key($camp,$x,$y)]) || $n['map_width']>100 || $n['map_height']>100) continue;
            // Multi-cell entrances are handled by WalkPassage. Never use a footprint as a shortcut.
            if ($n['footprint_json'] || !empty(json_decode($n['settings_json'] ?? '',true)['walk_entrances'])) continue;
            $tiles[$x][$y]=$id;
            $this->maps[$id]=$n;
            $centre=self::key($id,0,0);
            $this->occupied[$centre]=$id;
            $this->transit[$centre]=$id;
        }
        if (!$this->maps) return;
        $maps=array_keys($this->maps);
        // Keep even inaccessible footprints as obstacles. The right to walk past an
        // active building on the street does not confer entry or a free destination.
        $visible=(new WorldAccessPolicy($this->user))->filter((new Query())->from(['n'=>'world_node'])
            ->where(['n.parent_id'=>$maps,'n.status'=>'active']))->select('n.id');
        $objects=(new Query())->from(['o'=>'world_node'])->leftJoin(['v'=>$visible],'v.id=o.id')
            ->where(['o.parent_id'=>$maps])->andWhere(['<>','o.status','archived'])
            ->select(['o.id','o.parent_id','o.position_x','o.position_y','o.footprint_json','o.settings_json',
                'o.node_type','o.unlocked','accessible'=>'v.id'])->limit(5001)->all($this->db);
        if (count($objects)>5000) { $this->maps=[]; return; }
        foreach ($objects as $o) {
            $simple=$o['accessible'] && !$o['footprint_json'] && ($o['node_type']!=='BED' || $o['unlocked'])
                && empty(json_decode($o['settings_json'] ?? '',true)['walk_entrances']);
            foreach (WorldMapGeometry::cells($o['footprint_json'],$o['position_x'],$o['position_y']) as $p) {
                $key=self::key($o['parent_id'],$p['x'],$p['y']);
                if ($simple && !isset($this->occupied[$key])) $this->transit[$key]=(int)$o['id'];
                $this->occupied[$key]=(int)$o['id'];
            }
        }
        if (isset($this->db->getTableSchema('craft_storage')->columns['node_id'])) {
            $items=(new Query())->from(['s'=>'craft_storage'])->innerJoin(['i'=>'craft_inventory'],'i.storage_id=s.id')
                ->where(['s.node_id'=>$maps,'s.kind'=>'placement','s.status'=>'active'])->andWhere(['>','i.item_quantity',0])
                ->select(['s.node_id','i.slot'])->limit(5001)->all($this->db);
            if (count($items)>5000) { $this->maps=[]; return; }
            foreach ($items as $item) {
                $map=$this->maps[$item['node_id']]; $i=$item['slot']-1;
                $this->occupied[self::key($item['node_id'],$map['map_origin_x']+$i%$map['map_width'],
                    $map['map_origin_y']+intdiv($i,$map['map_width']))]=-1;
            }
        }
        foreach ($this->maps as $id=>$map) {
            foreach ([[1,0],[0,1]] as [$dx,$dy]) {
                $other=$tiles[$map['position_x']+$dx][$map['position_y']+$dy] ?? null;
                if (!$other) continue;
                $next=$this->maps[$other];
                $axis=$dx?'map_height':'map_width';
                foreach (WalkGeometry::overlaps($map[$axis],$next[$axis]) as [$i,$j,$mid]) {
                    $a=[$id,...WalkGeometry::edge($map,$dx,$dy,$i)];
                    $b=[$other,...WalkGeometry::edge($next,-$dx,-$dy,$j)];
                    $centre=$this->position([$id,0,0]);
                    $cross=[(int)round($centre[0]+10000*($dx/2+$dy*($mid-.5))),
                        (int)round($centre[1]+10000*($dy/2+$dx*($mid-.5)))];
                    $this->seams[self::key(...$a)][]=[$b,$cross];
                    $this->seams[self::key(...$b)][]=[$a,$cross];
                }
            }
        }
    }

    private function position(array $at): array
    {
        [$id,$x,$y]=$at; $n=$this->maps[$id];
        return [$this->origin[0]+10000*$n['position_x']+WorldWalk::YARD_STEP_MM*$x,
            $this->origin[1]+10000*$n['position_y']+WorldWalk::YARD_STEP_MM*$y];
    }

    private function allows(array $at, ?int $object=null): bool
    {
        [$id,$x,$y]=$at; $key=self::key(...$at);
        return isset($this->maps[$id],$this->floor[$key]) && WorldLayout::contains($this->maps[$id],$x,$y)
            && (!isset($this->occupied[$key]) || $this->occupied[$key]===$object);
    }

    private function canPass(array $at): bool
    {
        return $this->allows($at,$this->transit[self::key(...$at)] ?? null);
    }

    /** An existing L5 meeting point is a separate trip, never an invented L6 edge.
     * Only established, open entrances of standard single-tile yards can use it. */
    public function connectsToCamp(int $camp, int $id): bool
    {
        $n=$this->maps[$id] ?? null;
        if (!$n || $n['map_width']!=5 || $n['map_height']!=5 || $n['map_origin_x']!=-2 || $n['map_origin_y']!=-2
            || (!$n['position_x'] && !$n['position_y']) || !$this->allows([$id,0,0],$id)) return false;
        foreach (WalkGeometry::SIDES as [$dx,$dy]) {
            if ($this->canPass([$id,$dx,$dy]) && $this->canPass([$id,2*$dx,2*$dy])
                && isset($this->floor[self::key($camp,$n['position_x']+$dx,$n['position_y']+$dy)])) return true;
        }
        return false;
    }

    /** Dijkstra with true millimetre costs across unequal borders. Both endpoints are checked separately from transit. */
    public function find(int $camp, array $from, array $to, ?int $source, ?int $target, ?array &$segments): array
    {
        $this->load($camp,array_unique([$from[0],$to[0]]));
        if (!$this->allows($from,$source) || !$this->allows($to,$target)) return [];
        $queue=new \SplPriorityQueue();
        $queue->insert($from,0);
        $start=self::key(...$from); $finish=self::key(...$to);
        $dist=[$start=>0]; $previous=[]; $seen=[];
        while (!$queue->isEmpty()) {
            $at=$queue->extract(); $key=self::key(...$at);
            if (isset($seen[$key])) continue;
            if ($key===$finish) break;
            $seen[$key]=true;
            [$id,$x,$y]=$at;
            $edges=$this->seams[$key] ?? [];
            foreach (WalkGeometry::SIDES as [$dx,$dy]) $edges[]=[[$id,$x+$dx,$y+$dy],null];
            foreach ($edges as [$next,$cross]) {
                $k=self::key(...$next);
                if (isset($seen[$k]) || ($k!==$finish && !$this->canPass($next))) continue;
                $cost=$cross ? WorldWalk::length([$this->position($at),$cross,$this->position($next)]) : WorldWalk::YARD_STEP_MM;
                if ($dist[$key]+$cost>=($dist[$k] ?? INF)) continue;
                $dist[$k]=$dist[$key]+$cost;
                $previous[$k]=[$at,$cross];
                $queue->insert($next,-$dist[$k]);
            }
        }
        if (!isset($dist[$finish])) return [];
        $edges=[];
        for ($end=$to; $end!==$from; $end=$at) {
            [$at,$cross]=$previous[self::key(...$end)];
            $edges[]=[$at,$cross,$end];
        }
        $points=[$this->position($from)]; $segments=[];
        foreach (array_reverse($edges) as [$a,$cross,$b]) {
            if ($cross) { $points[]=$cross; $segments[]=$a[0]; }
            $points[]=$this->position($b); $segments[]=$b[0];
        }
        return count($segments)<=80 ? $points : [];
    }
}
