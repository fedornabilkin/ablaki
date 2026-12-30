<?php
namespace common\modules\world\apiControllers;

use common\modules\world\models\Node;
use common\modules\world\models\NodeSearch;
use common\modules\world\models\NodeTemplate;
use Yii;

class ObjectApiController extends CoreController
{
    protected function verbs() { return parent::verbs() + ['rename' => ['POST']]; }

    public function actionRename($id): array
    {
        $input = Yii::$app->request->bodyParams;
        $expected = $input['expected_name'] ?? null;
        if (!is_string($expected) || mb_strlen($expected, 'UTF-8') > 120) {
            throw new \common\modules\world\support\GameError('INVALID_EXPECTED_NAME', 'Обновите данные объекта.', 422);
        }
        $user = (int)Yii::$app->user->id;
        $nodeId = $this->id($id);
        $name = \common\modules\world\domain\WorldName::normalize($input['name'] ?? null);
        return $this->command('world.object.rename', ['node_id' => $nodeId, 'name' => $name, 'expected_name' => $expected],
            fn($operation) => Node::readable($nodeId, $user)->renameFor($user, $name, $expected, $operation));
    }

    public function actionIndex(): array
    {
        $params = Yii::$app->request->queryParams;
        $user = (int)Yii::$app->user->id;
        $page = $this->listing((new NodeSearch())->search($params, $user));
        // Only the owner's property cards need templates. Resolve this visible page as a single batch.
        if (($params['descriptions'] ?? null) !== '1' || !in_array($params['owner_user_id'] ?? null, [$user, (string)$user], true)) return $page;
        $ids = array_column($page['items'], 'template_id');
        if (!$ids) return $page;
        $templates = NodeTemplate::find()->select(['id', 'code', 'defaults_json'])->where(['id' => $ids])->indexBy('id')->all();
        foreach ($page['items'] as &$row) {
            $template = $templates[$row['template_id'] ?? 0] ?? null;
            if ($template && (int)($row['owner_user_id'] ?? 0) === $user) {
                $row['description'] = $template->catalogDescription($template->defaults());
            }
        }
        unset($row);
        return $page;
    }
    public function actionView($id): array { return Node::readable($this->id($id), (int)Yii::$app->user->id)->toArray(); }
}
