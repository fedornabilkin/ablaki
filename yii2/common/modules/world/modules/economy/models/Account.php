<?php
namespace common\modules\world\modules\economy\models;

use common\modules\world\domain\NodeProfile;
use common\modules\world\models\Node;
use common\modules\world\modules\economy\models\domain\AccountBalanceView;
use common\modules\world\models\Record;
use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use common\modules\world\modules\economy\models\domain\BudgetFunding;
use common\modules\world\modules\economy\value\Money;

class Account extends Record
{
    public static function tableName() { return 'economy_account'; }
    public static function state(int $node, int $user): array
    {
        self::financialOwner($node, $user);
        $accounts = (new EconomyHierarchy(self::getDb()))->accounts($node);
        return AccountBalanceView::fromRow($accounts['budget'] ?? null)->fields();
    }
    public static function fund(int $node, int $user, string $amount, string $operation): array
    {
        self::financialOwner($node, $user);
        $money = Money::parse($amount);
        if ($money->isZero() || $money->isNegative()) throw new \common\modules\world\support\GameError('INVALID_AMOUNT', 'Введите положительную сумму.', 422);
        $result = (new BudgetFunding(self::getDb()))->contribute($user, $node, $money, 'Бюджет объекта', $operation);
        return self::state($node, $user) + $result + ['contributed_cr' => $money->decimal(), 'message' => 'Бюджет пополнен.'];
    }
    private static function financialOwner(int $node, int $user): void
    {
        $place = Node::readable($node, $user); $place->requireOwner($user);
        if (!NodeProfile::fromRow($place->getAttributes())->finance->hasBudget())
            throw new \common\modules\world\support\GameError('PARENT_BUDGET_REQUIRED', 'У объекта нет собственного бюджета. Откройте родительский объект.', 422);
    }
}
