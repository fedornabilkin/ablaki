<?php
namespace common\modules\world\apiControllers;

use common\modules\world\models\Node;
use common\modules\world\models\NodeSearch;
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

    public function actionIndex(): array { return $this->listing((new NodeSearch())->search(Yii::$app->request->queryParams, (int)Yii::$app->user->id)); }
    public function actionView($id): array { return Node::readable($this->id($id), (int)Yii::$app->user->id)->toArray(); }
}
