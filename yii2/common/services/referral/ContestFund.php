<?php
namespace common\services\referral;

use common\modules\world\models\domain\{EconomyRuntime, NpcMaintenance, ShelterCatalog};
use common\modules\world\modules\craft\domain\BackpackLayout;
use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection, Query};

final class ContestFund
{
    public const SHARES = [1=>80, 2=>15, 3=>5];

    public static function catalog(Connection $db): array
    {
        $profile = EconomyRuntime::current($db) ?? [];
        $items = (new Query())->select(['code','name','stack_size','storage_kind'])->from('craft_item')
            ->where(['active'=>1])->andWhere(['<>','code',ShelterCatalog::CODE])->andWhere(['between','stack_size',1,10000])
            ->orderBy(['name'=>SORT_ASC,'code'=>SORT_ASC])->indexBy('code')->all($db);
        foreach ($items as $code=>&$item) {
            $item['price'] = NpcMaintenance::salePrice($profile,$code);
            $item['stack_size'] = $item['storage_kind'] === 'chest' ? 1 : (int)$item['stack_size'];
        }
        return $items;
    }

    /** Scale the chosen bundles to the smallest whole-item fund with the requested value shares. */
    public static function calculate(array $catalog, array $choices, array $valuations = []): array
    {
        $unit = 1;
        $costs = $contents = $prices = $names = [];
        foreach (self::SHARES as $place=>$share) {
            $cost = 0;
            foreach (($choices[$place] ?? []) as $code=>$raw) {
                $qty = filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>500000]]);
                if ($qty === false || !isset($catalog[$code])) throw new \InvalidArgumentException('Проверьте выбранные позиции и целые количества.');
                $entry = $catalog[$code];
                $price = $entry['price'] ?? ($valuations[$code] ?? '');
                if (!is_string($price) || !preg_match('/^[0-9]{1,9}(?:\.[0-9]{1,4})?$/D',$price)) {
                    throw new \InvalidArgumentException('Укажите цену в Cr для позиции «'.$entry['name'].'» (до четырёх знаков после точки).');
                }
                $price = Money::parse($price)->decimal();
                $value = (int)str_replace('.','',$price);
                if ($value <= 0) throw new \InvalidArgumentException('Стоимость каждой позиции должна быть положительной.');
                if ($value > intdiv(PHP_INT_MAX - $cost, $qty)) throw self::tooLarge();
                $cost += $value * $qty;
                $contents[$place][$code] = $qty;
                $prices[$code] = $price;
                $names[$code] = $entry['name'];
            }
            if (!$cost) throw new \InvalidArgumentException("Выберите содержимое для места №$place.");
            $costs[$place] = $cost;
            // Each basket value must divide unit * (16, 3, 1) without a remainder.
            $multiple = intdiv($cost, self::gcd($cost,intdiv($share,5)));
            $factor = intdiv($multiple,self::gcd($unit,$multiple));
            if ($unit > intdiv(intdiv(PHP_INT_MAX,20),$factor)) throw self::tooLarge();
            $unit *= $factor;
        }
        $values = [];
        foreach (self::SHARES as $place=>$share) {
            $value = $unit * intdiv($share,5);
            $values[$place] = self::decimal($value);
            $times = intdiv($value,$costs[$place]);
            $slots = 0;
            foreach ($contents[$place] as $code=>$qty) {
                $count = $qty * $times;
                $stack = (int)$catalog[$code]['stack_size'];
                if ($stack < 1 || $count > BackpackLayout::LIMIT * $stack) throw self::tooLarge();
                $slots += intdiv($count + $stack - 1,$stack);
                $contents[$place][$code] = $count;
            }
            if ($slots > BackpackLayout::LIMIT) throw self::tooLarge();
        }
        return ['total'=>self::decimal($unit*20),'values'=>$values,'contents'=>$contents,'prices'=>$prices,'names'=>$names];
    }

    private static function tooLarge(): \InvalidArgumentException
    {
        return new \InvalidArgumentException('Для такого набора точные доли требуют слишком большого ящика. Измените состав или количество.');
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b) { [$a,$b] = [$b,$a % $b]; }
        return $a;
    }

    private static function decimal(int $units): string
    {
        return intdiv($units,Money::SCALE).'.'.str_pad((string)($units % Money::SCALE),4,'0',STR_PAD_LEFT);
    }
}
