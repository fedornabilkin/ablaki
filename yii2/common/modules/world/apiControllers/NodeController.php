<?php
namespace common\modules\world\apiControllers;

use common\modules\world\models\domain\WorldChanges;

use common\modules\world\models\domain\WorldQuery;
use common\modules\world\models\domain\WorldTree;
use common\modules\world\support\CommandBus;
use common\modules\world\support\GameError;
use Yii;

class NodeController extends LegacyController
{
    public function authExceptAction(): array { return [...parent::authExceptAction(), 'square']; }

    public function actionSquare($id = null): array
    {
        return \common\modules\world\models\domain\CitySquare::publicLocation(Yii::$app->db, $id === null ? null : $this->id($id));
    }

    public function actionCasino(): array
    {
        $this->flags()->requireFlag('world_read');
        $node = (new \common\modules\world\models\domain\Casino(Yii::$app->db))->building();
        return ['node_id' => (int)$node['id']];
    }

    public function actionGround($id = null): array
    {
        $this->flags()->requireFlags(['world_read', 'storage_v2']);
        Yii::$app->response->headers->set('Cache-Control', 'private, no-store');
        if ($id === null) {
            $db = Yii::$app->db;
            return (new \common\modules\world\modules\economy\models\domain\FinanceReadSnapshot($db))->run(
                fn() => (new \common\modules\world\models\domain\WorldGround($db))->here((int)Yii::$app->user->id));
        }
        $after = Yii::$app->request->get('after');
        return (new \common\modules\world\models\domain\WorldGround(Yii::$app->db))->state(
            (int)Yii::$app->user->id, $this->id($id), $after === null ? 0 : $this->id($after));
    }

    public function actionGroundDrop($id): array { return $this->groundCommand($id, true); }
    public function actionGroundPick($id): array { return $this->groundCommand($id, false); }

    private function groundCommand($id, bool $drop): array
    {
        if (!Yii::$app->request->isPost) throw new \yii\web\MethodNotAllowedHttpException('Используйте POST.');
        $this->flags()->requireFlag('storage_v2');
        $node = $this->id($id);
        $user = (int)Yii::$app->user->id;
        $input = Yii::$app->request->bodyParams;
        $key = Yii::$app->request->headers->get('Idempotency-Key', $input['request_key'] ?? null);
        if (!is_array($input) || !is_string($key)) throw new GameError('INVALID_COMMAND', 'Требуется ключ команды.', 422);
        foreach (['inventory_id', 'revision', 'quantity'] as $field)
            if (!is_int($input[$field] ?? null) || $input[$field] < 1) throw new GameError('INVALID_COMMAND', 'Выберите предмет и количество.', 422);
        $payload = ['node_id' => $node] + array_intersect_key($input, array_flip(['inventory_id', 'revision', 'quantity']));
        $location = null;
        if ($drop && array_key_exists('location', $input)) {
            $location = $input['location'];
            $position = $location['position'] ?? null;
            if (!is_int($location['presence_revision'] ?? null) || !is_int($position['world_id'] ?? null)
                || !is_int($position['x_mm'] ?? null) || !is_int($position['y_mm'] ?? null)) {
                throw new GameError('INVALID_LOCATION', 'Сначала уточните место выброса.', 422);
            }
            $payload['location'] = $location = ['presence_revision'=>$location['presence_revision'],
                'position'=>array_intersect_key($position, array_flip(['world_id','x_mm','y_mm']))];
        }
        return \common\modules\world\models\Command::run($user, $key, $drop ? 'world.ground.drop' : 'world.ground.pick', $payload,
            fn($operation) => (new \common\modules\world\models\domain\WorldGround(Yii::$app->db, $operation))->interact(
                $user, $node, $input['inventory_id'], $input['revision'], $input['quantity'], $drop, $location));
    }

    private function walkCell(int $node, mixed $value): array
    {
        if (!is_array($value) || count($value)!==2 || !is_int($value['x'] ?? null) || !is_int($value['y'] ?? null)
            || abs($value['x'])>1000000 || abs($value['y'])>1000000) {
            throw new GameError('INVALID_COMMAND','Выберите клетку на карте.',422);
        }
        return ['yard'=>$node,'x'=>$value['x'],'y'=>$value['y']];
    }

