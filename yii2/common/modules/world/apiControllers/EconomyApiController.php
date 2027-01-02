<?php
namespace common\modules\world\apiControllers;

use common\modules\world\models\domain\EconomyRuntime;
use common\modules\world\models\domain\EconomyQuota;
use common\modules\world\models\domain\WorldFood;
use common\modules\world\models\domain\WorldGoals;
use common\modules\world\support\GameError;
use common\modules\world\models\domain\WorldPresence;
use common\modules\world\models\domain\ChannelReward;
use common\modules\world\models\domain\WorldPantry;
use Yii;

class EconomyApiController extends CoreController
{
    protected function verbs() { return parent::verbs() + ['history' => ['GET'], 'progression' => ['GET'], 'kitchen' => ['GET'], 'goal' => ['POST'], 'automation' => ['GET'], 'buy-elixir' => ['POST'], 'food' => ['POST'], 'fund-goal' => ['POST'], 'storage' => ['GET'], 'storage-expand-preview' => ['POST'], 'storage-expand' => ['POST']]; }
    public function actionAutomation(): array
    {
        return (new \common\modules\world\models\domain\CharacterAutomation(Yii::$app->db))->view((int)Yii::$app->user->id);
    }

    public function actionBuyElixir(): array
    {
        $node = $this->id(Yii::$app->request->post('node_id'));
        $price = Yii::$app->request->post('unit_price');
        if (!is_string($price)) throw new GameError('INVALID_PRICE', 'Выберите предложение бота.', 422);
        return $this->command('world.automation.purchase', ['node_id' => $node, 'unit_price' => $price],
            static function ($op) use ($node,$price) {
                $user = (int)Yii::$app->user->id;
                (new WorldPresence(Yii::$app->db))->requireAt($user,$node);
                return \common\modules\world\models\domain\AutomationElixir::buy(Yii::$app->db,$user,$node,$price,$op);
            });
    }

    public function actionKitchen($id): array
    {
        $db=Yii::$app->db;
        $node=$this->id($id);
        $user=(int)Yii::$app->user->id;
        $menu=WorldFood::kitchen($db,$user,$node);
        if (isset($menu['servings']) && ($aid=\common\modules\world\models\domain\DistrictAid::open($db,$user,$node,false))) {
            $menu['aid']=(new \common\modules\world\models\domain\AidService($aid))
                ->panel($menu['offer']['unit_price']??null,Yii::$app->user->can('world-manage'));
        }
        return $menu;
    }
    public function actionProgression(): array
    {
        return (new \common\modules\world\models\domain\WorldPlayerRead(Yii::$app->db))->progression((int)Yii::$app->user->id);
    }

