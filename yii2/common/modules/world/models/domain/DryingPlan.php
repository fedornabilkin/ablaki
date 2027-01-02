<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\value\Money;

/**
 * Non-binding checks for a private batch, never a command. All values are
 * server inputs. Reject unknown terms rather than pricing a missing product.
 * Work, transit, confirmed payment and acceptance are separate prerequisites.
 */
final class DryingPlan
{
    public const ROOTS = 10;
    public const PORTIONS = 4;
    public const DAYS = 365;

    /** The recipe must be published separately. Ordinary cooked food is not dry food. */
    public static function recipe(array $profile, string $product): ?array
    {
        $definition=$profile['items'][$product]??[];
        if ($product === '' || in_array($product,[NpcCanteen::DISH,'world-travel-ration','world-vegetable-broth'],true)
            || ($definition['kind']??null)!=='consumable' || !is_int($definition['restore_health']??null)
            || $definition['restore_health']<1 || $definition['restore_health']>100) return null;
        $matches = [];
        foreach ($profile['recipes'] ?? [] as $code => $recipe) {
            if (($recipe['output'] ?? null) !== $product || ($recipe['quantity'] ?? null) !== self::PORTIONS ||
                ($recipe['ingredients'] ?? []) !== ['world-carrot'=>self::ROOTS] || empty($recipe['context'])) continue;
            $matches[$code] = $recipe;
        }
        return count($matches) === 1 ? $matches : null;
    }

    /** Combine evidence from HarvestPurchase only. No credit for the same
     * receipt or movement twice. Reconcile merged stacks in full. A subsequent move invalidates
     * the plan, so the command must reload these proofs before attempting it. */
    public static function basket(int $world, int $buyer, int $storage, array $proofs): ?Money
    {
        if (min($world,$buyer,$storage)<1 || count($proofs)>self::ROOTS) return null;
        $seen = $stacks = $present = $moves = [];
        $amount = Money::parse('0');
        $roots = 0;
        foreach ($proofs as $sale) {
            if (!$sale || $sale['world']!==$world || $sale['buyer']!==$buyer || $sale['destination']!==$storage
                || !$sale['isolated'] || !$sale['fresh'] || $sale['roots']<1 || $sale['roots']>self::ROOTS
                || isset($seen[$sale['receipt']]) || $sale['receipt']<1) return null;
            $seen[$sale['receipt']]=true;
            $physical=0;
            foreach ($sale['stacks'] as $row) {
                $id=$row['inventory_id'];
                $move=$row['movement'];
                if ($id<1 || $move<1 || isset($moves[$move]) || $row['quantity']<1) return null;
                $moves[$move]=true;
                $present[$id]??=$row['on_hand'];
                if ($present[$id]!==$row['on_hand']) return null;
                $stacks[$id]=($stacks[$id]??0)+$row['quantity'];
                $physical+=$row['quantity'];
            }
            $paid=Money::parse($sale['paid_cr']);
            if ($physical!==$sale['roots'] || $paid->isNegative() || $paid->isZero()) return null;
            $amount=$amount->add($paid);
            $roots+=$physical;
        }
        return $roots===self::ROOTS && $present===$stacks ? $amount : null;
    }

    /** Allocation at completion, expressed in game seconds. This result is
     * not stock. A receipt requires a distinct committed transformation. */
    public static function allocation(int $completedGameAt, Money $total): array
    {
        $life=self::DAYS * 86400;
        if ($completedGameAt<1 || $completedGameAt>PHP_INT_MAX-$life || $total->isNegative()
            || $total->ratioFloor(1,self::PORTIONS)->isZero()) {
            throw new \InvalidArgumentException('Invalid dry batch cost or completion date.');
        }
        $units=[];
        for ($n=0; $n<self::PORTIONS; $n++) {
            $units[]=PaidPortions::rangeCost($total,self::PORTIONS,$n,1)->decimal();
        }
        return ['expires_game_at'=>$completedGameAt+$life,'unit_costs_cr'=>$units];
    }

    /** Free after existing reservations. Never derive a physical slot from housing alone. */
    public static function stockProblem(int $residents, int $districtRoots, int $availableAtSource,
        int $heldPortions, int $spaceInPortions, bool $habitable): ?string
    {
        if ($residents < 1 || $residents > intdiv(PHP_INT_MAX-4,8) ||
            min($districtRoots,$availableAtSource,$heldPortions,$spaceInPortions) < 0 || $availableAtSource > $districtRoots) {
            throw new \InvalidArgumentException('Invalid physical stock snapshot.');
        }
        if ($availableAtSource < self::ROOTS) return 'SOURCE_SHORT';
        if ($districtRoots - self::ROOTS < intdiv(8 * $residents + 4, 5)) return 'FRESH_RESERVE';
        if ($heldPortions > ($habitable ? 44 : 36) - self::PORTIONS || $spaceInPortions < self::PORTIONS) return 'NO_SPACE';
        return null;
    }

    /** Advance only on a newly verified income line. The third-of-unit
     * remainder is carried, never credited as spendable money. */
    public static function accrue(Money $batch, Money $free, Money $prior, Money $newIncome, int $carry): array
    {
        if ($carry < 0 || $carry > 2 || $batch->isNegative() || $batch->isZero() || $free->isNegative()
            || $prior->isNegative() || $newIncome->isNegative()) throw new \InvalidArgumentException('Invalid earnings update.');
        $forty = Money::parse('40');
        $limit = $batch->compare($forty) > 0 ? $batch : $forty;
        if ($free->compare($limit) < 0) $limit = $free;
        $share = $newIncome->ratioFloor(1,3);
        $remainder = $newIncome->subtract($share->multiply(3));
        $carry += (int)substr($remainder->decimal(), -1);
        if ($carry >= 3) {
            $carry -= 3;
            $share = $share->add(Money::parse('0.0001'));
        }
        $unfilled = $limit->subtract($prior);
        if ($unfilled->compare($share) <= 0) return ['allowance'=>$limit, 'carry'=>0];
        return ['allowance'=>$prior->add($share), 'carry'=>$carry];
    }

    /** Allowance already reflects prior spending. Remove all pending holds. */
    public static function moneyProblem(Money $batch, Money $meal, Money $free, Money $allowance, Money $held): ?string
    {
        if ($batch->isNegative() || $batch->ratioFloor(1,self::PORTIONS)->isZero() || $meal->isNegative() || $meal->isZero()) {
            return 'PRICE_UNAVAILABLE';
        }
        if ($free->isNegative() || $allowance->isNegative() || $held->isNegative()) {
            throw new \InvalidArgumentException('Invalid funding snapshot.');
        }
        if ($allowance->subtract($held)->compare($batch) < 0) return 'EARNINGS_SHORT';
        $remaining = $free->subtract($batch);
        if ($remaining->isNegative() || $remaining->compare(Money::parse('7'))<0) return 'PROTECTED_CASH';
        return $remaining->subtract(Money::parse('7'))->ratioFloor(1,3)->compare($meal)<0 ? 'PROTECTED_CASH' : null;
    }
}
