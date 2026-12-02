<?php
use common\modules\world\models\domain\DefaultTreasuryPolicy;
use common\modules\world\modules\economy\models\domain\{BudgetRules, EconomyHierarchy, TreasuryLedger};
use common\modules\world\support\{Locks, WorldMigration};
use yii\db\Query;

class m261202_050000_unified_object_budget extends WorldMigration
{
    public function safeUp()
    {
        $this->table('economy_child_policy', [
            'node_id' => $this->reference('world_node') . ' NOT NULL PRIMARY KEY',
            'rate_bps' => $this->integer()->notNull(), 'revision' => $this->integer()->notNull(),
        ]);
        $this->foreign('fk_child_policy_node', 'economy_child_policy', 'node_id', 'world_node');
        $this->db->schema->refreshTableSchema('economy_child_policy');
        // MySQL commits DDL. Keep all balance and obligation changes in their own transaction.
        $this->db->transaction(function () {
            $db = $this->db;
            (new Locks($db))->row('world_registry', ['id' => 1]);
            $db->createCommand()->upsert('game_operation', [
                'id' => BudgetRules::activationId(), 'user_id' => null, 'type' => BudgetRules::ACTIVATION,
                'created_at' => time(),
            ], false)->execute();
            $rules = new BudgetRules($db);
            foreach ((new Query())->select('id')->from('world_node')->where(['node_type' => 'WORLD'])->column($db) as $root) $rules->ensureWorld((int)$root);
            $histories = (new Query())->select('r.subject_id')->from(['r' => 'economy_parent_rule'])
                ->innerJoin(['h' => 'economy_parent_history'], '[[r.history_id]]=[[h.id]]')
                ->where(['h.status' => ['root', 'unconfigured']])->column($db);
            foreach ($histories as $subject) DefaultTreasuryPolicy::initialPolicy($db, (int)$subject, $this->operation());

            $hierarchy = new EconomyHierarchy($db);
            $ledger = new TreasuryLedger($db);
            $open = (new Query())->select('account_id')->from('economy_treasury_receipt')->where(['closed_at' => null]);
            $sources = (new Query())->select(['s.node_id','a.id'])->from(['a' => 'economy_account'])
                ->innerJoin(['s' => 'economy_subject'], '[[s.id]]=[[a.subject_id]]')
                ->where(['a.role' => 'treasury'])->andWhere(['or', ['<>','a.amount',0], ['<>','a.reserved',0], ['a.id' => $open]])->all($db);
            foreach ($sources as $source) {
                $node = (int)$source['node_id'];
                do {
                    $accounts = $hierarchy->accounts($node);
                    if ((int)($accounts['treasury']['id'] ?? 0) !== (int)$source['id']) throw new RuntimeException('Unexpected treasury owner.');
                    $plan = $ledger->planCollection($node, $accounts, time(), true);
                    $ledger->collect($node, $accounts, $plan, $this->operation());
                } while ($plan['terms']['more_pending']);
            }
            $pending = (new Query())->select(['o.id','s.node_id'])->from(['o' => 'economy_obligation'])
                ->innerJoin(['a' => 'economy_account'], '[[a.id]]=[[o.budget_account_id]]')
                ->innerJoin(['s' => 'economy_subject'], '[[s.id]]=[[a.subject_id]]')->where(['o.status' => 'pending']);
            while ($invoices = $pending->orderBy('o.id')->limit(100)->all($db)) {
                foreach ($invoices as $invoice) {
                    $node = (int)$invoice['node_id'];
                    $accounts = $hierarchy->accounts($node);
                    $payment = $ledger->planPayment($node, $accounts, (int)$invoice['id']);
                    $ledger->pay($accounts, $payment, $this->operation());
                }
            }
            if ($open->exists($db) || (new Query())->from('economy_budget_reservation')->where(['released_at' => null])->exists($db)
                || (new Query())->from('economy_account')->where(['role' => 'treasury'])->andWhere(['or', ['<>','amount',0], ['<>','reserved',0]])->exists($db)) {
                throw new RuntimeException('Unsettled treasury balance or reservation.');
            }
        });
    }

    private function operation(): string
    {
        $id = bin2hex(random_bytes(16));
        $this->db->createCommand()->insert('game_operation', ['id' => $id, 'user_id' => null,
            'type' => 'economy.budget.transition', 'created_at' => time()])->execute();
        return $id;
    }
}