    private function storageService(): \common\modules\world\models\domain\EconomyStorage { return new \common\modules\world\models\domain\EconomyStorage(Yii::$app->db, $this->flags()); }
    public function actionStorage($id): array { return $this->storageService()->state((int)Yii::$app->user->id, $this->id($id)); }
    public function actionStorageExpandPreview($id): array { return $this->storageService()->preview((int)Yii::$app->user->id, $this->id($id), $this->code()); }
    public function actionStorageExpand($id): array {
        $body = Yii::$app->request->bodyParams;
        if (!is_array($body) || !is_string($body['request_key'] ?? null) || !is_string($body['quote_id'] ?? null) || !is_array($body['expected_revisions'] ?? null)) throw new GameError('INVALID_COMMAND', 'Сначала подтвердите предварительный расчёт.', 422);
        return $this->storageService()->execute((int)Yii::$app->user->id, $this->id($id), $this->code(), $body['request_key'], $body['quote_id'], $body['expected_revisions']);
    }
    public function actionHistory(): array
    {
        $source = Yii::$app->request->get('source', 'commands');
        if (!is_string($source)) throw new GameError('INVALID_ECONOMY_FILTER', 'Выберите раздел истории.', 422);
        $user = (int)Yii::$app->user->id; $requested = Yii::$app->request->get('user_id');
        if ($requested !== null) {
            if (!Yii::$app->user->can('world-manage') && !Yii::$app->user->can('p-admin')) throw new GameError('FORBIDDEN', 'Чужая история доступна только администратору.', 403);
            $user = $this->id($requested);
        }
        return (new \common\modules\world\models\domain\EconomyHistory(Yii::$app->db))->listing($user, $source, $this->id(Yii::$app->request->get('page', 1)), $this->orderSearch());
    }
    public function actionIndex(): array
    {
        $include = Yii::$app->request->get('include');
        if ($include !== null && $include !== 'character') throw new GameError('INVALID_INCLUDE', 'Недопустимый раздел ответа.', 422);
        $user = (int)Yii::$app->user->id; $db = Yii::$app->db;
        $revision = EconomyRuntime::current($db);
        $goals = (new WorldGoals($db))->state($user);
        $world = (new \yii\db\Query())->select(['n.id', 'n.created_at'])->from(['r' => 'world_registry'])
            ->innerJoin(['n' => 'world_node'], 'n.id=r.active_world_id')->where(['r.id' => 1])->one($db);
        $state = ['enabled' => $revision !== null, 'profile_version' => $revision ? $revision['version'] : null,
            'world_instance' => $world ? $world['id'] . ':' . $world['created_at'] : null,
            'can_fund_goals' => Yii::$app->user->can('world-manage'),
            'personal_credit_cr' => \common\modules\world\modules\economy\value\Money::parse((string)((new \yii\db\Query())->select('credit')->from('persone')->where(['user_id' => $user])->scalar($db) ?: '0'))->decimal(),
            'starter_funding' => (new \common\modules\world\models\domain\StarterFunding($db))->forUser($user),
            'starter_funding_mode' => $revision['profile']['starter']['funding'] ?? 'personal_transfer',
            'second_milestone_day' => $revision['profile']['closed_test']['verified_second_milestone_day'] ?? null,
            'admission' => EconomyRuntime::admission($db, $user, Yii::$app->user->can('world-manage')),
            'health' => WorldFood::state($db, $user), 'goals' => $goals['goals'], 'checklist_steps' => $goals['checklist_steps'],
            'telegram_reward' => (new \common\modules\world\models\domain\TelegramReward($db))->state($user),
            'development' => $revision ? (new \common\modules\world\models\domain\WorldDevelopment($db))->state($user) : null,
            'quotas' => array_map(static function ($kind) use ($db, $user) { return EconomyQuota::state($db, $user, $kind); }, ['crafting_hourly', 'extraction_daily', 'sales_daily']),
            'feedback_path' => '/forum', 'server_time' => time()];
        if ($include === 'character') {
            return ['contract_version' => 1, 'economy' => $state,
                'character' => (new \common\modules\world\models\domain\WorldPlayerRead($db))->overview($user)];
        }
        return $state;
    }
    private function code(): string
    {
        $code = Yii::$app->request->post('code');
        if (!is_string($code) || !preg_match('/^[a-z][a-z0-9-]{0,79}$/D', $code)) throw new GameError('INVALID_CODE', 'Выберите действие из каталога.', 422);
        return $code;
    }
    public function actionFood(): array
    {
        $code = $this->code();
        if ($code === WorldPantry::CODE) {
            $node=$this->id(Yii::$app->request->post('kitchen_node_id'));
            $payload=WorldPantry::input(Yii::$app->request->bodyParams,$node);
            return $this->command('world.pantry.action',$payload,static fn($op)=>
                (new WorldPantry(Yii::$app->db,(int)Yii::$app->user->id,$node))->run($payload,$op));
        }
        $revision = Yii::$app->request->post('health_revision');
        if (!is_int($revision) || $revision < 0) throw new GameError('INVALID_HEALTH_REVISION', 'Обновите состояние здоровья.', 422);
        $node = Yii::$app->request->post('kitchen_node_id'); $node = $node === null ? null : $this->id($node);
        $payload = ['code' => $code, 'health_revision' => $revision]; if ($node !== null) $payload['kitchen_node_id'] = $node;
        $purchase = null;
        if (array_key_exists('purchase', Yii::$app->request->bodyParams)) {
            $input = Yii::$app->request->post('purchase');
            if (!$node || !is_array($input) || !is_int($input['starts_at'] ?? null) || !is_string($input['unit_price'] ?? null)
                || !preg_match('/^(0|[1-9][0-9]{0,14})\.[0-9]{4}$/D', $input['unit_price'])) {
                throw new GameError('INVALID_MEAL_OFFER', 'Выберите порцию из меню столовой.', 422);
            }
            $purchase = ['starts_at' => $input['starts_at'], 'unit_price' => $input['unit_price']];
            if ($code==='district-meal') {
                if (!is_string($input['share']??null) || !preg_match('/^(0|[1-9][0-9]{0,14})\.[0-9]{4}$/D',$input['share'])
                    || $input['share']==='0.0000') throw new GameError('INVALID_MEAL_OFFER','Обновите условия доплаты.',422);
                $purchase['share']=$input['share'];
            }
            $payload['purchase'] = $purchase;
        }
        // An older server must reject an aided sale instead of ignoring the
        // quoted contribution and charging full price after a wallet refresh.
        if ($code==='district-meal') {
            if (!$purchase) throw new GameError('INVALID_MEAL_OFFER','Выберите порцию в меню.',422);
            $code=\common\modules\world\models\domain\NpcCanteen::DISH;
        }
        return $this->command('world.food.consume', $payload, static function ($operation) use ($code, $revision, $node, $purchase) {
            if ($node) (new WorldPresence(Yii::$app->db))->requireAt((int)Yii::$app->user->id,$node);
            return WorldFood::consume(Yii::$app->db, (int)Yii::$app->user->id, $code, $revision, $operation, $node, $purchase);
        });
    }
    public function actionGoal(): array
    {
        $code = $this->code();
        if ($code === ChannelReward::CODE) {
            $body = Yii::$app->request->bodyParams;
            if (array_diff(array_keys($body), ['code','version','revision','proof','request_key'])) {
                throw new GameError('CHANNEL_INVALID','Неверные параметры кампании.',422);
            }
            unset($body['request_key']);
            $handler = (new ChannelReward(Yii::$app->db))->prepare((int)Yii::$app->user->id, $body);
            return $this->command('world.goal.claim', $body, $handler);
        }
        return $this->command('world.goal.claim', ['code' => $code], static function ($operation) use ($code) {
            return (new WorldGoals(Yii::$app->db))->claim((int)Yii::$app->user->id, $code, $operation);
        });
    }
    public function actionFundGoal(): array
    {
        if (!Yii::$app->user->can('world-manage')) throw new GameError('FORBIDDEN', 'Требуются права управления миром.', 403);
        $code = $this->code(); $node = $this->id(Yii::$app->request->post('settlement_id')); $count = Yii::$app->request->post('participants');
        if (!is_int($count) || $count < 1 || $count > 1000) throw new GameError('INVALID_PARTICIPANTS', 'Укажите число участников от 1 до 1000.', 422);
        return $this->command('world.goal.fund', ['code' => $code, 'settlement_id' => $node, 'participants' => $count], static function ($operation) use ($node, $count, $code) {
            return (new WorldGoals(Yii::$app->db))->fund($node, $code, $count, (int)Yii::$app->user->id, $operation);
        });
    }
}
