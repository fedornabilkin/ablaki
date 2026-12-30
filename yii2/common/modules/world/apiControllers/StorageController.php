<?php
namespace common\modules\world\apiControllers;

use common\modules\world\modules\craft\models\domain\WorldStorage;
use common\modules\world\support\GameError;
use Yii;

class StorageController extends LegacyController
{
    public function actionPlacementOptions($id): array
    {
        if (!Yii::$app->request->isGet) throw new \yii\web\MethodNotAllowedHttpException('Используйте GET.');
        $x = Yii::$app->request->get('x'); $y = Yii::$app->request->get('y'); $cell = null;
        if ($x !== null || $y !== null) {
            foreach ([$x, $y] as $value) if ((!is_string($value) && !is_int($value)) || !preg_match('/^-?[0-9]{1,7}$/D', (string)$value)) throw new GameError('INVALID_POSITION', 'Выберите одну ячейку.', 422);
            $cell = ['x' => (int)$x, 'y' => (int)$y];
        }
        return (new \common\modules\world\modules\craft\models\domain\WorldStorage(Yii::$app->db, $this->flags()))->placementOptions((int)Yii::$app->user->id, $this->id($id), $cell);
    }
    public function actionStorages(): array
    {
        if (Yii::$app->request->get('scope') === 'reachable') {
            $include = Yii::$app->request->get('include_storage_id');
            return (new WorldStorage(Yii::$app->db, $this->flags()))->reachable(
                (int)Yii::$app->user->id, $include === null ? null : $this->id($include)
            );
        }
        $node = Yii::$app->request->get('node_id');
        return (new WorldStorage(Yii::$app->db, $this->flags()))->list((int)Yii::$app->user->id, $node === null ? null : $this->id($node));
    }
    public function actionStorage($id): array
    {
        return (new WorldStorage(Yii::$app->db, $this->flags()))->view((int)Yii::$app->user->id, $this->id($id), $this->id(Yii::$app->request->get('page', 1)));
    }
    private function storageTransfer(bool $preview): array
    {
        $body = Yii::$app->request->bodyParams;
        if (!is_array($body)) throw new GameError('INVALID_COMMAND', 'Некорректное действие.', 422);
        $fields = ['source_storage_id', 'destination_storage_id'];
        $payload = [];
        if (array_key_exists('mode', $body)) {
            if (!in_array($body['mode'], ['stack', 'all'], true)) throw new GameError('INVALID_COMMAND', 'Неизвестный способ переноса.', 422);
            $payload['mode'] = $body['mode'];
            if ($body['mode'] === 'stack') $fields[] = 'inventory_id';
            $keys = $preview ? [] : ['request_key', 'quote_id', 'expected_revisions'];
            if (array_diff(array_keys($body), $fields, ['mode'], $keys)) throw new GameError('INVALID_COMMAND', 'Лишние параметры переноса.', 422);
        } else {
            array_push($fields, 'inventory_id', 'position', 'quantity');
            $payload['instance_id'] = ($body['instance_id'] ?? null) === null ? null : $this->id($body['instance_id']);
        }
        foreach ($fields as $field) $payload[$field] = $this->id($body[$field] ?? null);
        $service = new WorldStorage(Yii::$app->db, $this->flags()); $user = (int)Yii::$app->user->id;
        if ($preview) return $service->preview($user, $payload);
        if (!is_string($body['request_key'] ?? null) || !is_string($body['quote_id'] ?? null) || !is_array($body['expected_revisions'] ?? null)) throw new GameError('INVALID_COMMAND', 'Требуется подтверждённый расчёт.', 422);
        return $service->transfer($user, $body['request_key'], $payload, $body['quote_id'], $body['expected_revisions']);
    }
    public function actionStorageTransferPreview(): array { return $this->storageTransfer(true); }
    public function actionStorageTransfer(): array { return $this->storageTransfer(false); }
    private function chestRepair(bool $preview): array
    {
        if (!Yii::$app->request->isPost) throw new \yii\web\MethodNotAllowedHttpException('Используйте POST.');
        $body = Yii::$app->request->bodyParams;
        if (!is_array($body)) throw new GameError('INVALID_COMMAND', 'Некорректное действие.', 422);
        $payload = ['storage_id' => $this->id($body['storage_id'] ?? null), 'container_inventory_id' => $this->id($body['container_inventory_id'] ?? null)];
        $service = new \common\modules\world\modules\craft\models\domain\WorldChestRepair(Yii::$app->db, $this->flags()); $user = (int)Yii::$app->user->id;
        if ($preview) return $service->preview($user, $payload);
        if (!is_string($body['request_key'] ?? null) || !is_string($body['quote_id'] ?? null) || !is_array($body['expected_revisions'] ?? null)) throw new GameError('INVALID_COMMAND', 'Требуется подтверждённый расчёт.', 422);
        return $service->repair($user, $body['request_key'], $payload, $body['quote_id'], $body['expected_revisions']);
    }
    private function toolService(): \common\modules\world\modules\craft\models\domain\ToolService
    {
        return new \common\modules\world\modules\craft\models\domain\ToolService(Yii::$app->db,$this->flags());
    }
    public function actionToolRepairs(): array
    {
        if (!Yii::$app->request->isGet) throw new \yii\web\MethodNotAllowedHttpException('Используйте GET.');
        return $this->toolService()->listing((int)Yii::$app->user->id, $this->id(Yii::$app->request->get('node_id')));
    }
    private function repairTool(bool $preview): array
    {
        if (!Yii::$app->request->isPost) throw new \yii\web\MethodNotAllowedHttpException('Используйте POST.');
        $body = Yii::$app->request->bodyParams;
        $user = (int)Yii::$app->user->id;
        $payload = ['node_id'=>$this->id($body['node_id'] ?? null),'instance_id'=>$this->id($body['instance_id'] ?? null)];
        if ($preview) return $this->toolService()->quote($user,$payload);
        if (!is_string($body['request_key'] ?? null) || !is_string($body['quote_id'] ?? null) || !is_array($body['expected_revisions'] ?? null)) throw new GameError('INVALID_COMMAND','Проверьте стоимость ремонта.',422);
        return $this->toolService()->execute($user,$payload,$body['request_key'],$body['quote_id'],$body['expected_revisions']);
    }
    public function actionToolRepairPreview(): array { return $this->repairTool(true); }
    public function actionToolRepair(): array { return $this->repairTool(false); }
    public function actionChestRepairPreview(): array { return $this->chestRepair(true); }
    public function actionChestRepair(): array { return $this->chestRepair(false); }
    public function actionRecovery(): array
    {
        if (!Yii::$app->request->isGet) throw new \yii\web\MethodNotAllowedHttpException('Используйте GET.');
        return (new \common\modules\world\modules\craft\models\domain\StorageRecovery(Yii::$app->db, $this->flags()))->listing((int)Yii::$app->user->id, $this->id(Yii::$app->request->get('page', 1)));
    }
    private function recovery(bool $preview): array
    {
        if (!Yii::$app->request->isPost) throw new \yii\web\MethodNotAllowedHttpException('Используйте POST.');
        $body = Yii::$app->request->bodyParams;
        if (!is_array($body)) throw new GameError('INVALID_COMMAND', 'Некорректное действие.', 422);
        $inventory = $this->id($body['inventory_id'] ?? null); $user = (int)Yii::$app->user->id;
        $service = new \common\modules\world\modules\craft\models\domain\StorageRecovery(Yii::$app->db, $this->flags());
        if ($preview) return $service->preview($user, $inventory);
        if (!is_string($body['request_key'] ?? null) || !is_string($body['quote_id'] ?? null) || !is_array($body['expected_revisions'] ?? null)) throw new GameError('INVALID_COMMAND', 'Требуется подтверждённый расчёт.', 422);
        return $service->recover($user, $body['request_key'], $inventory, $body['quote_id'], $body['expected_revisions']);
    }
    public function actionRecoveryPreview(): array { return $this->recovery(true); }
    public function actionRecover(): array { return $this->recovery(false); }
}
