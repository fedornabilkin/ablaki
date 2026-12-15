<?php
namespace common\modules\world\modules\economy\models\domain;

use common\modules\world\modules\economy\value\Money;

/** A single account. Ledger and subtree totals have the wider ReportAmount range. */
final readonly class AccountBalanceView
{
    public function __construct(public Money $amount, public Money $reserved) {}

    public static function fromRow(?array $account): self
    {
        return new self(Money::parse((string)($account['amount'] ?? '0')), Money::parse((string)($account['reserved'] ?? '0')));
    }

    public function available(): Money
    {
        return $this->amount->subtract($this->reserved);
    }

    public function fields(): array
    {
        return ['amount' => $this->amount->decimal(), 'reserved' => $this->reserved->decimal(),
            'available' => $this->available()->decimal()];
    }

    public function withTreasury(Money $treasury): array
    {
        $fields = $this->fields();
        return ['budget' => $fields['amount'], 'reserved' => $fields['reserved'],
            'available' => $fields['available'], 'treasury' => $treasury->decimal()];
    }
}
