<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\{GameError, Locks};
use yii\db\{Connection, Expression, Query, Transaction};

/** Maintenance only. Plans are private and short lived. No migration hook or schedulable command. */
final class TerritoryUpgrade
{
    public function __construct(private Connection $db) {}

    /** One old L5 row. Real child maps and equipment require separate ownership review. */
    public function preview(int $id): array
    {
        $cell = (new Query())->from('world_map_cell')->where(['id'=>$id])->one($this->db);
        if (!$cell || $cell['state'] !== 'discovered') return ['status'=>'skip'];
        $camp = (new Query())->from('world_node')->where(['id'=>$cell['parent_id'],'status'=>'active',
            'map_width'=>5,'map_height'=>5,'map_origin_x'=>-2,'map_origin_y'=>-2])->one($this->db);
        if (!$camp || !$camp['owner_user_id'] || CampSurvey::forNode($this->db,$camp)?->level!==5) {
            return ['status'=>'unsupported'];
        }
        try {
            $data = CampSurveyGrants::read($cell['survey_json'],SurveyLine::EMPTY);
        } catch (\RuntimeException|\JsonException $error) {
            return ['status'=>'invalid'];
        }
        if ($data['grid']!==SurveyLine::OWNED) return ['status'=>'incomplete'];
        try {
            (new WorldTree($this->db))->assertFreePosition($camp['id'],$cell['x'],$cell['y']);
        } catch (GameError $error) {
            return ['status'=>'occupied'];
        }
        return ['status'=>'promote','row'=>$cell,'owner'=>(int)$camp['owner_user_id'],'revision'=>(int)$camp['revision']];
    }

}
