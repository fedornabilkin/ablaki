<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Build,Node,NodeTemplate};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\{CanonicalJson,GameError};
use yii\db\Query;

/** The charge is the difference against proven investment in this particular
 * dwelling. Fees, physical inputs and volunteer time are separate quantities. */
final class EstateCost
{
    public const COUNT = 6;

    public static function fee(int $units): string
    {
        return intdiv($units,10000).'.'.str_pad((string)($units%10000),4,'0',STR_PAD_LEFT);
    }

    private static function units(string $value): int
    {
        $v=Money::parse($value);
        if ($v->isNegative()) throw new \RuntimeException('Negative construction cost.');
        return (int)str_replace('.','',$v->decimal());
    }

    public static function goods(array $goods): array
    {
        $goods=array_filter(array_map('intval',$goods));
        ksort($goods);
        foreach ($goods as $units) if ($units<1 || $units>10000) throw new \RuntimeException('Invalid construction quantity.');
        return $goods;
    }

    public static function add(array $a,array $b): array
    {
        foreach ($b as $code=>$qty) $a[$code]=($a[$code]??0)+$qty;
        return self::goods($a);
    }

    public static function proof(int $site,int $user,string $op,array $goods,string $fee): bool
    {
        $db=Node::getDb();
        if (!(new Query())->from('game_operation')->where(['id'=>$op,'user_id'=>$user,'type'=>['world.build.create','world.estate.part']])->exists($db)) return false;
        $lines=(new Query())->from(['t'=>'economy_transfer'])
            ->innerJoin(['a'=>'economy_account'],'a.id=t.source_account_id')
            ->innerJoin(['s'=>'economy_subject'],'s.id=a.subject_id')
            ->where(['t.operation_id'=>$op,'t.line_code'=>'mandatory_fee','t.kind'=>'mandatory_fee',
                's.node_id'=>$site,'a.role'=>'budget'])->select('t.amount')->column($db);
        $price=self::units($fee);
        if ($price ? (count($lines)!==1 || self::units((string)$lines[0])!==$price) : (bool)$lines) return false;
        $spent=(new Query())->from(['m'=>'inventory_movement'])->innerJoin(['i'=>'craft_item'],'m.item_id=i.id')
            ->where(['m.operation_id'=>$op,'m.reason'=>'construction.consume.consume','m.destination_storage_id'=>null])
            ->andWhere(['not',['m.source_storage_id'=>null]])->select(['qty'=>'SUM(m.quantity)','code'=>'i.code'])
            ->groupBy('i.code')->indexBy('code')->column($db);
        return self::goods($spent)===self::goods($goods);
    }

    /** Never credit an admin node, a repair, another household or a cancelled project. */
    public static function prior(Node $house): array
    {
        $db=Node::getDb(); $site=(int)$house->parent_id; $user=(int)$house->owner_user_id;
        $none=['fee'=>'0.0000','goods'=>[],'verified'=>false];
        $project=Build::find()->where(['node_id'=>$house->id,'parent_id'=>$site,'owner_user_id'=>$user,
            'status'=>'completed','job_kind'=>['construction','house_parts']])->all();
        if (count($project)!==1 || !preg_match('/^build-([a-f0-9]{32})$/D',$house->code,$match)) return $none;
        $build=$project[0];
        $materials=self::goods(json_decode($build->materials_json,true,32,JSON_THROW_ON_ERROR));
        $terms=json_decode($house->settings_json,true,32,JSON_THROW_ON_ERROR);
        $fee=$terms['accepted_build_price_cr']??null;
        if ($build->job_kind==='house_parts') {
            $rows=EstateSeries::rows($build);
            if (count($rows)!==self::COUNT || $rows[0]['operation']!==$match[1]) return $none;
            $fee=Money::parse('0'); $used=[];
            foreach ($rows as $ix=>$row) {
                $paid=json_decode($row['goods_json'],true);
                if ((int)$row['number']!==$ix+1 || !$row['finished_at'] || (int)$row['site_id']!==$site
                    || (int)$row['house_id']!==(int)$house->id || (int)$row['user_id']!==$user
                    || !self::proof($site,$user,$row['operation'],$paid,(string)$row['price'])) return $none;
                $fee=$fee->add(Money::parse((string)$row['price']));
                $used=self::add($used,$paid);
            }
            if ($used!==$materials) return $none;
            $fee=$fee->decimal();
        } else {
            $op=$match[1];
            if (!(new Query())->from('game_operation')->where(['id'=>$op,'user_id'=>$user,'type'=>'world.build.create'])->exists($db)) return $none;
            $fee??=(new Query())->from('economy_transfer')->where(['operation_id'=>$op,'kind'=>'mandatory_fee'])->select('amount')->scalar($db);
            if (!$fee || !self::proof($site,$user,$op,$materials,(string)$fee)) return $none;
        }
        return ['fee'=>Money::parse((string)$fee)->decimal(),'goods'=>$materials,'verified'=>true];
    }

    /** Remainders go to the first receipts. A price revision never reprices
     * an executed part or produces a credit balance payable to the player. */
    public static function split(string $price,array $materials,array $credit,array $rows,bool $yard=false): array
    {
        $fee=self::units($price); $goods=self::goods($materials);
        $taken=min($fee,self::units($credit['fee'])); $left=$fee-$taken;
        $net=$goods; $already=[];
        foreach ($goods as $c=>$q) {
            $already[$c]=min($q,$credit['goods'][$c]??0);
            $net[$c]-=$already[$c];
        }
        $paid=0; $used=[];
        foreach ($rows as $row) {
            $paid+=self::units((string)$row['price']);
            $used=self::add($used,json_decode($row['goods_json'],true));
        }
        $budget=$left-$paid; $remaining=$net;
        foreach ($used as $c=>$qty) $remaining[$c]=($remaining[$c]??0)-$qty;
        if ($budget<0 || array_filter($remaining,static fn($n)=>$n<0))
            throw new GameError('ESTATE_REVIEW','Новая смета меньше фактически вложенного. Сохранены все чеки. Требуется сверка.',409);
        $parts=[]; $count=self::COUNT-count($rows);
        for ($i=0;$i<$count;$i++) {
            $share=static fn($n)=>intdiv($n,$count)+(int)($i<$n%$count);
            $number=self::COUNT-$count+$i+1;
            $items=array_map($share,$remaining);
            if ($yard && count($rows)<2) {
                // Physical milestones use only the uncredited stone in the current bill.
                $stone=$remaining['classic-stone']??0;
                $wall=$rows?0:min(15,$stone);
                $court=min(2,$stone-$wall);
                $rest=$stone-$wall-$court;
                $items['classic-stone']=match ($number) {
                    1=>$wall, 2=>$court, default=>intdiv($rest,4)+(int)($number-3<$rest%4),
                };
            }
            $parts[]=['number'=>$number,'fee'=>self::fee($share($budget)), 'goods'=>self::goods($items)];
        }
        return ['full'=>['fee'=>self::fee($fee),'goods'=>$goods],
            'credited'=>['fee'=>self::fee($taken),'goods'=>self::goods($already),'verified'=>$credit['verified']],
            'paid'=>['fee'=>self::fee($paid),'goods'=>$used],
            'left'=>['fee'=>self::fee($budget),'goods'=>self::goods($remaining)],'parts'=>$parts];
    }
}
