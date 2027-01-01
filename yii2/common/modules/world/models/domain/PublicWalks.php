<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

/** Anonymous, replace-only L6 frames. No user keys, world coordinates or hidden endpoints on the wire. */
final class PublicWalks
{
    private array $yards = [];
    private array $tiles = [];
    private array $addresses = [];
    private array $origin;
    private int $pitch;

    public function __construct(private readonly Connection $db) {}

    public function frame(Query $visible, int $camp): array
    {
        $rows = $visible->innerJoin(['d'=>'world_node_closure'], 'd.descendant_id=n.id')
            ->innerJoin(['outer_map'=>'world_node'], 'outer_map.id=n.parent_id')
            ->andWhere(['d.ancestor_id'=>$camp, 'd.distance'=>[0,1,2]])
            ->select(['n.id','n.parent_id','n.node_type','n.plot_kind','n.position_x','n.position_y',
                'outer_type'=>'outer_map.node_type','n.map_origin_x','n.map_origin_y','n.map_width','n.map_height','d.distance'])
            ->orderBy(['d.distance'=>SORT_ASC,'n.id'=>SORT_ASC])->limit(501)->indexBy('id')->all($this->db);
        if (($rows[$camp]['plot_kind'] ?? null) !== 'campsite' || $rows[$camp]['node_type'] !== 'PLOT'
            || (int)$rows[$camp]['distance'] !== 0 || count($rows)>500) {
            throw new GameError('NODE_NOT_FOUND','Карта недоступна.',404);
        }
        $this->origin = (new WorldWalk($this->db))->anchor($camp);
        $this->pitch = WalkGeometry::step($rows[$camp], ['node_type'=>$rows[$camp]['outer_type']]);
        foreach ($rows as $id=>$n) {
            if ((int)$n['parent_id'] === $camp && in_array($n['node_type'], ['BUILDING','PLOT'],true)) {
                $this->yards[$id] = $n + ['step'=>WalkGeometry::step($n,$rows[$camp])];
                $this->addresses[$id] = [$id,0,0];
                $key = $n['position_x'].':'.$n['position_y'];
                $this->tiles[$key] = isset($this->tiles[$key]) ? 0 : $id;
            } elseif (isset($this->yards[$n['parent_id']])) {
                $this->addresses[$id] = [(int)$n['parent_id'],(int)$n['position_x'],(int)$n['position_y']];
            }
        }
        $frame = ['figures'=>[]];
        if (!$this->yards || !isset($this->db->getTableSchema('world_presence')->columns['walk_path_json'])) return $frame;
        // The command has already checked passage. The drawing follows that
        // committed path, never the current purchase state of individual tiles.
        if (isset($this->tiles['0:0']) && $this->tiles['0:0']) {
            $this->addresses[$camp] = [$this->tiles['0:0'],0,0];
        }
        $people = (new Query())->from('world_presence')->where(['node_id'=>array_keys($this->addresses)])
            ->select(['node_id','revision','walk_world_id','walk_started_at','walk_arrives_at','walk_path_json',
                'walk_from_x_mm','walk_from_y_mm','walk_to_x_mm','walk_to_y_mm'])
            ->orderBy(['walk_arrives_at'=>SORT_DESC,'node_id'=>SORT_ASC])->limit(100)->all($this->db);
        $now = (int)round(microtime(true)*1000);
        foreach ($people as $row) {
            $saved=WorldWalk::snapshot($row);
            $end = $this->addresses[$row['node_id']];
            if (isset($saved['cell'])) {
                $cell=$saved['cell'];
                $end=[$cell['yard'],$cell['x'],$cell['y']];
                if ($end[0]!==$row['node_id'] || !$this->inBounds(...$end) ||
                    $this->absolute(...$end)!==[(int)$row['walk_to_x_mm'],(int)$row['walk_to_y_mm']]) continue;
            }
            if (!$this->inBounds(...$end)) continue;
            $left = (int)$row['walk_arrives_at']*1000-$now;
            if ($left<=0) {
                $frame['figures'][] = ['at'=>$end];
                continue;
            }
            $legs = $this->movement($row,$end,$now);
            if ($legs) $frame['figures'][] = ['at'=>$end,'legs'=>$legs];
        }
        return $frame;
    }

