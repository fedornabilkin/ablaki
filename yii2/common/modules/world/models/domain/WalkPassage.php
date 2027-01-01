<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\GameError;
use yii\db\{Connection,Query};

/** Resolve physical addresses, not just projected points. All intermediate coordinates stay server-side. */
final class WalkPassage
{
    private array $nodes = [];
    private array $cells = [];
    private array $origins = [];
    private array $levels = [];
    private array $doors = [];

    public function __construct(private Connection $db, private int $user) {}

    /** null = existing straight route, [] = no authorised passage, otherwise an ordered line in millimetres. */
    public function path(array $current, array $route, ?array &$segments=null, ?int &$via=null): ?array
    {
        $cellTrip=isset($current['cell']) || isset($route['cell']);
        if (!$current['position'] || !isset($this->db->getTableSchema('world_map_cell')->columns['survey_json'],
            $this->db->getTableSchema('world_node')->columns['hierarchy_level'])) return $cellTrip ? [] : null;
        if (!isset($this->db->getTableSchema('world_presence')->columns['walk_path_json']))
            return $cellTrip ? [] : null;
        $from = $current['cell']['yard'] ?? $current['node_id'];
        $to = $route['node_id'];
        if (!$from && $current['journey']) {
            // An in-flight crossing must not be re-routed straight through the wall.
            $row = (new Query())->from('world_presence')->where(['user_id'=>$this->user,'revision'=>$current['revision']])->one($this->db);
            $snap = $row ? WorldWalk::snapshot($row) : null;
            if ($snap) {
                if ($to !== $snap['source'] || ($route['cell'] ?? null)!==($snap['source_cell'] ?? null)) return [];
                $original = ['node_id'=>$to, 'position'=>$route['position'], 'journey'=>null,'cell'=>$snap['source_cell'] ?? null];
                $check = $this->path($original,['node_id'=>$snap['target'],'position'=>$current['journey']['to'],
                    'cell'=>$snap['cell'] ?? null],$checked);
                if ($check !== $snap['points']) return [];
                $p = $current['journey'];
                $elapsed = max(0, time()-$p['started_at'])/max(1,$p['arrives_at']-$p['started_at']);
                $left = WorldWalk::length($check)*$elapsed;
                $prefix = [$check[0]];
                foreach (array_slice($check,1) as $point) {
                    $left -= WorldWalk::length([end($prefix),$point]);
                    if ($left<=0) break;
                    $prefix[] = $point;
                }
                if ($checked) $segments=array_reverse(array_slice($checked,0,count($prefix)));
                return [self::point($current['position']), ...array_reverse($prefix)];
            }
        }
        $ids = array_filter([$from,$to]);
        $query = (new Query())->from(['n'=>'world_node'])->where(['n.id'=>(new Query())->select('ancestor_id')
            ->from('world_node_closure')->where(['descendant_id'=>$ids])]);
        $this->nodes = (new WorldAccessPolicy($this->user))->filter($query)
            ->select(['n.id','n.node_type','n.parent_id','n.plot_kind','n.position_x','n.position_y','n.status','n.footprint_json',
                'n.map_width','n.map_height','n.map_origin_x','n.map_origin_y','n.settings_json','n.unlocked'])
            ->orderBy('n.depth')->indexBy('id')->all($this->db);
        foreach ($this->nodes as $id=>$row) {
            $parent = (int)$row['parent_id'];
            if ($parent && !isset($this->origins[$parent])) return [];
            if ($row['status']!=='active' && $id!==$from) return [];
            $level = $this->levels[$parent] ?? 0;
            $this->levels[$id] = $row['plot_kind']==='campsite' ? 5 : ($level ? $level+1 : 0);
            $this->origins[$id] = $parent ? $this->cell($parent,self::address($row)) : [0,0];
            if ($row['node_type']==='COUNTRY') {
                $this->origins[$id] = [$row['position_x']*50000000,$row['position_y']*50000000];
            }
        }
        if (!isset($this->nodes[$to]) || ($from && !isset($this->nodes[$from]))) return [];
        $a = $from ? $this->branch($from) : [];
        $b = $this->branch($to);
        $common = null;
        while ($a && $b && $a[0]===$b[0]) { $common = array_shift($a); array_shift($b); }
        $left = self::point($current['position']);
        $right = self::point($route['position']);
        try {
            foreach (array_filter(array_merge([$common],$a,$b)) as $id) {
                $n=$this->nodes[$id];
                $entries=WalkGeometry::doors($n);
                $this->doors[$id]=$entries;
                if (!$entries && $n['footprint_json'] && $id!==$common
                    && count(WorldMapGeometry::cells($n['footprint_json'],(int)$n['position_x'],(int)$n['position_y']))>1) return [];
            }
            $start=$from ? $this->addressInYard($from,$current['cell'] ?? null) : null;
            $finish=$this->addressInYard($to,$route['cell'] ?? null);
            // The camp's physical origin coincides with its central yard on standard maps.
            if (!$start && $from && $finish && $this->levels[$from]===5 && (int)$this->nodes[$finish[0]]['parent_id']===$from) {
                $centre=(new Query())->from('world_node')->where(['parent_id'=>$from,'position_x'=>0,'position_y'=>0,
                    'node_type'=>['PLOT','BUILDING'],'status'=>'active'])->select('id')->scalar($this->db);
                if ($centre && !$this->doors[$finish[0]] && !$this->nodes[$finish[0]]['footprint_json'] && isset($route['cell'])) {
                    $start=[(int)$centre,0,0];
                }
            }
            if ($start && $finish) {
                $camp=(int)($this->nodes[$start[0]]['parent_id'] ?? $from);
                $specialDoor=false;
                foreach ([$from,$to,$start[0],$finish[0]] as $key) {
                    if (!empty($this->doors[$key]) || !empty($this->nodes[$key]['footprint_json'])) $specialDoor=true;
                }
                if (!$specialDoor && $camp===(int)$this->nodes[$finish[0]]['parent_id']) {
                    $graph=new YardRoute($this->db,$this->user,$this->origins[$camp]);
                    $path=$graph->find($camp,$start,$finish,isset($current['cell']) ? null : ($from===$camp ? $start[0] : $from),
                        isset($route['cell']) ? null : $to,$segments);
                    // Going up to the common L5 campsite remains an explicit, separately timed
                    // option between disconnected hubs. Never apply it to an inner room or tile.
                    if (!$path && !$cellTrip && $start[0]===$from && $finish[0]===$to && $from!==$to
                        && $graph->connectsToCamp($camp,$from) && $graph->connectsToCamp($camp,$to)) $via=$camp;
                    if (!$path || $path[0]!==$left || end($path)!==$right) return [];
                    return $path;
                }
            }
            if ($cellTrip) return [];
            // Adjacent sibling maps are a single seam. Do not silently substitute a different side.
            if ($a && $b && count($a)>=2 && count($b)>=2 && $this->physicalMap($a[0]) && $this->physicalMap($b[0])) {
                $join = $this->seam($a,$b,$left,$right);
                if ($join !== null) return $join;
            }
            $special = false;
            foreach (array_filter(array_merge([$common],$a,$b)) as $id) {
                $n=$this->nodes[$id];
                if ($this->doors[$id]
                    || ($this->levels[$id]===6 && ((int)$n['map_width']!==5 || (int)$n['map_height']!==5
                        || (int)$n['map_origin_x']!==-2 || (int)$n['map_origin_y']!==-2))
                    || $this->levels[$id]>7 || ($id===$common && $this->levels[$id]===7)) $special=true;
            }
            if (!$special) return null;
            if (!$from) return [];
            $first = $this->exitPath($a,$left,$u);
            $last = $this->exitPath($b,$right,$v);
            if (!$first || !$last) return [];
            if (($this->levels[$common] ?? 0)>=6 && !$this->clear($common,$u,$v)) return [];
            return [...$first,...array_reverse($last)];
        } catch (GameError $error) {
            if ($error->reason !== 'INVALID_ENTRANCE') throw $error;
            return [];
        }
    }

