<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;

/** One single-plot tariff shared by its 25 parts. No second ring or quantity discount. */
final class TerritoryPrice
{
    private static function cents(string $amount, bool $credit = false): int
    {
        $money = Money::parse($amount);
        if ($money->isNegative()) throw new \UnexpectedValueException('Negative map amount.');
        $units = (int)str_replace('.', '', $money->decimal());
        // Never bill fractions of a cent. Historic receipts round in the player's favour.
        return intdiv($units, 100) + (int)($credit && $units % 100);
    }

    private static function amount(int $cents): string
    {
        return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT).'00';
    }

    public static function split(string $price, array $data, bool $owned): array
    {
        $gross = self::cents($price);
        $due = $owned ? 0 : $gross;
        $indices = [];
        foreach (str_split($data['grid']) as $i=>$state) {
            if ($state !== '2') { $indices[] = $i; continue; }
            $paid = self::cents((string)($data['transactions'][$i]['price'] ?? '0'), true);
            $share = intdiv($gross,25) + (int)($i < $gross%25);
            $due = max(0, $due - ($paid || !empty($data['settled'][$i]) ? $paid : $share));
        }
        $parts = array_fill(0,25,'0.0000');
        $count = count($indices);
        if (!$count) $due = 0;
        foreach ($indices as $j=>$i) $parts[$i] = self::amount(intdiv($due,$count) + (int)($j < $due%$count));
        return ['remaining'=>self::amount($due),'parts'=>$parts,'known'=>25-substr_count($data['grid'],'0')];
    }

    public static function offer(array $cell, array $pricing): array
    {
        $data = CampSurveyGrants::read($cell['survey_json'], SurveyLine::EMPTY);
        $full = WorldMapCells::purchasePricing($pricing,[['x'=>(int)$cell['x'],'y'=>(int)$cell['y']]])['total'];
        return self::split($full,$data,$cell['state']==='open');
    }

    public static function pricing(array $points, array $offers, ?array $parent, bool $included): array
    {
        $units = []; $total = Money::parse('0');
        foreach ($points as $p) {
            if ($included) $price = '0.0000';
            elseif ($parent) $price = $offers[$parent['x'].':'.$parent['y']]['parts'][SurveyLine::index($p['x'],$p['y'])];
            else {
                $offer = $offers[$p['x'].':'.$p['y']];
                if ($offer['known'] < 25) throw new GameError('TERRITORY_INCOMPLETE',
                    'Для покупки всего участка исследуйте все клетки внутри. Исследовано '.$offer['known'].' из 25. Можно покупать по одной.',422);
                $price = $offer['remaining'];
            }
            $total = $total->add(Money::parse($price));
            $units[] = $p + ['price'=>$price,'gross_price'=>$price];
        }
        return ['quantity'=>count($points),'unit_prices'=>$units,'gross_total'=>$total->decimal(),'discount_bps'=>0,
            'discount_amount'=>'0.0000','total'=>$total->decimal(),'currency'=>'Cr','curve'=>'territory'];
    }
}
