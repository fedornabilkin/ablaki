<?php
namespace common\modules\world\modules\economy\models\domain;

use common\modules\world\models\domain\StarterFunding;
use common\modules\world\models\domain\WorldAccessPolicy;
use common\modules\world\models\domain\WorldFlags;
use common\modules\world\models\domain\WorldQuery;
use common\modules\world\modules\economy\value\Money;
use common\modules\world\modules\economy\value\ReportAmount;
use common\modules\world\support\CanonicalJson;
use common\modules\world\support\CommandBus;
use common\modules\world\support\GameError;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;

/** Move only uncommitted credits between the same owner's budgets. */
final class BudgetCollection
{
    private const COMMAND = 'world.economy.budget-collect';

    public function __construct(private readonly Connection $db, private readonly WorldFlags $flags) {}

    public static function input(int $node, mixed $level): array
    {
        if ($level !== 'all' && (!is_int($level) || $level < 1 || $level > OwnedFinanceHierarchy::MAX_DEPTH)) {
            throw new GameError('INVALID_COLLECTION_LEVEL', 'Выберите уровень дочерних объектов или все уровни.', 422);
        }
        return ['node_id' => $node, 'level' => $level];
    }

    private function descendants(int $user, array $place, int|string $level = 'all'): array
    {
        $depth = $level === 'all' ? OwnedFinanceHierarchy::MAX_DEPTH : $level;
        $nodes = (new OwnedFinanceHierarchy($this->db))->branch($user, $place, $depth);
        unset($nodes[$place['id']]);
        return $level === 'all' ? $nodes : array_filter($nodes, static fn(array $node) => $node['depth'] === $level);
    }

    private function budgets(array $nodes): Query
    {
        return (new Query())->from(['a' => 'economy_account'])
            ->innerJoin(['s' => 'economy_subject'], '[[s.id]] = [[a.subject_id]]')
            ->where(['s.node_id' => array_keys($nodes), 'a.role' => 'budget', 'a.currency' => 'Cr']);
    }

    public function summary(int $user, array $place): ?array
    {
        $nodes = $this->descendants($user, $place);
        if (!$nodes) return null;
        $totals = $this->budgets($nodes)->select([
            'budget' => new Expression('SUM([[a.amount]])'),
            'available' => new Expression('SUM([[a.amount]] - [[a.reserved]])'),
        ])->one($this->db);
        return [
            'budget' => ReportAmount::decimal($totals['budget']),
            'available' => ReportAmount::decimal($totals['available']),
            'levels' => array_values(array_unique(array_column($nodes, 'depth'))),
        ];
    }

    private function prepare(int $user, array $input): array
    {
        $this->flags->requireFlag('world_read');
        WalletSchema::requireReady($this->db);
        if (!BudgetRules::installed($this->db)) {
            throw new GameError('ECONOMY_NOT_READY', 'Сбор доступен после перехода на единый бюджет.');
        }
        $place = (new WorldQuery($this->db, new WorldAccessPolicy($user)))->node($input['node_id']);
        $nodes = $this->descendants($user, $place, $input['level']);
        $sources = $this->budgets($nodes)
            ->select(['s.node_id', 'a.id', 'a.amount', 'a.reserved', 'a.revision'])
            ->andWhere('[[a.amount]] > [[a.reserved]]')
            ->orderBy(['a.id' => SORT_ASC])->all($this->db);
        if (!$sources) {
            throw new GameError('NO_COLLECTIBLE_FUNDS', 'На выбранных уровнях нет свободных средств.');
        }
        $destination = (new EconomyHierarchy($this->db))->accounts($place['id'])['budget'] ?? null;
        if (!$destination) throw new GameError('BUDGET_UNAVAILABLE', 'Бюджет получателя недоступен.');
        $amount = Money::parse('0');
        $lines = [];
        try {
            foreach ($sources as $row) {
                $free = Money::parse((string)$row['amount'])->subtract(Money::parse((string)$row['reserved']));
                $amount = $amount->add($free);
                $lines[] = [
                    'node_id' => (int)$row['node_id'], 'account_id' => (int)$row['id'],
                    'revision' => (int)$row['revision'], 'amount' => $free->decimal(),
                ];
            }
            Money::parse((string)$destination['amount'])->add($amount);
        } catch (\OverflowException $e) {
            throw new GameError('BUDGET_LIMIT', 'Сбор превысит допустимый размер бюджета.');
        }
        $terms = $input + [
            'amount' => $amount->decimal(), 'currency' => 'Cr', 'count' => count($lines),
            'destination_id' => (int)$destination['id'],
            'plan_hash' => hash('sha256', CanonicalJson::encode($lines)),
        ];
        $revisions = ['node:' . $place['id'] => $place['revision'], 'account:' . $destination['id'] => (int)$destination['revision']];
        return compact('terms', 'revisions', 'lines');
    }

    public function preview(int $user, array $input): array
    {
        return (new CommandBus($this->db, $this->flags))->preview($user, self::COMMAND, $input,
            fn() => $this->prepare($user, $input));
    }

    public function execute(int $user, string $key, array $input, string $quote, array $revisions): array
    {
        $bus = new CommandBus($this->db, $this->flags);
        return $bus->execute($user, $key, self::COMMAND, $input, $quote, $revisions,
            function (array $payload, array $terms, string $operation) use ($user, $bus) {
                // CommandBus holds the registry lock. Rebuild the entire plan, including ownership and reserves.
                $plan = $this->prepare($user, $payload);
                if (CanonicalJson::encode($plan['terms']) !== CanonicalJson::encode($terms)) {
                    throw new GameError('COLLECTION_CHANGED', 'Состав объектов или остатки изменились. Повторите расчёт.');
                }
                $root = $payload['node_id'];
                $payments = new BudgetDisbursement($this->db);
                foreach ($plan['lines'] as $line) {
                    $source = $line['node_id'];
                    $payments->toBudget($line['account_id'], $terms['destination_id'], Money::parse($line['amount']),
                        $operation, 'collect-' . $source, "Сбор из объекта #$source в объект #$root", null, 'budget_collection');
                }
                $started = (new StarterFunding($this->db))->settle($root, $operation);
                $changed = array_values(array_unique(array_merge([$root], array_column($plan['lines'], 'node_id'), $started)));
                $result = ['changed_node_ids' => $changed, 'amount' => $terms['amount'], 'currency' => 'Cr', 'count' => $terms['count']];
                $bus->emit($operation, $user, 'world.economy.budget-collected', $result);
                return $result;
            });
    }
}
