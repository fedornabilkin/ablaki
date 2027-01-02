<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\value\Money;

/** Unit of assessment is one settled line, after all mandatory deductions.
 * Allow-list prevents repayments, returned deposits and assistance feeding the fund.
 */
final class DistrictAidPolicy
{
    public const TERM=365*86400;
    public const LIMIT=['meal'=>48,'night'=>120];

    public static function earned(string $kind,string $line): bool
    {
        return match ($kind) {
            'resource_wage','pantry_sale','pantry_trip'=>true,
            'construction_wage','repair_wage'=>preg_match('/^builder-[1-9][0-9]*$/D',$line)===1,
            'market_trade'=>in_array($line,['market-buyback','market-owner'],true),
            'crop_purchase'=>$line==='market-pantry',
            default=>false,
        };
    }

    public static function cap(int $people): Money
    {
        if ($people<0) throw new \InvalidArgumentException('Negative population.');
        return Money::parse('2')->multiply($people);
    }

    public static function fee(int $people,Money $cash,Money $net,Money $wallet,bool $open): Money
    {
        $zero=Money::parse('0');
        if ($cash->isNegative() || $wallet->isNegative() || $net->isNegative()) throw new \InvalidArgumentException('Negative balance.');
        if (!$open) return $zero;
        $space=self::cap($people)->subtract($cash);
        if ($space->compare($zero)<=0) return $zero;
        $due=$net->ratioFloor(25,10000);
        if ($due->compare($wallet)>0) $due=$wallet;
        return $due->compare($space)>0 ? $space : $due;
    }

    /** A second term requires a real debit following the opening of the previous
     * period. Use the journal sequence to distinguish two events in one second. */
    public static function window(int $now,?array $previous,?int $lastPaid): array
    {
        $active=$previous && $now<(int)$previous['starts']+self::TERM;
        return [
            'eligible'=>$lastPaid!==null && ($active || !$previous || $lastPaid>(int)$previous['id']),
            'starts'=>$active?(int)$previous['starts']:null,
            'meal'=>self::LIMIT['meal']-($active?(int)$previous['meals']:0),
            'night'=>self::LIMIT['night']-($active?(int)$previous['nights']:0),
        ];
    }

    public static function split(Money $price,Money $wallet,Money $cash,string $service,array $window,bool $protected): array
    {
        if ($price->isNegative() || $price->isZero() || $cash->isNegative() || $wallet->isNegative()
            || !isset(self::LIMIT[$service])) throw new \InvalidArgumentException('Invalid request.');
        $need=$price->subtract($wallet);
        $reason=match(true) {
            $need->isNegative() || $need->isZero()=>'covered',
            !$window['eligible']=>'contribution',
            $window[$service]<=0=>'limit',
            $protected=>'withdrawal',
            $cash->compare($need)<0=>'funds',
            default=>'available',
        };
        $help=$reason==='available'?$need:Money::parse('0');
        return ['status'=>$reason,'personal'=>$price->subtract($help)->decimal(),'share'=>$help->decimal()];
    }
}
