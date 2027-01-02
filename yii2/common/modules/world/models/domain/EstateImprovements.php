<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Build,Node,NodeTemplate};
use common\modules\world\support\GameError;
use yii\db\Expression;

/** A voluntary facility on the private site. No synthetic discounts or private wallet debit. */
final class EstateImprovements
{
    public const TYPES=['water-source','warehouse','workshop-building'];

    public static function completed(?array $row,int $stones): bool
    {
        return $row && $row['finished_at'] && !empty(json_decode($row['estimate_json'],true)['yard_schedule'])
            && (json_decode($row['goods_json'],true)['classic-stone']??0)>=$stones;
    }

    public static function options(Node $site): array
    {
        $db=Node::getDb();
        $linked=(int)(json_decode($site->settings_json,true)['estate_facility']??0);
        $templates=NodeTemplate::find()->where(['code'=>self::TYPES])->orderBy('id')->indexBy('id')->all();
        $facilities=Node::find()->where(['parent_id'=>$site->id,'root_id'=>$site->root_id,
            'owner_user_id'=>$site->owner_user_id,'template_id'=>array_keys($templates),
            'status'=>['active','constructing']])->orderBy('id')->indexBy('id')->all();
        $owned=[];
        foreach ($facilities as $node) $owned[$node->template_id]??=$node;
        $cell=null;
        if (isset($facilities[$linked])) {
            $selected=$facilities[$linked];
            $templates=[$selected->template_id=>$templates[$selected->template_id]];
            $owned=[$selected->template_id=>$selected];
        } else {
            try {
                $next=(new WorldTree($db))->nextPosition((int)$site->id);
                BuildSite::check($site,$next);
                $cell=$next;
            } catch (GameError $e) {
                if ($e->status>=500) throw $e;
            }
        }
        $list=[];
        foreach ($templates as $id=>$template) {
            $node=$owned[$id]??null;
            $project=null;
            $terms=EconomyConstruction::terms($template);
            if (!$node && (!$cell || !$terms || !$template->enabled || !$template->player_buildable || !$template->permits($site))) continue;
            if (!$node) {
                try {
                    EconomyConstruction::check($template,(int)$site->owner_user_id,
                        ['parent_id'=>(int)$site->id,'terms_digest'=>$terms['terms_digest']],false);
                } catch (GameError $e) {
                    if ($e->status>=500) throw $e;
                    continue;
                }
            }
            if ($node && $node->status==='constructing') {
                $project=Build::findOne(['node_id'=>$node->id,'parent_id'=>$site->id,'owner_user_id'=>$site->owner_user_id,
                    'status'=>'building','job_kind'=>'construction']);
                if (!$project) continue;
            }
            $materials=$template->materials();
            $list[]=['code'=>$template->code,'template'=>(int)$id,'node'=>(int)($node->id??0),
                'selected'=>$node && (int)$node->id===$linked,'project'=>(int)($project->id??0),
                'usable'=>$node && $node->status==='active' && NodeAvailability::activePath($db,(int)$node->id),
                'cell'=>$node?['x'=>(int)$node->position_x,'y'=>(int)$node->position_y]:$cell,
                'fee'=>$node?'0.0000':$terms['price_cr'],'goods'=>$node?[]:$materials,
                'digest'=>$terms['terms_digest']??null,'wear'=>ObjectCare::dailyRate($node?$node->attributes:
                    ['node_type'=>$template->kind,'exposure_class'=>$template->defaults()['exposure_class']??null],$materials)];
        }
        return $list;
    }

    public static function accept(Node $site,array $option,string $op): array
    {
        $db=Node::getDb();
        $id=(int)$site->id;
        $user=(int)$site->owner_user_id;
        if (!$db->getTransaction()) throw new \LogicException('Estate command transaction required');
        if ($option['selected'] || ($option['node'] && !$option['usable'] && !$option['project']))
            throw new GameError('ESTATE_CHANGED','Проверьте состояние постройки.',409);
        $node=$option['node'];
        $project=$option['project'];
        if (!$node) {
            $build=Build::begin($user,['parent_id'=>$id,'template_id'=>$option['template'],'labor_budget'=>'0.0000',
                'top_up'=>false,'terms_digest'=>$option['digest']]+$option['cell'],$op);
            $node=(int)$build->node_id;
            $project=(int)$build->id;
        }
        $current=Node::requireOne($id);
        $current->requireOwner($user);
        $settings=json_decode($current->settings_json,false,flags:JSON_THROW_ON_ERROR);
        if ($settings===[]) $settings=new \stdClass();
        $settings->estate_facility=$node;
        if ($db->createCommand()->update('world_node',['revision'=>new Expression('[[revision]]+1'),
            'settings_json'=>json_encode($settings,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)],
            ['id'=>$id,'owner_user_id'=>$user,'revision'=>$current->revision])->execute()!==1)
            throw new GameError('ESTATE_CHANGED','Обновите данные стоянки.',409);
        return ['estate_action'=>'improve','choice'=>$option['code'],'facility_id'=>$node,
            'price'=>$option['fee'],'build_id'=>$project,'changed_node_ids'=>[$id,$node]];
    }
}