    public function actionPresence($id): array
    {
        $this->flags()->requireFlag('world_read');
        $node = $this->id($id); $user = (int)Yii::$app->user->id;
        $service = new \common\modules\world\models\domain\WorldPresence(Yii::$app->db);
        if (Yii::$app->request->isGet) {
            if (Yii::$app->request->get('view') === 'users') {
                return $service->users($user, $node, $this->id(Yii::$app->request->get('page', 1)), $this->orderSearch());
            }
            $cell=null;
            if (Yii::$app->request->get('view')==='cell') {
                $cell=$this->walkCell($node,[
                    'x'=>filter_var(Yii::$app->request->get('x'),FILTER_VALIDATE_INT),
                    'y'=>filter_var(Yii::$app->request->get('y'),FILTER_VALIDATE_INT),
                ]);
            }
            return $service->state($user, $node, $cell);
        }
        if (!Yii::$app->request->isPost) throw new \yii\web\MethodNotAllowedHttpException('Используйте GET или POST.');
        $input = Yii::$app->request->bodyParams;
        $cell=null;
        if (is_array($input) && array_key_exists('cell',$input)) {
            // No heartbeat in a cell command. Pre-cell servers reject this body rather than visiting its building.
            if (array_key_exists('heartbeat',$input)) throw new GameError('INVALID_COMMAND','Выберите одно действие.',422);
            $cell=$this->walkCell($node,$input['cell']);
            $input['heartbeat']=false;
        }
        if (!is_array($input) || !is_int($input['revision'] ?? null) || $input['revision'] < 0
            || !is_bool($input['heartbeat'] ?? null) || !is_string($input['request_key'] ?? null))
            throw new GameError('INVALID_COMMAND', 'Обновите данные местоположения.', 422);
        // Presence is always self-scoped. Do not silently move the caller if a
        // stale or forged command explicitly asks to control a different actor.
        foreach (['user_id','actor_id','owner_user_id','character_id'] as $field) {
            if (array_key_exists($field,$input)) throw new GameError('INVALID_COMMAND','Перемещать можно только своего персонажа.',422);
        }
        $payload = ['node_id' => $node, 'revision' => $input['revision'], 'heartbeat' => $input['heartbeat']];
        if ($cell) $payload['cell']=$cell;
        $result = \common\modules\world\models\Command::run($user, $input['request_key'], 'world.presence.visit', $payload,
            fn(string $operation) => $service->visit($user, $node, $input['revision'], $input['heartbeat'], operation: $operation, cell:$cell));
        $result['current'] = $service->withNames($user,$result['current']);
        return $result;
    }
    public function actionIndex(): array { return $this->screen(null); }

    private function campsiteActions(array $node): ?array
    {
        if ($node['type'] !== 'PLOT' || (((array)$node['details'])['plot_kind'] ?? null) !== 'campsite' || !$node['permissions']['storage']) return null;
        $user = (int)Yii::$app->user->id;
        if (!\common\modules\world\models\Membership::ownsSite($user, (int)$node['root_id'], (int)$node['id'])) return null;
        return (new \common\modules\world\models\domain\WorldCampsite(Yii::$app->db, $this->flags()))->actions($user, (int)$node['id']);
    }
    public function actionNode($id): array
    {
        $node = $this->reader()->node($this->id($id)); $actions = $this->campsiteActions($node);
        if ($actions) $node['actions'] = $actions['items'];
        return $node;
    }
    public function actionChildren($id): array { return $this->reader()->children($this->id($id), Yii::$app->request->queryParams); }
    public function actionNavigation($id): array { return $this->screen($this->id($id)); }

    private function screen(?int $id): array
    {
        return (new \common\modules\world\modules\economy\models\domain\FinanceReadSnapshot(Yii::$app->db))->run(function () use ($id): array {
            $capabilities = $this->flags()->capabilities();
            $screen = ['contract_version' => 1, 'tree_version' => 2, 'server_time' => time(),
                'capabilities' => $capabilities, 'focus_id' => null, 'world' => null];
            if (!$capabilities['world_read']) return $screen;
            if ($id === null) {
                $world = \common\modules\world\models\Registry::worldId();
                if (!$world) return $screen;
                $id = \common\modules\world\models\domain\WorldHome::node(Yii::$app->db, (int)Yii::$app->user->id, (int)$world) ?? (int)$world;
            }
            $screen['focus_id'] = $id;
            $visual = Yii::$app->request->get('view') === 'atlas' && Yii::$app->request->get('visual') === '1';
            try {
                $screen['world'] = (new WorldQuery(Yii::$app->db, $this->policy()))->snapshot($id, Yii::$app->request->get('view') === 'path');
            } catch (GameError $error) {
                if (!$visual || $error->reason !== 'NODE_NOT_FOUND') throw $error;
                // An authenticated visitor may inspect only the same visual projection as a guest.
                return ['visual_map'=>(new \common\modules\world\models\domain\PublicAtlas(Yii::$app->db))->page($id)];
            }
            if (Yii::$app->request->get('view') === 'atlas') {
                $policy = $this->policy();
                if ($visual && !$policy->isAdmin() && isset($screen['world']['id'])) {
                    $extras = (new \common\modules\world\models\domain\PublicAtlas(Yii::$app->db))
                        ->visualChildren((int)$screen['world']['id'], $id, $policy->userId());
                    if ($extras) $screen['visual_items'] = $extras;
                }
                $screen['camps'] = \common\modules\world\models\domain\WorldGeography::camps(
                    Yii::$app->db, $this->policy(), (int)$screen['world']['id']
                );
            }
            return $screen;
        });
    }