    private function inBounds(int $yard, int $x, int $y): bool
    {
        return isset($this->yards[$yard]) && WorldLayout::contains($this->yards[$yard],$x,$y);
    }

    private function absolute(int $id, int $x, int $y): array
    {
        $yard = $this->yards[$id];
        return [$this->origin['x_mm']+$this->pitch*$yard['position_x']+$yard['step']*$x,
            $this->origin['y_mm']+$this->pitch*$yard['position_y']+$yard['step']*$y];
    }

    /** Keep the earlier address witnesses across turns without nesting old route JSON.
     * An empty list means that a prior leg cannot be attested. Never start a new
     * public trace halfway through a legacy or unverified journey. */
    public static function turn(array $row): array
    {
        $data = WorldWalk::snapshot($row);
        if (!$data) {
            $data = json_decode($row['walk_path_json'] ?? '',true);
            if (($data['visual_revision'] ?? null)!==(int)$row['revision']
                || ($data['visual_to'] ?? null)!==(int)$row['node_id']) return [];
        }
        $refs = $data['visual_turn'] ?? [$data['visual_from'] ?? $data['source'] ?? null];
        if (!$refs || !is_array($refs) || count($refs)>8) return [];
        foreach ($refs as $ref) if (!is_int($ref) || $ref<=0) return [];
        $refs[] = (int)$row['node_id'];
        $refs = array_values(array_unique($refs));
        return count($refs)<=8 ? $refs : [];
    }

    private function movement(array $row, array $end, int $now): array
    {
        $snapshot = WorldWalk::snapshot($row);
        $data = $snapshot ?? json_decode($row['walk_path_json'] ?? '',true);
        if (!$snapshot && (($data['visual_revision'] ?? null)!==(int)$row['revision']
            || ($data['visual_to'] ?? null)!==(int)$row['node_id'])) return [];
        $a = [(int)$row['walk_from_x_mm'],(int)$row['walk_from_y_mm']];
        $b = $this->absolute(...$end);
        if ((int)$row['walk_world_id']!==$this->origin['world_id'] ||
            [(int)$row['walk_to_x_mm'],(int)$row['walk_to_y_mm']]!==$b) return [];
        if (array_key_exists('visual_turn',$data)) {
            $refs = self::turn($row);
            if (!$refs) return [];
            foreach ($refs as $id) {
                if (!isset($this->addresses[$id]) || !$this->inBounds(...$this->addresses[$id])) return [];
            }
            // Every previous address is still placed in this camp. Only then
            // resolve the server's turn point, never an old target or a chord.
            $key = floor(($a[0]-$this->origin['x_mm'])/$this->pitch+.5).':'.floor(($a[1]-$this->origin['y_mm'])/$this->pitch+.5);
            $startYard = $this->tiles[$key] ?? null;
            if (!$startYard) return [];
        } else {
            $source = $data[$snapshot ? 'source' : 'visual_from'] ?? null;
            $start = is_int($source) ? ($this->addresses[$source] ?? null) : null;
            if ($start && ($cell=$snapshot['source_cell'] ?? null) && $cell['yard']===$source)
                $start=[$source,$cell['x'],$cell['y']];
            if (!$start || !$this->inBounds(...$start) || $this->absolute(...$start)!==$a) return [];
            $startYard = $start[0];
        }
        $points = $snapshot ? ($snapshot['points'] ?? null) : [$a,$b];
        if (!is_array($points) || !array_is_list($points) || count($points)>81 || ($points[0] ?? null)!==$a || end($points)!==$b) return [];
        foreach ($points as $p) {
            if (!is_array($p) || !is_int($p[0] ?? null) || !is_int($p[1] ?? null)
                || abs($p[0]-$a[0])>500000 || abs($p[1]-$a[1])>500000) return [];
        }
        $maps=$snapshot['yards'] ?? null;
        if ($maps && (count($maps)!==count($points)-1 || array_diff($maps,array_keys($this->yards)))) return [];
        $distance = WorldWalk::length($points);
        $duration = ((int)$row['walk_arrives_at']-(int)$row['walk_started_at'])*1000;
        $time = (int)$row['walk_started_at']*1000-$now;
        if (!$distance || $time>0 || $duration<=0) return [];
        $legs = [];
        for ($i=1; $i<count($points); $i++) {
            [$x,$y] = $points[$i-1];
            $dx = $points[$i][0]-$x;
            $dy = $points[$i][1]-$y;
            $span = $duration*hypot($dx,$dy)/$distance;
            if (!$span) continue;
            // WalkPassage::seam records two border cells around the common point.
            // A 7x7 yard can project past the edge of its parent tile.
            $from = $startYard;
            $to = $end[0];
            if ($maps) $from=$to=$maps[$i-1];
            elseif ($snapshot && !isset($data['visual_turn']) && $from!==$to && count($points)===5) {
                if ($i<=2) $to = $from;
                else $from = $to;
            }
            if (!$this->segment($legs,$from,$to,$x,$y,$dx,$dy,$time,$span) || count($legs)>80) return [];
            $time += $span;
        }
        if (!$legs || $legs[0][0]!==$startYard || end($legs)[0]!==$end[0]) return [];
        // Keep bends and seam crossings, not every cell centre on a straight line.
        $out=[];
        foreach ($legs as $leg) {
            $j=count($out)-1;
            $p=$out[$j] ?? null;
            if ($p && $p[0]===$leg[0] && $p[5]===$leg[3] && $p[6]===$leg[4]
                && (($p[3]===$p[5] && $leg[3]===$leg[5] && ($p[6]-$p[4])*($leg[6]-$leg[4])>0)
                 || ($p[4]===$p[6] && $leg[4]===$leg[6] && ($p[5]-$p[3])*($leg[5]-$leg[3])>0))) {
                $out[$j]=[$p[0],$p[1],$leg[2],$p[3],$p[4],$leg[5],$leg[6]];
            } else $out[]=$leg;
        }
        return $out;
    }

