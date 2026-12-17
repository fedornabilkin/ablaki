<?php
namespace common\modules\world\apiControllers;

use common\modules\world\support\GameError;
use Yii;

class NotificationController extends LegacyController
{
    private function notificationService(): \common\modules\world\models\domain\WorldNotifications { return new \common\modules\world\models\domain\WorldNotifications(Yii::$app->db, $this->flags()); }
    public function actionNotificationPreferences(): array
    {
        if (!Yii::$app->request->isGet) throw new \yii\web\MethodNotAllowedHttpException('Используйте GET.');
        return $this->notificationService()->preferences((int)Yii::$app->user->id);
    }
    public function actionNotificationConfigure(): array
    {
        if (!Yii::$app->request->isPost) throw new \yii\web\MethodNotAllowedHttpException('Используйте POST.');
        $body = Yii::$app->request->bodyParams;
        if (!is_array($body)) throw new GameError('INVALID_COMMAND', 'Некорректные настройки.', 422);
        return $this->notificationService()->configure((int)Yii::$app->user->id, $body);
    }
}
