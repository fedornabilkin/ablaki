<?php
namespace common\modules\world\apiControllers;

use common\modules\world\models\domain\{AbsenceSummary, WorldActivity};
use common\modules\world\modules\economy\models\domain\FinanceReadSnapshot;
use common\modules\world\support\GameError;
use Yii;

class ActivityController extends CoreController
{
    public function authExceptAction(): array { return [...parent::authExceptAction(), 'chronicle']; }

    protected function verbs()
    {
        return parent::verbs() + ['absence' => ['GET'], 'absence-read' => ['POST'], 'chronicle' => ['GET']];
    }

    public function actionAbsence(): array
    {
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        $period = Yii::$app->request->get('period');
        $cursor = Yii::$app->request->get('cursor');
        if ($cursor !== null && !is_string($cursor)) throw new GameError('INVALID_CURSOR', 'Некорректная страница сводки.', 422);
        $id = $period === null ? null : $this->id($period);
        return (new FinanceReadSnapshot(Yii::$app->db))->run(fn() => (new AbsenceSummary(Yii::$app->db))->page((int)Yii::$app->user->id, $id, $cursor));
    }

    public function actionAbsenceRead(): array
    {
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        $version = Yii::$app->request->post('version');
        if (!is_array($version) || !array_is_list($version) || count($version) !== 2) throw new GameError('INVALID_VERSION', 'Некорректная версия сводки.', 422);
        foreach ($version as $value) {
            if (!is_int($value) || $value < 0 || $value > 999999999999999) throw new GameError('INVALID_VERSION', 'Некорректная версия сводки.', 422);
        }
        return (new AbsenceSummary(Yii::$app->db))->acknowledge((int)Yii::$app->user->id, $this->id(Yii::$app->request->post('period')), $version);
    }

    public function actionIndex(): array
    {
        $scope = Yii::$app->request->get('scope', 'object');
        if (!is_string($scope)) throw new GameError('INVALID_SCOPE', 'Некорректная область событий.', 422);
        return $this->page((int)Yii::$app->user->id, $scope, $scope === 'personal' ? null : $this->id(Yii::$app->request->get('node_id')));
    }

    public function actionChronicle(): array
    {
        return $this->page(0, 'chronicle', null);
    }

    private function page(int $user, string $scope, ?int $node): array
    {
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        $cursor = Yii::$app->request->get('cursor');
        $after = Yii::$app->request->get('after');
        if (($cursor !== null && !is_string($cursor))
            || ($after !== null && (!is_string($after) || !preg_match('/^[0-9]{1,15}$/D', $after)))) throw new GameError('INVALID_CURSOR', 'Некорректный запрос истории.', 422);
        return (new WorldActivity(Yii::$app->db))->history($user, $scope, $node, $cursor, $after === null ? null : (int)$after);
    }
}
