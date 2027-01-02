<?php
namespace common\modules\world\models\domain;

/** Read-only LOD anchors for one public page. Spans are map envelopes, never title boundaries. */
final class DistrictSpace
{
    public const CHILDREN = [
        'WORLD'=>['COUNTRY','REGION'], 'COUNTRY'=>['REGION'],
        'REGION'=>['SETTLEMENT'], 'SETTLEMENT'=>['PLOT','BUILDING'],
    ];
    private const SPAN = [
        'WORLD'=>250000000, 'COUNTRY'=>50000000, 'REGION'=>10000000,
        'SETTLEMENT'=>250000, 'PLOT'=>50000, 'BUILDING'=>50000,
    ];

    private static function anchor(array $prefix, array $node, array $coords): array
    {
        $id = (int)$node['id'];
        $type = $node['node_type'];
        $parent = end($prefix);
        if (!$id || $node['status']!=='active' || (int)$node['root_id']!==(int)($prefix[0]['id'] ?? $id)
            || (!$parent && ($type!=='WORLD' || $node['parent_id']!==null))
            || ($parent && ((int)$node['parent_id']!==(int)$parent['id']
                || !in_array($type,self::CHILDREN[$parent['node_type']] ?? [],true)
                || !WorldLayout::contains($parent,(int)$node['position_x'],(int)$node['position_y'])))) {
            return CampSpace::unavailable('path');
        }
        if (!empty($node['footprint_json'])) return CampSpace::unavailable('footprint');
        if ($type!=='BUILDING' && ((int)$node['map_width']!==5 || (int)$node['map_height']!==5
            || (int)$node['map_origin_x']!==-2 || (int)$node['map_origin_y']!==-2)) {
            return CampSpace::unavailable($type==='REGION'?'region_scale':'scale');
        }
        $prefix[] = $node;
        $point = WorldWalk::project($prefix);
        $row = $coords[$id] ?? null;
        if (!$row || (int)$row['levels']!==count($prefix) || !isset($row['x_mm'],$row['z_mm'])
            || (int)$row['x_mm']!==$point['x_mm'] || (int)$row['z_mm']!==$point['y_mm']) {
            return CampSpace::unavailable('projection');
        }
        return ['id'=>$id,'x_mm'=>$point['x_mm'],'z_mm'=>$point['y_mm'],'span_mm'=>self::SPAN[$type]];
    }

    public static function project(array $path, array $items, array $coords): array
    {
        if (!$path || !isset(self::CHILDREN[end($path)['node_type']])) return CampSpace::unavailable('path');
        if (count($items)>25) return CampSpace::unavailable('capacity');
        $prefix = $chain = $children = [];
        foreach ($path as $node) {
            $at = self::anchor($prefix,$node,$coords);
            if (isset($at['reason'])) return $at;
            $chain[] = $at;
            $prefix[] = $node;
        }
        foreach ($items as $node) {
            $at = self::anchor($path,$node,$coords);
            if (isset($at['reason'])) return $at;
            foreach ($children as $other) {
                $distance = max(abs($at['x_mm']-$other['x_mm']),abs($at['z_mm']-$other['z_mm']));
                if ($distance*2 < $at['span_mm']+$other['span_mm']) return CampSpace::unavailable('overlap');
            }
            $children[] = $at;
        }
        return ['version'=>1,'mode'=>'district','root_id'=>$chain[0]['id'],'path'=>$chain,'children'=>$children];
    }
}