    private function mapCellCommand($id, string $action, bool $preview): array
    {
        if (!Yii::$app->request->isPost) throw new \yii\web\MethodNotAllowedHttpException('Используйте POST.');
        $body = Yii::$app->request->bodyParams;
        if (!is_array($body)) throw new GameError('INVALID_COMMAND', 'Укажите ячейку карты.', 422);
        $service = new \common\modules\world\models\domain\WorldMapCells(Yii::$app->db, $this->flags(), $this->policy());
        $input = $service->input($this->id($id), $body); $user = (int)Yii::$app->user->id;
        if ($preview) return $service->preview($user, $input, $action);
        if (!is_string($body['request_key'] ?? null) || !is_string($body['quote_id'] ?? null) || !is_array($body['expected_revisions'] ?? null))
            throw new GameError('INVALID_COMMAND', 'Требуется подтверждённый расчёт.', 422);
        return $service->execute($user, $body['request_key'], $input, $body['quote_id'], $body['expected_revisions'], $action);
    }
    public function actionMapExplorePreview($id): array { return $this->mapCellCommand($id, 'explore', true); }
    public function actionMapExplore($id): array { return $this->mapCellCommand($id, 'explore', false); }
    public function actionMapBuyPreview($id): array { return $this->mapCellCommand($id, 'buy', true); }
    public function actionMapBuy($id): array { return $this->mapCellCommand($id, 'buy', false); }
    public function actionStatistics($id): array { return ['items' => $this->reader()->statistics($this->id($id))]; }
    public function actionActions($id): array
    {
        $node = $this->reader()->node($this->id($id));
        return $this->campsiteActions($node) ?: ['items' => $node['actions']];
    }
    public function actionCampsite($id): array
    {
        return (new \common\modules\world\models\domain\WorldCampsite(Yii::$app->db, $this->flags()))->state((int)Yii::$app->user->id, $this->id($id));
    }
    private function management($id, bool $move, bool $preview): array
    {
        if ($preview) $this->flags()->requireFlag('world_read');
        $policy = $this->policy(); $policy->requireAdmin();
        $body = Yii::$app->request->bodyParams;
        if (!is_array($body) || !is_string($body['reason'] ?? null) || trim($body['reason']) === '' || mb_strlen($body['reason'], 'UTF-8') > 255) throw new GameError('REASON_REQUIRED', 'Укажите причину изменения.', 422);
        $payload = ['node_id' => $this->id($id), 'reason' => trim($body['reason'])];
        if ($move) $payload['parent_id'] = $this->id($body['parent_id'] ?? null);
        $type = $move ? 'world.node.move' : 'world.node.archive';
        $bus = new CommandBus(Yii::$app->db, $this->flags()); $tree = new WorldTree(Yii::$app->db);
        if ($preview) return $bus->preview((int)Yii::$app->user->id, $type, $payload, function (array $input) use ($tree, $move) {
            $node = $tree->get($input['node_id']); $revisions = ['node:' . $node['id'] => (int)$node['revision']];
            if ($move) { $prepared = $tree->previewMove($input['node_id'], $input['parent_id']); $parent = $prepared['parent']; $revisions['node:' . $parent['id']] = (int)$parent['revision']; }
            else $tree->previewArchive($input['node_id']);
            return ['revisions' => $revisions, 'terms' => ['node_id' => (int)$node['id'], 'action' => $move ? 'move' : 'archive']];
        });
        if (!is_string($body['request_key'] ?? null) || !is_string($body['quote_id'] ?? null) || !is_array($body['expected_revisions'] ?? null)) throw new GameError('INVALID_COMMAND', 'Требуется подтверждённый расчёт.', 422);
        return $bus->execute((int)Yii::$app->user->id, $body['request_key'], $type, $payload, $body['quote_id'], $body['expected_revisions'], function (array $input, array $terms, string $operation) use ($tree, $move, $bus, $type) {
            $before = $move ? $tree->get($input['node_id']) : $tree->previewArchive($input['node_id']);
            $reader = new WorldQuery(Yii::$app->db, $this->policy());
            // Archive removes the card from all reads, including administrative reads.
            if (!$move) $card = $reader->node($input['node_id']);
            $after = $move ? $tree->move($input['node_id'], $input['parent_id']) : $tree->archive($input['node_id']);
            $tree->audit((int)Yii::$app->user->id, $type, $input['reason'], $before, $after, $operation);
            $bus->emit($operation, (int)Yii::$app->user->id, $type, ['node_id' => (int)$after['id'], 'revision' => (int)$after['revision']]);
            $changes = WorldChanges::affected(array_filter([(int)$after['id'], (int)$before['parent_id'], (int)$after['parent_id']]));
            if ($move) return ['node' => $reader->node((int)$after['id'])] + $changes;
            return ['node' => WorldChanges::archivedCard($card, $after), 'return_node_id' => (int)$before['parent_id']] + $changes;
        });
    }
    public function actionMovePreview($id): array { return $this->management($id, true, true); }
    public function actionMove($id): array { return $this->management($id, true, false); }
    public function actionArchivePreview($id): array { return $this->management($id, false, true); }
    public function actionArchive($id): array { return $this->management($id, false, false); }
}
