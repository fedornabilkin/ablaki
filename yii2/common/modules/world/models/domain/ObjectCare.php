<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{BuildMaterials, Node};
use common\modules\world\modules\craft\models\domain\ToolService;
use common\modules\world\support\GameError;
use yii\db\{Connection, Expression, Query};

/** One clock per physical structure. Map land and deployed equipment have no second clock. */
final class ObjectCare
{
    private const DAY = 86400;

    public static function scan(Connection $db, int $now, int $limit=40): int
    {
        if (!$db->getTransaction()) throw new \LogicException('Use the locked wear scan.');
        $schema=$db->getTableSchema('world_node');
        if (!$schema || !$schema->getColumn('settings_json') || !$schema->getColumn('template_id')
            || !$db->getTableSchema('world_build')?->getColumn('job_kind')) return 0;
        $root=(new Query())->select('active_world_id')->from('world_registry')->where(['id'=>1])->scalar($db);
        if (!$root) return 0;
        $at = $db->driverName==='pgsql'
            ? "CAST(NULLIF(n.settings_json,'') AS jsonb)->'care_v1'->>'at'"
            : "json_extract(NULLIF(n.settings_json,''),'$.care_v1.at')";
        $query=(new Query())->select(['n.id','n.revision','n.max_condition','n.condition','n.settings_json','n.exposure_class',
            'n.node_type','t.materials_json'])->from(['n'=>'world_node'])->leftJoin(['t'=>'world_template'],'t.id=n.template_id')
            ->where(['n.root_id'=>$root,'n.status'=>'active','n.node_type'=>['PLOT','BUILDING','CHEST','BED','ROOM','PLACE']])
            ->andWhere(['not exists',(new Query())->select('c.descendant_id')->from(['c'=>'world_node_closure'])
                ->innerJoin(['a'=>'world_node'],'a.id=c.ancestor_id')->where('c.descendant_id=n.id')->andWhere(['<>','a.status','active'])])
            ->andWhere(['>','n.owner_user_id',0])->andWhere(['>','n.max_condition',1])
            ->andWhere(['not in','n.id',(new Query())->select('node_id')->from('world_build')->where(['status'=>'building'])
                ->andWhere(['<>','job_kind','estate_parts'])])
            ->andWhere("COALESCE(CAST(($at) AS BIGINT),0)<=:cutoff",[':cutoff'=>$now-self::DAY])
            ->orderBy('n.id')->limit(min(100,max(1,$limit)));
        if ($db->getTableSchema('world_shelter_deployment')) {
            $query->andWhere(['not in','n.id',(new Query())->select('node_id')->from('world_shelter_deployment')
                ->where(['not',['active_instance_id'=>null]])->andWhere(['not',['node_id'=>null]])]);
        }
        $rows=$query->all($db);
        $walls=[];
        if ($rows && $db->getTableSchema(EstateSeries::TABLE)) {
            $walls=(new Query())->from(EstateSeries::TABLE)->where(['house_id'=>array_column($rows,'id'),
                'kind'=>'estate','number'=>1])->andWhere(['not',['finished_at'=>null]])->indexBy('house_id')->all($db);
        }
        $recipes=[]; $codes=[];
        foreach ($rows as $r) {
            $items=json_decode($r['materials_json'] ?: '[]',true) ?: [];
            $recipes[$r['id']]=$items;
            $codes+=$items;
        }
        $names=$codes ? (new Query())->select(['name','code'])->from('craft_item')->where(['code'=>array_keys($codes)])->indexBy('code')->column($db) : [];
        $count=0;
        foreach ($rows as $row) {
            $settings=json_decode($row['settings_json'] ?: '{}',false,flags:JSON_THROW_ON_ERROR);
            if ($settings===[]) $settings=new \stdClass();
            if (!is_object($settings)) continue;
            $recipe=$recipes[$row['id']];
            $before=(int)$row['condition']; $max=(int)$row['max_condition'];
            $old=$settings->care_v1 ?? null;
            // Per real day, like equipment. Stone and metal reduce the exposed share.
            $wall=$walls[$row['id']]??null;
            // Only a complete exposure interval after installation earns the reduction.
            $extra=$old && $wall && (int)$wall['finished_at']<=(int)$old->at && EstateImprovements::completed($wall,15) ? 15 : 0;
            $rate=self::dailyRate($row,$recipe,$extra);
            // Never backdate installation, accelerate a catch-up after downtime or raise broken objects.
            $work=$old ? $rate*$max + (int)$old->remainder : 0;
            $after=$before>1 ? max(1,$before-intdiv($work,10000)) : $before;
            $settings->care_v1=(object)['at'=>$now,'remainder'=>$work%10000,'recipe'=>$recipe,
                'names'=>array_intersect_key($names,$recipe)];
            $count+=$db->createCommand()->update('world_node',[
                'condition'=>$after,'settings_json'=>json_encode($settings,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
                'revision'=>new Expression('[[revision]]+1'),
            ],['id'=>$row['id'],'revision'=>$row['revision'],'condition'=>$before,'status'=>'active'])->execute();
        }
        return $count;
    }

    public static function dailyRate(array $row,array $recipe,int $extraStone=0): int
    {
        $rate=match($row['exposure_class'] ?? '') {
            'covered'=>100, 'indoor'=>25, default=>in_array($row['node_type'],['ROOM','PLACE'],true)?25:400,
        };
        $parts=max(1,array_sum($recipe)+$extraStone);
        $hard=$extraStone+array_sum(array_intersect_key($recipe,array_flip(['classic-stone','classic-ingot','classic-brick'])));
        return $rate-intdiv($rate*$hard,2*$parts);
    }

    public static function terms(array $row,array $settings): array
    {
        $care=$settings['care_v1']??null;
        $missing=(int)$row['max_condition']-(int)$row['condition'];
        if (!$care || $missing<1) return [];
        $parts=[];
        foreach ($care['recipe'] as $code=>$qty) {
            if ((int)$qty<=0) continue;
            $parts[$code]=['name'=>$care['names'][$code]??$code,
                'qty'=>ToolService::portion((int)$qty,$missing,(int)$row['max_condition'],1)];
        }
        ksort($parts);
        return $parts;
    }

    public static function supply(Node $node,int $user,string $operation,?array $accepted,bool $automatic): array
    {
        $parts=self::terms($node->getAttributes(),json_decode($node->settings_json ?: '{}',true) ?: []);
        $cost=array_map(static fn($p)=>$p['qty'],$parts);
        if (!$automatic) {
            $accepted??=[]; ksort($accepted);
            if ($accepted!==$cost) throw new GameError('REPAIR_COST_CHANGED','Обновите карту и проверьте расход материалов перед ремонтом.');
        }
        BuildMaterials::consume($user,$cost,$operation,(int)$node->id);
        return $cost;
    }
}
