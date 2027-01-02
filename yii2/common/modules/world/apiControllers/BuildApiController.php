<?php
namespace common\modules\world\apiControllers;

use common\modules\world\models\Build;
use common\modules\world\models\domain\BuildReceipt;
use common\modules\world\models\BuildForm;
use common\modules\world\models\BuildWork;
use common\modules\world\models\domain\WorldPresence;
use Yii;

class BuildApiController extends CoreController
{
    protected function verbs()
    {
        return ['estate'=>['GET'],'estate-action'=>['POST']]+parent::verbs();
    }
    public function actionEstate($id): array
    {
        $user=(int)Yii::$app->user->id;
        $params=Yii::$app->request->queryParams;
        $plan=new \common\modules\world\models\domain\EstatePlan(Yii::$app->db,$user,$this->id($id));
        return $plan->panel(\common\modules\world\models\domain\BuildSite::point($params),
            isset($params['home'])?$this->id($params['home']):null);
    }
    public function actionEstateAction($id): array
    {
        $params=Yii::$app->request->bodyParams;
        if (!is_string($params['token']??null) || !preg_match('/^[a-f0-9]{64}$/D',$params['token'])
            || !in_array($params['action']??null,['part','pause','resume','improve'],true))
            throw new \common\modules\world\support\GameError('ESTATE_INPUT','Обновите смету.',422);
        $input=['node_id'=>$this->id($id),'home'=>isset($params['home'])?$this->id($params['home']):null,
            'action'=>$params['action'],'token'=>$params['token'],'cell'=>\common\modules\world\models\domain\BuildSite::point($params)];
        if ($input['action']==='improve') {
            if (!is_string($params['choice']??null) || !in_array($params['choice'],
                \common\modules\world\models\domain\EstateImprovements::TYPES,true))
                throw new \common\modules\world\support\GameError('ESTATE_CHOICE','Выберите специализацию.',422);
            $input['choice']=$params['choice'];
        }
        return $this->command('world.estate.'.$input['action'],$input,static function ($op) use ($input) {
            return (new \common\modules\world\models\domain\EstatePlan(Yii::$app->db,(int)Yii::$app->user->id,$input['node_id']))->run($input,$op);
        });
    }
    public function actionActive(): array
    {
        return ['build' => (new \common\modules\world\models\domain\WorldPlayerRead(Yii::$app->db))->activeConstruction((int)Yii::$app->user->id)];
    }
    public function actionIndex(): array { return $this->listing(Build::listing((int)Yii::$app->user->id, Yii::$app->request->queryParams)); }
    public function actionView($id): array
    {
        return Build::requireOne($this->id($id))->presentation((int)Yii::$app->user->id);
    }
    public function actionCreate(): array
    {
        $form = new BuildForm(); $form->load(Yii::$app->request->bodyParams, ''); $input = $form->input();
        return $this->command('world.build.create', $input, function ($operation) use ($input) {
            $build = Build::begin((int)Yii::$app->user->id, $input, $operation);
            return BuildReceipt::project($build);
        });
    }
    public function actionSettings($id): array
    {
        $buildId = $this->id($id);
        $form = new \common\modules\world\models\BuildSettingsForm();
        $form->load(Yii::$app->request->bodyParams, ''); $input = $form->input();
        $expected = Yii::$app->request->bodyParams['expected_name'] ?? null;
        if ($expected !== null && (!is_string($expected) || mb_strlen($expected, 'UTF-8') > 120)) {
            throw new \common\modules\world\support\GameError('INVALID_EXPECTED_NAME', 'Обновите данные объекта.', 422);
        }
        $payload = ['build_id' => $buildId] + $input;
        if ($expected !== null) $payload['expected_name'] = $expected;
        return $this->command('world.build.settings', $payload, function ($operation) use ($buildId, $input, $expected) {
            return Build::requireOne($buildId)->configure((int)Yii::$app->user->id, $input['name'], $input['labor_budget'], $operation, $input['top_up'], $expected);
        });
    }
    public function actionRepair($id): array
    {
        $nodeId = $this->id($id);
        $cost = Yii::$app->request->post('materials');
        if ($cost !== null && !is_array($cost)) throw new \common\modules\world\support\GameError('INVALID_MATERIAL','Проверьте материалы.',422);
        $payload = ['node_id'=>$nodeId] + ($cost ? ['materials'=>$cost] : []);
        return $this->command('world.repair.create', $payload, function ($operation) use ($nodeId,$cost) {
            $build = Build::repair((int)Yii::$app->user->id, $nodeId, $operation,$cost);
            return BuildReceipt::project($build);
        });
    }
    private function work($id, string $action): array
    {
        $payload = ['build_id' => $this->id($id)];
        return $this->command('world.build.' . $action, $payload, function ($operation) use ($payload, $action) {
            $build = Build::requireOne($payload['build_id']); $user = (int)Yii::$app->user->id;
            if ($action === 'heartbeat' && $build->status === 'building') {
                (new WorldPresence(Yii::$app->db))->requireAt($user,$build->isRepair() ? (int)$build->node_id : (int)$build->parent_id);
            }
            if ($action === 'start') return BuildReceipt::shift($build, BuildWork::start($build, $user, $operation));
            if ($action === 'cancel') {
                $build->node->requireOwner($user); $build->assertOpen(); $build->finish($operation, true);
                return BuildReceipt::cancelled($build);
            }
            return BuildWork::heartbeat($build, $user, $operation, $action === 'stop');
        });
    }
    public function actionStart($id): array { return $this->work($id, 'start'); }
    public function actionHeartbeat($id): array { return $this->work($id, 'heartbeat'); }
    public function actionStop($id): array { return $this->work($id, 'stop'); }
    public function actionCancel($id): array { return $this->work($id, 'cancel'); }
}
