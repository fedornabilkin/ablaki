<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Build,BuildClock,BuildWork,Node};
use common\modules\world\support\GameError;
use yii\db\{Expression,Query};

/** An unpaid part cannot earn time. The original heartbeat and autonomous
 * checkpoint share one limit. No future materials, wages or cash are held. */
final class EstateSeries
{
    public const TABLE='world_estate_receipt';

    public static function applies(Build $build): bool
    {
        return in_array($build->getAttribute('job_kind'),['estate_parts','house_parts'],true);
    }

    public static function rows(Build $build): array
    {
        return (new Query())->from(self::TABLE)->where(['build_id'=>$build->id])
            ->orderBy('number')->all(Build::getDb());
    }

    private static function last(Build $build): array
    {
        $rows=self::rows($build);
        $row=end($rows);
        if (!$row || count($rows)!==(int)$row['number'] || count($rows)>EstateCost::COUNT
            || (int)$row['house_id']!==(int)$build->node_id || (int)$row['site_id']!==(int)$build->parent_id
            || (int)$row['user_id']!==(int)$build->owner_user_id || $row['kind'].'_parts'!==$build->job_kind)
            throw new GameError('ESTATE_RECEIPT','Проверьте чеки этого проекта.',409);
        return $row;
    }

    public static function limit(Build $build): int
    {
        if (!self::applies($build)) return (int)$build->required_seconds;
        $row=self::last($build);
        if ($row['paused'] || $row['finished_at']) return (int)$build->worked_seconds;
        return min((int)$row['work_to'],(int)$build->required_seconds);
    }

    public static function canWork(Build $build): bool
    {
        return !self::applies($build) || (int)$build->worked_seconds<self::limit($build);
    }

    public static function acceptsInterval(Build $build,int $from): bool
    {
        if (!self::applies($build)) return true;
        $last=self::last($build);
        return !$last['paused'] && !$last['finished_at'] && $from>=(int)$last['ready_at'];
    }

    public static function pause(Build $build,bool $pause,string $op): void
    {
        $build->assertOpen();
        if ($pause) {
            BuildClock::checkpoint($build,time());
            BuildWork::closeAll((int)$build->id);
            $build->finish($op);
            if ($build->status!=='building') return;
        }
        $row=self::last($build);
        if ($build->job_kind==='estate_parts') {
            if (!$pause && Build::find()->where(['active_node_id'=>$build->node_id])->exists())
                throw new GameError('ESTATE_REPAIR','Сначала завершите ремонт дома.',409);
            $build->active_node_id=$pause || $row['finished_at'] ? null : $build->node_id;
        }
        if (Build::getDb()->createCommand()->update(self::TABLE,['paused'=>(int)$pause,'ready_at'=>time()],
            ['id'=>$row['id'],'paused'=>(int)!$pause])->execute()!==1)
            throw new GameError('ESTATE_CHANGED','Обновите состояние проекта.',409);
        $build->revision++;
        if (!$build->save(false)) throw new \RuntimeException('Cannot save pause.');
    }

    /** Returns true only when normal house completion must continue. */
    public static function finish(Build $build,string $operation): bool
    {
        $last=self::last($build);
        if ($last['finished_at'] || (int)$build->worked_seconds<(int)$last['work_to']) return false;
        $db=Build::getDb();
        if ($db->createCommand()->update(self::TABLE,['finished_at'=>time()],
            ['id'=>$last['id'],'finished_at'=>null])->execute()!==1) throw new \RuntimeException('Duplicate work settlement.');
        BuildWork::closeAll((int)$build->id);
        if ((int)$last['number']<EstateCost::COUNT) {
            // An existing home is still exposed. Between parts release its repair slot.
            if ($build->job_kind==='estate_parts') {
                $build->active_node_id=null;
                if (!$build->save(false,['active_node_id'])) throw new \RuntimeException('Cannot release repair slot.');
            }
            return false;
        }
        if ((int)$build->worked_seconds!==(int)$build->required_seconds)
            throw new \RuntimeException('Missing estate work.');
        if ($build->job_kind==='house_parts') {
            $node=$build->node;
            $settings=json_decode($node->settings_json,true,32,JSON_THROW_ON_ERROR);
            $paid=\common\modules\world\modules\economy\value\Money::parse('0');
            foreach (self::rows($build) as $receipt) $paid=$paid->add(\common\modules\world\modules\economy\value\Money::parse((string)$receipt['price']));
            $settings['accepted_build_price_cr']=$paid->decimal();
            $node->settings_json=\yii\helpers\Json::encode((object)$settings);
            if (!$node->save(false,['settings_json'])) throw new \RuntimeException('Cannot save accepted house price.');
            return true;
        }

        // A title on the existing private site. Do not change the template,
        // the city relation, access, housing, stored objects or remaining condition.
        $site=Node::requireOne($build->parent_id);
        $site->requireOwner((int)$build->owner_user_id);
        $house=Node::requireOne($build->node_id);
        $house->requireOwner((int)$build->owner_user_id);
        if ($house->status!=='active' || (int)$house->parent_id!==(int)$site->id
            || (int)$site->root_id!==(int)$last['world_id'] || !NodeAvailability::activePath($db,(int)$house->id))
            throw new GameError('ESTATE_UNAVAILABLE','Для завершения нужен действующий дом на этой стоянке.',409);
        $build->status='completed'; $build->finished_at=time(); $build->active_node_id=null; $build->revision++;
        if (!$build->save(false)) throw new \RuntimeException('Cannot finish estate.');
        // One completed series is the authoritative title, never a new public plot.
        if ($db->createCommand()->update('world_node',['revision'=>new Expression('[[revision]]+1')],
            ['id'=>$site->id,'owner_user_id'=>$site->owner_user_id])->execute()!==1) throw new \RuntimeException('Site changed.');
        EconomyRuntime::fact($db,(int)$build->owner_user_id,'built:estate',1,$operation);
        return false;
    }
}
