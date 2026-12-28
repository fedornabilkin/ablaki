<?php
namespace common\modules\world\models\domain;

/**
 * Geographic parents, independent of ownership, budget inheritance and travel depth.
 * Membership uses stable region codes, never a translated player-facing label.
 */
final class WorldGeography
{
    private const COUNTRIES = [
        'severia' => ['Северия', ['north']],
        'yuzhnorechye' => ['Южноречье', ['south']],
    ];

    /** Only reference regions already visible in this snapshot (including path-only reads). */
    public static function countries(array $world): array
    {
        if ($world['type'] !== 'WORLD' || $world['code'] !== 'ablaki') return [];
        $regions = [];
        foreach ($world['children'] as $child) {
            if ($child['type'] === 'REGION' && $child['status'] !== 'archived') {
                $regions[$child['code']] = $child['id'];
            }
        }
        $result = [];
        foreach (self::COUNTRIES as $code => [$name, $members]) {
            $children = [];
            foreach ($members as $region) {
                if (isset($regions[$region])) $children[] = ['type' => 'REGION', 'id' => $regions[$region]];
            }
            if ($children) {
                $result[] = [
                    'type' => 'COUNTRY', 'code' => $code, 'name' => $name, 'parent_id' => $world['id'],
                    'children' => $children, 'children_loaded' => $world['children_loaded'],
                ];
            }
        }
        return $result;
    }
}
