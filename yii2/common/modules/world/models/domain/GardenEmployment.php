<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\models\domain\{BudgetDisbursement, BudgetSpending, EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\Connection;

/** A guest tends the crop. The garden owns the yield and funds the wage. */
final class GardenEmployment
{
    public function __construct(private readonly Connection $db) {}

    /** Parents of garden-bed in the published catalogue. Legacy plots may have no template. */
    public static function supports(?string $plotKind, ?string $template): bool
    {
        return $plotKind === 'garden' || in_array($template,['garden','small-greenhouse'],true);
    }

    public function quote(int $garden, string $code, int $quantity, ?array $cycle): array
    {
        $offer = $this->terms($garden,$code,$quantity,$cycle);
        $accepted = json_decode($cycle['terms_json'] ?? '{}', true);
        if (empty($accepted['harvest_commitment_id']) && (new BudgetSpending($this->db))->available(
            $offer['harvest_budget_id'])->compare(Money::parse($offer['harvest_reward_cr'])) < 0) {
            throw new GameError('GARDEN_WAGE_UNAVAILABLE', 'В бюджете огорода недостаточно средств для оплаты сбора.');
        }
        return $offer;
    }

    /** Read-only price for a vacancy. Only quote() can authorize its reservation. */
    public function terms(int $garden, string $code, int $quantity, ?array $cycle): array
    {
        $revision = EconomyRuntime::current($this->db) ?? [];
        $price = NpcMaintenance::salePrice($revision, $code);
        $accepted = json_decode($cycle['terms_json'] ?? '{}', true);
        $gardenRow = \common\modules\world\models\Node::requireOne($garden);
        $policy = json_decode($gardenRow->settings_json ?? '{}', true)['hired_extraction'] ?? null;
        $fixed = $accepted['agreed_harvest_cr'] ?? (!$cycle && !empty($policy['enabled']) ? $policy['reward_cr'] : null);
        $bookedPrice = $accepted['harvest_unit_price_cr'] ?? null;
        $unit = $price === null ? null : Money::parse($price);
        if ($bookedPrice !== null) {
            $booked = Money::parse($bookedPrice);
            if ($unit === null || $booked->compare($unit) < 0) $unit = $booked;
        }
        // Unlisted produce still belongs to the employer and earns the ordinary NPC batch wage.
        $reward = $unit ? $unit->multiply($quantity)->ratioFloor(1, 2) : Money::parse($revision['profile']['npc']['reward_cr'] ?? '1.0000');
        if (isset($accepted['harvest_reward_cr'])) {
            $maximum = Money::parse($accepted['harvest_reward_cr']);
            if ($maximum->compare($reward) < 0) $reward = $maximum;
        }
        if ($fixed !== null) $reward = Money::parse($fixed);
        if ($reward->isZero() || $reward->isNegative()) throw new GameError('GARDEN_PRICE_REQUIRED', 'Цена урожая слишком мала для начисления оплаты.');
        $budget = (new EconomyHierarchy($this->db))->accounts($garden)['budget'] ?? null;
        if (!$budget) {
            throw new GameError('GARDEN_WAGE_UNAVAILABLE', 'В бюджете огорода недостаточно средств для оплаты сбора.');
        }
        return ($fixed !== null ? ['agreed_harvest_cr'=>$fixed] : []) + ['harvest_unit_price_cr' => $unit?->decimal(), 'harvest_budget_id' => (int)$budget['id'], 'harvest_reward_cr' => $reward->decimal()];
    }

    public function reserve(array $terms, string $operation): int
    {
        return (new BudgetSpending($this->db))->reserve($terms['harvest_budget_id'], Money::parse($terms['harvest_reward_cr']), 'Оплата сбора урожая', $operation);
    }

    public function close(array $cycle, array $terms, int $worker, string $operation): void
    {
        $accepted = json_decode($cycle['terms_json'], true);
        $hold = isset($accepted['harvest_commitment_id']) ? (int)$accepted['harvest_commitment_id'] : null;
        if (isset($terms['harvest_reward_cr'])) {
            (new BudgetDisbursement($this->db))->wage($terms['harvest_budget_id'], $worker, Money::parse($terms['harvest_reward_cr']),
                $operation, 'harvest-' . $cycle['id'], 'Сбор урожая', $hold);
        }
        if ($hold && ($terms['harvest_reward_cr'] ?? null) !== $accepted['harvest_reward_cr']) {
            (new BudgetSpending($this->db))->release($hold);
        }
    }
}