    private function addressInYard(int $id, ?array $cell): ?array
    {
        if ($this->levels[$id]===6 && in_array($this->nodes[$id]['node_type'],['PLOT','BUILDING'],true))
            return [$id,$cell['x'] ?? 0,$cell['y'] ?? 0];
        if (!$cell && $this->levels[$id]===7)
            return [(int)$this->nodes[$id]['parent_id'],...self::address($this->nodes[$id])];
        return null;
    }

    private function physicalMap(int $id): bool
    {
        return $this->levels[$id]>=5 || $this->nodes[$id]['node_type']==='BUILDING' || !empty($this->doors[$id]);
    }

    private function branch(int $id): array
    {
        $path = [];
        while ($id) {
            if (isset($path[$id])) return [];
            $path[$id] = $id;
            $id = (int)$this->nodes[$id]['parent_id'];
        }
        return array_reverse(array_values($path));
    }

    private static function point(array $position): array { return [$position['x_mm'],$position['y_mm']]; }
    private static function address(array $n): array { return [(int)$n['position_x'],(int)$n['position_y']]; }

    private function cell(int $map, array $address): array
    {
        $n = $this->nodes[$map];
        $step = WalkGeometry::step($n,$this->nodes[$n['parent_id']] ?? null);
        [$x,$y] = $this->origins[$map];
        return [$x+$address[0]*$step,$y+$address[1]*$step];
    }

    private function open(int $map, int $x, int $y): bool
    {
        $n = $this->nodes[$map];
        if (!WorldLayout::contains($n,$x,$y) || $n['status']!=='active') return false;
        if (!isset($this->cells[$map])) {
            $this->cells[$map] = [];
            $cells = (new Query())->select(['x','y','state'])->from('world_map_cell')->where(['parent_id'=>$map])->all($this->db);
            if ($this->levels[$map]===7) {
                $survey = CampSurvey::forNode($this->db,$n);
                if ($survey) $cells = $survey->withInheritedCells($cells);
            }
            foreach ($cells as $c) $this->cells[$map][$c['x']][$c['y']] = $c['state'];
        }
        return in_array($this->cells[$map][$x][$y] ?? null,['open','discovered'],true);
    }

