<?php
namespace common\modules\world\modules\economy\models\domain;

use yii\db\Connection;
use yii\db\Query;

/** A parent's tariff applies to its direct financial children. Each world supplies its own fallback. */
final class BudgetRules
{
    public const DEFAULT_BPS = 1000;
    public const ACTIVATION = 'economy.budget.activate';
    private static ?\WeakMap $active = null;

    public function __construct(private readonly Connection $db) {}

    public static function installed(Connection $db): bool
    {
        if (!$db->schema->getTableSchema('economy_child_policy')) return false;
        $transaction = $db->getTransaction();
        $scope = $transaction ?? $db;
        self::$active ??= new \WeakMap();
        if (isset(self::$active[$scope]) || isset(self::$active[$db])) return true;
        // MySQL exposes the new table before the settlement transaction commits.
        // A failed transition must leave the previous money flow available.
        $active = (new Query())->from('game_operation')->where([
            'id' => self::activationId(), 'type' => self::ACTIVATION,
        ])->exists($db);
        if ($active && (!$transaction || $transaction->level === 1)) self::$active[$scope] = true;
        return $active;
    }

    public static function activationId(): string { return substr(hash('sha256', self::ACTIVATION), 0, 32); }

    public static function incomeRole(Connection $db): string
    {
        return self::installed($db) ? 'budget' : 'treasury';
    }

    public function ensureWorld(int $root): void
    {
        $this->db->createCommand()->upsert('economy_child_policy', [
            'node_id' => $root, 'rate_bps' => self::DEFAULT_BPS, 'revision' => 1,
        ], false)->execute();
    }

    /** The built-in world rate also covers a new world before its first financial command. */
    public function forChildren(int $parent, int $root): array
    {
        $rows = (new Query())->from('economy_child_policy')->where(['node_id' => [$parent, $root]])
            ->indexBy('node_id')->all($this->db);
        $source = isset($rows[$parent]) ? $parent : $root;
        $rule = $rows[$source] ?? ['rate_bps' => self::DEFAULT_BPS, 'revision' => 1];
        return ['rate_bps' => (int)$rule['rate_bps'], 'revision' => (int)$rule['revision'],
            'source_node_id' => $source, 'source' => $source === $root ? 'world' : 'parent',
            'configured_here' => $parent === $root || isset($rows[$parent])];
    }

    /** Show the effective rate before the first transaction opens a financial account. */
    public function prospective(int $node): array
    {
        $parent = (new Query())->select('parent_id')->from('world_node')->where(['id' => $node])->scalar($this->db);
        if ($parent === false) throw new \RuntimeException('Financial object missing.');
        return $this->outgoing($node, [
            'history_id' => null, 'parent_node_id' => $parent === null ? null : (new EconomyHierarchy($this->db))->financialNode((int)$parent),
            'basis' => 'collected_revenue', 'due_seconds' => null, 'loss_policy' => null,
        ]);
    }

    public function outgoing(int $node, array $link): array
    {
        $place = (new Query())->select(['id','name','root_id'])->from('world_node')
            ->where(['id' => $link['parent_node_id'] ?? $node])->one($this->db);
        if (!$place) throw new \RuntimeException('Financial parent missing.');
        $rule = $this->forChildren((int)$place['id'], (int)$place['root_id']);
        return array_merge($link, $rule, [
            'status' => 'published', 'rate_bps' => $link['parent_node_id'] === null ? 0 : $rule['rate_bps'],
            'parent_name' => $link['parent_node_id'] === null ? null : $place['name'],
        ]);
    }
}
