<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

/** A spatial snapshot for one already authorised level. No additional identities or inventory. */
final class CampSpace
{
    public static function unavailable(string $reason): array
    {
        return ['version'=>1, 'mode'=>'atlas', 'reason'=>$reason];
    }

    public static function read(Connection $db, array $path, array $items, array $aliases, array $page): array
    {
        $camp = end($path);
        $district = isset(DistrictSpace::CHILDREN[$camp['node_type']]);
        if (!$district && ($camp['node_type'] !== 'PLOT' || $camp['plot_kind'] !== 'campsite')) return self::unavailable('not_camp');
        if (count($items)>25) return self::unavailable('capacity');
        if (!$db->schema->getTableSchema('world_space_v1')) return self::unavailable('schema');
        $ids = array_column([...$path,...$items],'id');
        $coords = (new Query())->from('world_space_v1')->where(['node_id'=>$ids])->indexBy('node_id')->all($db);
        // Reject ambiguous addresses on the path too. Never disclose a conflicting sibling.
        $addresses = ['or'];
        foreach (array_slice($path,1) as $n) {
            $addresses[] = ['parent_id'=>$n['parent_id'],'position_x'=>$n['position_x'],'position_y'=>$n['position_y']];
        }
        if (count($addresses)>1 && (new Query())->from('world_node')->where($addresses)
            ->andWhere(['status'=>['active','planned','constructing']])->andWhere(['not in','id',$ids])->exists($db)) {
            return self::unavailable('overlap');
        }
        if ($district) return DistrictSpace::project($path,$items,$coords);
        return self::project($path,$items,$coords,$aliases,$page);
    }

    private static function frame(int $root, int $x, int $z, int $width): array
    {
        $r = intdiv($width, 2);
        return ['x_mm'=>$x,'z_mm'=>$z,'elevation_mm'=>SpaceTerrain::height($root,$x,$z),
            'yaw_mdeg'=>0,'size_mm'=>[$width,$width],
            'outline_mm'=>[[$x-$r,$z-$r],[$x+$r,$z-$r],[$x+$r,$z+$r],[$x-$r,$z+$r]]];
    }

    private static function standard(array $n): bool
    {
        return (int)$n['map_width']===5 && (int)$n['map_height']===5
            && (int)$n['map_origin_x']===-2 && (int)$n['map_origin_y']===-2;
    }

    private static function matches(array $path, array $coords): bool
    {
        $at = WorldWalk::project($path);
        $row = $coords[end($path)['id']] ?? null;
        return $row && (int)$row['levels']===count($path) && (int)$row['x_mm']===$at['x_mm']
            && (int)$row['z_mm']===$at['y_mm'] && max(abs($at['x_mm']),abs($at['y_mm']))<9007199254700000;
    }

    public static function project(array $path, array $items, array $coords, array $aliases, array $page): array
    {
        $types = array_column($path,'node_type');
        if ($types!==['WORLD','COUNTRY','REGION','SETTLEMENT','PLOT']
            && $types!==['WORLD','REGION','SETTLEMENT','PLOT']) return self::unavailable('path');
        $root = (int)$path[0]['id'];
        $camp = end($path);
        $prefix = [];
        $parent = null;
        foreach ($path as $n) {
            if ((int)$n['root_id']!==$root || ($parent && (int)$n['parent_id']!==(int)$parent['id'])) return self::unavailable('path');
            if ($parent && (!WorldLayout::contains($parent,(int)$n['position_x'],(int)$n['position_y'])
                || $n['status']!=='active')) return self::unavailable('path');
            if ($n['node_type']==='REGION') {
                // The historical 20×20 grid at 1 km cannot fit the 10 km region pitch.
                foreach (['x'=>'width','y'=>'height'] as $axis=>$size) {
                    $first = (int)$n['map_origin_'.$axis];
                    $last = $first+(int)$n['map_'.$size]-1;
                    if ($first < -4 || $last > 4) return self::unavailable('region_scale');
                }
            }
            if (in_array($n['node_type'],['COUNTRY','SETTLEMENT','PLOT'],true) && !self::standard($n)) return self::unavailable('scale');
            $prefix[] = $n;
            if (!self::matches($prefix,$coords)) return self::unavailable('projection');
            $parent = $n;
        }
        $center = WorldWalk::project($path);
        $x = $center['x_mm'];
        $z = $center['y_mm'];
        $objects = $occupied = $resources = [];
        $cards = array_column($page['items'],null,'id');
        foreach ($items as $n) {
            $id = (int)$n['id'];
            $u = (int)$n['position_x'];
            $v = (int)$n['position_y'];
            if ((int)$n['parent_id']!==(int)$camp['id'] || (int)$n['root_id']!==$root || !isset($cards[$id])
                || !WorldLayout::contains($camp,$u,$v) || !self::matches([...$path,$n],$coords)) return self::unavailable('projection');
            if (!in_array($n['node_type'],['BUILDING','PLOT'],true) || !self::standard($n)
                || WalkGeometry::step($n,$camp)!==2000) return self::unavailable('scale');
            if (isset($occupied[$u][$v])) return self::unavailable('overlap');
            $occupied[$u][$v] = true;
            $ox = (int)$coords[$id]['x_mm'];
            $oz = (int)$coords[$id]['z_mm'];
            $doors = [];
            try {
                $shape = WorldMapGeometry::normalize($n['footprint_json'],$u,$v);
                if ($shape && count(WorldMapGeometry::cells($shape,$u,$v))!==1) return self::unavailable('footprint');
                if ($shape) {
                    $vertices = json_decode($shape,true,512,JSON_THROW_ON_ERROR);
                    $corners = [[$u,$v],[$u+1,$v],[$u+1,$v+1],[$u,$v+1]];
                    if (count($vertices)!==4) return self::unavailable('footprint');
                    foreach ($vertices as $p) if (!in_array([$p['x'],$p['y']],$corners,true)) return self::unavailable('footprint');
                }
                if (!isset($aliases[$id])) {
                    foreach (WalkGeometry::doors($n) as [,,$face,$a,$b]) {
                        [$dx,$dz] = WalkGeometry::SIDES[$face];
                        $doors[] = ['side'=>$face,'x_mm'=>$ox+2000*$a+1000*$dx,'z_mm'=>$oz+2000*$b+1000*$dz];
                    }
                }
            } catch (GameError|\JsonException) {
                return self::unavailable('shape_or_door');
            }
            $object = ['id'=>$id,'entrances'=>$doors] + self::frame($root,$ox,$oz,10000);
            $turn = json_decode($n['settings_json'] ?? '{}',true)[CampPlacement::KEY] ?? null;
            if ($turn !== null && !isset($aliases[$id])) {
                if (!is_int($turn) || !isset(CampPlacement::DIRECTIONS[$turn])) return self::unavailable('orientation');
                $object['front_mdeg'] = 90000*$turn;
            }
            $objects[] = $object;
            $kind = $cards[$id]['map_kind'];
            if ($n['status']==='active' && in_array($kind,['water','forest','stone','meadow','clay','sand','mine'],true)) {
                $resources[] = ['id'=>$id,'kind'=>$kind];
            }
        }
        $space = ['version'=>1,'mode'=>'mapped','root_id'=>$root,'camp_id'=>(int)$camp['id'],
            'parcel'=>self::frame($root,$x,$z,50000), 'objects'=>$objects, 'terrain'=>SpaceTerrain::chunk($root,$x,$z),
            'biomes'=>$page['terrain'], 'resource_sites'=>$resources];
        $space['revision'] = hash('sha256',json_encode($space,JSON_THROW_ON_ERROR));
        return $space;
    }
}
