<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Node, NodeTemplate};
use common\modules\world\support\GameError;

/** An oriented facade within an unchanged 10 m yard. Never unlock or re-route its 2 m interior. */
final class CampPlacement
{
    public const DIRECTIONS = [[0,-1],[1,0],[0,1],[-1,0]];
    public const KEY = 'camp_front_v1';

    public static function input(mixed $p): array
    {
        if (!is_array($p) || count($p)!==6 || !is_string($p['revision']??null)
            || !preg_match('/^[a-f0-9]{64}$/D', $p['revision']) || ($p['size_mm']??null)!==10000
            || !is_int($p['turn']??null) || !isset(self::DIRECTIONS[$p['turn']])
            || !is_int($p['x_mm']??null) || !is_int($p['z_mm']??null) || !is_int($p['elevation_mm']??null)) {
            throw new GameError('INVALID_PLACEMENT','Проверьте размер, координаты и поворот на карте.',422);
        }
        ksort($p);
        return $p;
    }

    public static function fits(NodeTemplate $template): bool
    {
        $d = $template->defaults();
        return in_array($template->kind,['BUILDING','PLOT'],true)
            && (int)($d['map_width']??5)===5 && (int)($d['map_height']??5)===5
            && !isset($d['walk_entrances']) && !isset($d[self::KEY]);
    }

    /** Same read in the targeted catalogue and in Build::begin after the normal land check. */
    public static function preview(Node $parent, array $cell, int $turn): array
    {
        $db = Node::getDb();
        $id = (int)$parent->id;
        if ($parent->plot_kind!=='campsite' || $parent->node_type!=='PLOT' || !isset(self::DIRECTIONS[$turn])) {
            throw new GameError('INVALID_PLACEMENT','Нужны обычная стоянка и поворот на четверть круга.',422);
        }
        $s = (new PublicAtlas($db))->page($id,space:true)['space'] ?? [];
        if (($s['mode']??null)!=='mapped' || ($s['camp_id']??null)!==$id || $s['root_id']!==(int)$parent->root_id) {
            throw new GameError('PLACEMENT_CHANGED','Геометрия изменилась. Проверьте площадку в атласе.',409);
        }
        $c = $s['parcel'];
        $x = $cell['x']; $y = $cell['y'];
        $map = PlacementMap::load($db,$parent->getAttributes(),reserveCentre:false);
        $map->assertBuildCell($x,$y);
        [$dx,$dy] = self::DIRECTIONS[$turn];
        if (!self::approach($map,$x,$y,$dx,$dy)) {
            throw new GameError('PLACEMENT_APPROACH','Нет свободного подхода от центра по открытой земле. Поверните фасад или смените место.',422);
        }
        $east = $c['x_mm'] + 10000*$x;
        $north = $c['z_mm'] + 10000*$y;
        foreach ($s['objects'] as $object) {
            if (isset($object['front_mdeg'])) {
                [$a,$b] = self::DIRECTIONS[intdiv($object['front_mdeg'],90000)];
                $u = intdiv($object['x_mm']-$c['x_mm'],10000);
                $v = intdiv($object['z_mm']-$c['z_mm'],10000);
                if (($u+$a===$x && $v+$b===$y) ||
                    (self::approach($map,$u,$v,$a,$b) && !self::approach($map,$u,$v,$a,$b,["$x:$y"=>true]))) {
                    throw new GameError('PLACEMENT_ENTRANCE','Здесь нужен подход к соседнему фасаду.',422);
                }
            }
            foreach ($object['entrances'] as $door) {
                [$a,$b] = WalkGeometry::SIDES[$door['side']];
                if ($object['x_mm']+10000*$a===$east && $object['z_mm']+10000*$b===$north)
                    throw new GameError('PLACEMENT_ENTRANCE','Здесь нужен проход к соседнему входу.',422);
            }
        }
        // No slope tariff or slope exclusion in the game. Bind the height to the verified terrain chunk.
        return ['revision'=>$s['revision'],'x_mm'=>$east,'z_mm'=>$north,'size_mm'=>10000,
            'turn'=>$turn,'elevation_mm'=>$s['terrain']['heights_mm'][60+2*$x+22*$y]];
    }

    /** Conservative clearance check. This is not a walk ticket or a grant of access. */
    public static function approach(PlacementMap $map,int $x,int $y,int $dx,int $dy,array $seen=[]): bool
    {
        $queue = [[$x+$dx,$y+$dy]];
        $seen["$x:$y"] = true;
        while ($queue) {
            [$u,$v] = array_pop($queue);
            if (isset($seen["$u:$v"]) || abs($u)>2 || abs($v)>2) continue;
            $seen["$u:$v"] = true;
            if ($map->state($u,$v)!=='open') continue;
            if (!$u && !$v) return true; // The existing common arrival point, including the central yard.
            if ($map->occupied($u,$v)) continue;
            foreach (self::DIRECTIONS as [$a,$b]) $queue[] = [$u+$a,$v+$b];
        }
        return false;
    }

    public static function confirm(Node $parent, NodeTemplate $template, array $cell, array $input): int
    {
        $p = self::input($input);
        if (!self::fits($template) || self::input(self::preview($parent,$cell,$p['turn'])) !== $p) {
            throw new GameError('PLACEMENT_CHANGED','Площадка или шаблон изменились. Откройте карту заново.',409);
        }
        return $p['turn'];
    }
}
