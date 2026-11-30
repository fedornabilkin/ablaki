<?php
namespace common\modules\world\apiControllers;

use api\modules\v1\traites\AuthTrait;
use common\modules\world\models\domain\NotificationCenter;
use common\modules\world\support\GameError;
use Yii;

class NotificationCenterController extends \yii\rest\Controller
{
    use AuthTrait;
    public function authExceptAction(): array { return ['options']; }
    public function actionOptions() { Yii::$app->response->statusCode = 204; }
    protected function verbs() { return ['index' => ['GET'], 'count' => ['GET'], 'read' => ['POST'], 'read-all' => ['POST'], 'options' => ['OPTIONS']]; }
    public function runAction($id, $params = [])
    {
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        try { return parent::runAction($id, $params); }
        catch (GameError $error) { Yii::$app->response->statusCode = $error->status; return ['code' => $error->reason, 'message' => $error->getMessage()]; }
    }
    private function service(): NotificationCenter { return new NotificationCenter(Yii::$app->db); }
    public function actionIndex(): array
    {
        $cursor = Yii::$app->request->get('cursor');
        if ($cursor !== null && !is_string($cursor)) throw new GameError('INVALID_CURSOR', 'Некорректный курсор.', 422);
        return $this->service()->listing((int)Yii::$app->user->id, $cursor);
    }
    public function actionCount(): array { return $this->service()->count((int)Yii::$app->user->id); }
    public function actionRead($id): array
    {
        if (!ctype_digit((string)$id) || (int)$id < 1) throw new GameError('INVALID_ID', 'Некорректная запись.', 422);
        return $this->service()->read((int)Yii::$app->user->id, (int)$id);
    }
    public function actionReadAll(): array { return $this->service()->readAll((int)Yii::$app->user->id, (string)Yii::$app->request->headers->get('Idempotency-Key', '')); }
}
