<?php
namespace common\modules\world\commands;

use Yii;

/** Read-only, explicitly invoked reports. No credentials, auth rows or player messages are emitted. */
class WorldAuditController extends \yii\console\Controller
{
    private const TABLES = ['user', 'persone', 'history_balance', 'history_rating', 'craft_item', 'craft_recipe', 'craft_inventory', 'craft_container', 'craft_capacity', 'craft_slot_lease', 'craft_tool_wear', 'craft_skill', 'craft_known', 'craft_command'];
    private function output(array $data): int
    {
        $this->stdout(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        return 0;
    }
    public function actionEconomyProfile(): int
    {
        $data = \common\modules\world\models\domain\EconomyProfile::report(\common\modules\world\models\domain\EconomyProfile::load());
        $this->output($data);
        return $data['reachability']['blocked_targets'] || $data['reachability']['blocked_recipes'] ? 1 : 0;
    }
    public function actionPilotFunding(): int
    {
        return $this->output((new \common\modules\world\models\domain\PilotFunding(Yii::$app->db))->snapshot());
    }
    public function actionPilotProgress(int $first, int $second): int
    {
        return $this->output((new \common\modules\world\models\domain\EconomyReport(Yii::$app->db))->pilotProgress($first, $second));
    }
    public function actionEconomyCohort(string $cohort = '', int $afterUser = 0, int $limit = 100): int
    {
        return $this->output((new \common\modules\world\models\domain\EconomyReport(Yii::$app->db))->report($cohort, $afterUser, $limit));
    }
    public function actionConstructionPacing(): int
    {
        $profile = \common\modules\world\models\domain\EconomyProfile::load();
        \common\modules\world\models\domain\EconomyProfile::validate($profile);
        return $this->output(\common\modules\world\domain\ConstructionPacing::report($profile));
    }
    public function actionEconomyScenario(string $scenario = 'first-four-days'): int
    {
        $data = \common\modules\world\models\domain\EconomyScenario::report(
            \common\modules\world\models\domain\EconomyProfile::load(), \common\modules\world\models\domain\EconomyScenario::load(), $scenario);
        $this->output($data);
        return $data['status'] === 'completed' ? 0 : 1;
    }
    public function actionEconomyBootstrapBound(int $days = 2): int
    {
        $config = \common\modules\world\models\domain\EconomyScenario::load();
        $data = \common\modules\world\models\domain\EconomyBootstrapBound::report(
            \common\modules\world\models\domain\EconomyProfile::load(), $config['bootstrap_bound'], $days);
        $this->output($data);
        return $data['status'] === 'impossible_under_fixed_assumptions' ? 1 : 0;
    }
    public function actionStorage(): int
    {
        return $this->output((new \common\modules\world\modules\craft\models\domain\StorageReconciliation(Yii::$app->db))->report());
    }
    public function actionCredits(): int
    {
        return $this->output((new \common\modules\world\modules\economy\models\domain\WalletAudit(Yii::$app->db))->report());
    }
    public function actionAccounts(int $world, int $afterNode = 0, int $limit = 100): int
    {
        return $this->output((new \common\modules\world\modules\economy\models\domain\EconomyAccountBackfill(Yii::$app->db))->report($world, $afterNode, $limit));
    }
    public function actionSchema(): int
    {
        return $this->output((new \common\modules\world\support\WorldSchemaAudit(Yii::$app->db))->report(Yii::getAlias('@console/world-migrations'), self::TABLES));
    }
    public function actionData(): int
    {
        return $this->output((new \common\modules\world\support\WorldInventoryAudit(Yii::$app->db))->report());
    }
    public function actionBaseline(int $afterUser = 0, int $limit = 100): int
    {
        return $this->output((new \common\modules\world\modules\economy\models\domain\FinanceReadSnapshot(Yii::$app->db))->run(function () use ($afterUser, $limit) {
            return \common\modules\world\models\admin\WorldBaseline::run(Yii::$app->db, $afterUser, $limit);
        }));
    }
}