    private function clear(int $map, array $a, array $b): bool
    {
        return WalkGeometry::clear($a,$b,fn($x,$y)=>$this->open($map,$x,$y));
    }

    /** Fold deeper addresses outwards, through explicitly configured doors, before crossing the enclosing map. */
    private function exitPath(array $branch, array $start, ?array &$local): array
    {
        $points = [$start];
        $local = [0,0];
        foreach (array_reverse($branch) as $i=>$id) {
            $map = $this->nodes[$id];
            $outer = self::address($map);
            $parent = (int)$map['parent_id'];
            $doors = $this->doors[$id];
            if ($doors) {
                $best = null;
                foreach ($doors as [$x,$y,$side,$u,$v]) {
                    [$dx,$dy] = WalkGeometry::SIDES[$side];
                    if (!$this->open($parent,$x,$y) || !$this->open($parent,$x+$dx,$y+$dy)
                        || !$this->clear($id,$local,[$u,$v])) continue;
                    $via = [$this->cell($id,[$u,$v]),$this->cell($parent,[$x,$y]),$this->cell($parent,[$x+$dx,$y+$dy])];
                    $length = WorldWalk::length([end($points),...$via]);
                    if ($best===null || $length<$best) {
                        $best=$length; $leg=$via; $outer=[$x+$dx,$y+$dy];
                    }
                }
                if ($best===null) return [];
                array_push($points,...$leg);
            } elseif ($i && $this->levels[$id]>=6) {
                if (!$this->clear($id,$local,[0,0])) return [];
                $points[]=$this->origins[$id];
            }
            $local=$outer;
        }
        return $points;
    }

    private function seam(array $a, array $b, array $left, array $right): ?array
    {
        $one=$this->nodes[$a[0]];
        $two=$this->nodes[$b[0]];
        $outer=(int)$one['parent_id'];
        $first=$this->exitPath(array_slice($a,1),$left,$aa);
        $last=$this->exitPath(array_slice($b,1),$right,$bb);
        if (!$first || !$last) return [];
        $best = null;
        $path = null;
        $xFaces=$this->faces($one);
        $yFaces=$this->faces($two);
        foreach ($xFaces as [$x,$y,$side,$entry]) {
            [$dx,$dy]=WalkGeometry::SIDES[$side];
            foreach ($yFaces as [$u,$v,$other,$exit]) {
                if ($x+$dx!==$u || $y+$dy!==$v || WalkGeometry::SIDES[$other]!==[-$dx,-$dy]) continue;
                $path ??= [];
                if (!$this->open($outer,$x,$y) || !$this->open($outer,$u,$v)) continue;
                $axis=$dx ? 'map_height' : 'map_width';
                foreach (WalkGeometry::overlaps($one[$axis],$two[$axis]) as [$i,$j,$mid]) {
                    $p=WalkGeometry::edge($one,$dx,$dy,$i);
                    $q=WalkGeometry::edge($two,-$dx,-$dy,$j);
                    if (($entry && $p!==$entry) || ($exit && $q!==$exit)) continue;
                    if (!$this->clear($a[0],$p,$aa) || !$this->clear($b[0],$q,$bb)) continue;
                    $base=$this->cell($outer,[$x,$y]);
                    $step=WalkGeometry::step($this->nodes[$outer],$this->nodes[$this->nodes[$outer]['parent_id']] ?? null);
                    $cross=[(int)round($base[0]+$step*($dx/2+abs($dy)*($mid-.5))),
                            (int)round($base[1]+$step*($dy/2+abs($dx)*($mid-.5)))];
                    $trial=[...$first,$this->cell($a[0],$p),$cross,$this->cell($b[0],$q),...array_reverse($last)];
                    $length=WorldWalk::length($trial);
                    if ($best===null || $length<$best) { $best=$length; $path=$trial; }
                }
            }
        }
        if ($path!==null) return $path;
        // Overlapping projections in different local frames still require a physical exit.
        if ($left===$right) return [];
        // A missing door on the common face must not fall through to a straight route.
        if ($one['footprint_json'] || $two['footprint_json'] || $this->doors[$a[0]] || $this->doors[$b[0]]) return [];
        // A diagonal contact has no common side.
        if (abs($one['position_x']-$two['position_x'])===1 && abs($one['position_y']-$two['position_y'])===1) return [];
        return null;
    }

    private function faces(array $map): array
    {
        $doors=$this->doors[$map['id']];
        if ($doors) return array_map(static fn($e)=>[$e[0],$e[1],$e[2],[$e[3],$e[4]]],$doors);
        return array_map(static fn($side)=>[(int)$map['position_x'],(int)$map['position_y'],$side,null],array_keys(WalkGeometry::SIDES));
    }
}