    /** Split the actual route at physical cell boundaries, retaining every server bend. */
    private function segment(array &$legs, int $from, int $to, int $x, int $y, int $dx, int $dy, float $time, float $span): bool
    {
        $step = $this->yards[$from]['step'];
        if ($step!==$this->yards[$to]['step'] || $this->pitch%$step) return false;
        $cuts = [0,1];
        foreach ([[$x-$this->origin['x_mm'],$dx],[$y-$this->origin['y_mm'],$dy]] as [$v,$delta]) {
            $lo = min($v,$v+$delta);
            $hi = max($v,$v+$delta);
            for ($k = floor($lo/$step+.5); ($k+.5)*$step<$hi; ++$k) {
                $cuts[] = (($k+.5)*$step-$v)/$delta;
                if (count($cuts)>80) return false;
            }
        }
        sort($cuts);
        $group = null;
        for ($i=1; $i<count($cuts); $i++) {
            $u = $cuts[$i-1];
            $v = $cuts[$i];
            if ($v===$u || $v-$u<1e-9) continue;
            $mid = ($u+$v)/2;
            $px = $x+$mid*$dx-$this->origin['x_mm'];
            $py = $y+$mid*$dy-$this->origin['y_mm'];
            $id = $from;
            if ($from!==$to) {
                $key = floor($px/$this->pitch+.5).':'.floor($py/$this->pitch+.5);
                $id = $this->tiles[$key] ?? null;
                if (!$id || $this->yards[$id]['step']!==$step) return false;
            }
            [$ox,$oy] = $this->absolute($id,0,0);
            $point = static fn($t)=>[($x+$t*$dx-$ox)/$step,($y+$t*$dy-$oy)/$step];
            [$cx,$cy] = $point($mid);
            $cell = [(int)floor($cx+.5),(int)floor($cy+.5)];
            if (!$this->inBounds($id,...$cell)) return false;
            // A server-approved L5 diagonal may change both tile indices at once.
            // Rendering that exact line is not permission to enter a neighbouring cell.
            if ($group!==$id) {
                $legs[] = [$id,(int)round($time+$span*$u),0,...$point($u),0,0];
                $group = $id;
            }
            $j = count($legs)-1;
            $legs[$j][2] = (int)round($time+$span*$v);
            [$legs[$j][5],$legs[$j][6]] = $point($v);
        }
        return true;
    }
}
