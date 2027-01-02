<?php
namespace common\modules\world\models;

use common\modules\world\domain\{ConstructionTime, WorldName};
use common\modules\world\modules\economy\models\domain\BudgetSpending;
use common\modules\world\modules\economy\models\domain\BudgetFunding;
use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\helpers\Json;

class Build extends Record
{
    public static function tableName() { return 'world_build'; }
    public function getNode() { return $this->hasOne(Node::class, ['id' => 'node_id']); }
    public function getWork() { return $this->hasMany(BuildWork::class, ['build_id' => 'id']); }
    public function presentation(int $user): array
    {
        Node::readable((int)$this->node_id, $user);
        return ['build' => $this->toArray(), 'work' => $this->getWork()->asArray()->all()];
    }
    public static function begin(int $user, array $input, string $operation, bool $onboarding = false, bool $byParts = false): self
    {
        self::requireTransaction();
        $name = WorldName::normalize($input['name'] ?? '');
        $parent = Node::readable($input['parent_id'], $user);
        if (!$onboarding) $parent->requireOwner($user);
        $template = NodeTemplate::requireOne($input['template_id']);
        $publicStarter = $onboarding && $template->code === 'starter-site' && (int)$parent->hierarchy_level === 3 && $parent->node_type === 'SETTLEMENT'
            && $parent->visibility === 'public' && $parent->status === 'active' && (int)$parent->root_id === Registry::worldId();
        if ($onboarding && !$publicStarter) $parent->requireOwner($user);
        if (!$template->player_buildable || !$template->enabled || !$template->permits($parent)) throw new GameError('INVALID_TEMPLATE', 'Этот объект здесь строить нельзя.', 422);
        $economyTerms = domain\EconomyConstruction::check($template, $user, $input, $onboarding);
        $cell = isset($input['x'], $input['y']) ? ['x' => $input['x'], 'y' => $input['y']]
            : ($onboarding ? null : (new \common\modules\world\models\domain\WorldTree(self::getDb()))->nextPosition((int)$parent->id));
        domain\BuildSite::check($parent, $cell, $publicStarter);
        if (isset($input['placement']) && (!$economyTerms || $onboarding || !isset($input['x'],$input['y']))) {
            throw new GameError('INVALID_PLACEMENT','Уточните участок и условия строительства на карте.',422);
        }
        $turn = isset($input['placement']) ? domain\CampPlacement::confirm($parent, $template, $cell, $input['placement']) : null;
        $budget = Money::parse($input['labor_budget']);
        $minimumEnabled = (domain\EconomyRuntime::current(self::getDb())['profile']['construction']['minimum_budgets'] ?? false) === true;
        $minimum = $minimumEnabled && !$onboarding ? Money::parse($template->minimumLaborBudget((int)$parent->hierarchy_level + 1)) : Money::parse('0');
        if (!$budget->isZero() && $budget->compare($minimum) < 0) throw new GameError('MINIMUM_BUILD_BUDGET', 'Для найма нужен бюджет от ' . $minimum->display() . '; для самостоятельной стройки укажите 0.', 422, ['minimum_labor_budget' => $minimum->decimal()]);
        if ($budget->isNegative()) throw new GameError('INVALID_BUDGET', 'Бюджет не может быть отрицательным.', 422);
        $hold = null;
        BuildRequirements::check($user, (int)$parent->id, $template);
        $materials = $template->materials();
        if ($byParts) {
            if (!$economyTerms || $template->code !== 'house' || !$budget->isZero() || $onboarding)
                throw new \LogicException('Invalid phased house.');
            $first = domain\EstateCost::split($economyTerms['price_cr'], $materials,
                ['fee'=>'0','goods'=>[],'verified'=>false], [])['parts'][0];
            $economyTerms['price_cr'] = $first['fee'];
            $materials = $first['goods'];
        }
        BuildMaterials::consume($user, $materials, $operation, (int)$parent->id);
        if ($economyTerms) domain\EconomyPayments::charge(self::getDb(), $user, (int)$parent->id, Money::parse($economyTerms['price_cr']), (bool)($input['top_up'] ?? false), $operation, 'Постройка: ' . $template->name);
        $node = NodeFactory::create($template, $parent, $user, $name, 'build-' . $operation, $cell, 'constructing');
        $settings = json_decode($node->settings_json ?: '{}', true) ?: [];
        if ($turn !== null) $settings[domain\CampPlacement::KEY] = $turn;
        $settings['accepted_build_minimum_cr'] = $minimum->decimal(); $settings['builder_limit_enabled'] = $minimumEnabled;
        $settings['accepted_build_price_cr'] = $economyTerms['price_cr'] ?? '0.0000';
        $node->settings_json = Json::encode((object)$settings);
        if (!$node->save(false)) throw new \RuntimeException('Construction terms write failed.');
        $accounts = (new EconomyHierarchy(self::getDb()))->provision((int)$node->id, $operation);
        if (!$budget->isZero()) {
            $source = $parent->owner_user_id == $user ? $parent : $node;
            $accounts = (new EconomyHierarchy(self::getDb()))->provision((int)$source->id, $operation);
            self::fund($user, $source, (int)$accounts['budget']['id'], $budget, (bool)($input['top_up'] ?? false), $operation);
            $hold = (new BudgetSpending(self::getDb()))->reserve((int)$accounts['budget']['id'], $budget, 'Строительство: ' . $template->name, $operation);
        }
        $boosted = $template->code === 'starter-site' && domain\BuilderElixir::consume(self::getDb(), $user, $operation);
        $seconds = ConstructionTime::seconds((int)$node->max_condition, $boosted);
        $build = new self(); $build->setAttributes(['node_id' => $node->id, 'parent_id' => $parent->id, 'owner_user_id' => $user,
            'required_seconds' => WorldTime::realSeconds($seconds, WorldTime::rate((int)$parent->root_id)), 'worked_seconds' => 0, 'labor_budget' => $budget->decimal(), 'commitment_id' => $hold,
            'materials_json' => Json::encode((object)$materials), 'status' => 'building', 'revision' => 1, 'created_at' => time()], false);
        if ($build->hasAttribute('active_node_id')) $build->active_node_id = $node->id;
        if (!$build->save(false)) throw new \RuntimeException('Build write failed.');
        if ($byParts) {
            $build->job_kind='house_parts';
            if (!$build->save(false,['job_kind'])) throw new \RuntimeException('Paid project failed.');
        }
        $build->publishActivity($operation, 'world.construction.started');
        $build->announceHiringIfOpen($operation);
        return $build;
    }
    public function isRepair(): bool { return $this->getAttribute('job_kind') === 'repair'; }
    public function minimumLaborBudget(): string { return (string)((json_decode($this->node->settings_json ?: '{}', true) ?: [])['accepted_build_minimum_cr'] ?? '0.0000'); }
    public function builderLimit(): ?int
    {
        $settings = json_decode($this->node->settings_json ?: '{}', true) ?: [];
        return ($settings['builder_limit_enabled'] ?? false) ? intdiv((int)explode('.', (string)$this->labor_budget)[0], 2) : null;
    }
    public static function repair(int $user, int $nodeId, string $operation, ?array $accepted = null, bool $automatic = false): self
    {
        self::requireTransaction();
        if (!self::getDb()->schema->getTableSchema('world_build')->getColumn('job_kind')) throw new GameError('SCHEMA_NOT_READY', 'Ремонт пока не установлен.', 503);
        $node = Node::readable($nodeId, $user); $node->requireOwner($user);
        if ($node->status !== 'active') throw new GameError('REPAIR_UNAVAILABLE', 'Ремонт доступен только завершённому объекту.', 422);
        if (self::find()->where(['active_node_id'=>$nodeId])->exists()) throw new GameError('REPAIR_ALREADY_STARTED', 'Ремонт уже запущен.', 409);
        if ((new \yii\db\Query())->from(['n'=>'world_node'])->innerJoin(['c'=>'world_node_closure'], 'c.ancestor_id=n.id')->where(['c.descendant_id'=>$nodeId])->andWhere(['<>','n.status','active'])->exists()) throw new GameError('REPAIR_UNAVAILABLE', 'Родительский объект недоступен.', 409);
        $instance = BuildStrength::shelterInstance($nodeId);
        if ($instance) {
            (new \common\modules\world\modules\craft\models\domain\ProductionReservations(self::getDb()))->assertEquipment([$instance]);
            $unit = (new \common\modules\world\modules\craft\models\domain\EquipmentExposure(self::getDb()))->settle($instance);
            $node->condition = (int)$unit['durability']; $node->max_condition = (int)$unit['max_durability'];
            if (!$node->save(false)) throw new \RuntimeException('Shelter condition write failed.');
        }
        $missing = (int)$node->max_condition - (int)$node->condition;
        if ($missing <= 0) throw new GameError('REPAIR_NOT_NEEDED', 'Объект полностью исправен.', 422);
        $cost = domain\ObjectCare::supply($node,$user,$operation,$accepted,$automatic);
        $build = new self(); $build->setAttributes(['node_id'=>$nodeId,'active_node_id'=>$nodeId,'parent_id'=>$node->parent_id ?: $nodeId,'owner_user_id'=>$user,
            'job_kind'=>'repair','initial_condition'=>(int)$node->condition,'required_seconds'=>WorldTime::realSeconds(ConstructionTime::seconds($missing), WorldTime::rate((int)$node->root_id)),
            'worked_seconds'=>0,'labor_budget'=>'0.0000','materials_json'=>Json::encode((object)$cost),'status'=>'building','revision'=>1,'created_at'=>time()], false);
        if (!$build->save(false)) throw new \RuntimeException('Repair write failed.');
        $build->publishActivity($operation, 'world.repair.started');
        return $build;
    }
    public function assertOpen(): void
    {
        if ($this->status !== 'building') throw new GameError('BUILD_CLOSED', 'Стройка уже завершена или отменена.', 409);
        if ($this->isRepair()) {
            if (Node::requireOne($this->node_id)->status !== 'active') throw new GameError('REPAIR_UNAVAILABLE', 'Объект недоступен для ремонта.', 409);
            return;
        }
        $parent = Node::requireOne($this->parent_id);
        if ($parent->status !== 'active' || (int)$this->node->parent_id !== (int)$parent->id) throw new GameError('BUILD_UNAVAILABLE', 'Площадка недоступна.', 409);
    }
    public function configure(int $user, ?string $name, string $budgetValue, string $operation, bool $topUp = false, ?string $expectedName = null): array
    {
        self::requireTransaction(); $this->assertOpen(); $node = $this->node; $node->requireOwner($user);
        if (domain\EstateSeries::applies($this)) throw new GameError('ESTATE_SOLO','Поэтапное строительство ведёт сам владелец.',409);
        if ($expectedName !== null && $name !== null) $node->checkName($expectedName);
        $form = new BuildSettingsForm(); $form->setAttributes(['name'=>$name,'labor_budget'=>$budgetValue,'top_up'=>$topUp]);
        $validated = $form->input();
        if ($validated['name'] !== null) $node->setPlayerName($validated['name']);
        $budget = Money::parse($budgetValue); $old = Money::parse((string)$this->labor_budget);
        $mayOpenHiring = $budget->compare($old) > 0 && !$this->hasPaidOpening();
        if (!$budget->isZero() && $budget->compare(Money::parse($this->minimumLaborBudget())) < 0) throw new GameError('MINIMUM_BUILD_BUDGET', 'Для найма укажите принятый минимум или 0 для самостоятельной стройки.', 422);
        if ($budget->isNegative()) throw new GameError('INVALID_BUDGET', 'Бюджет не может быть отрицательным.', 422);
        if ($budget->compare($old) !== 0) {
            if ($budget->compare($old) < 0) {
                BuildClock::checkpoint($this, time());
                if ($this->getWork()->andWhere(['<>', 'user_id', $this->owner_user_id])->andWhere(['or', ['ended_at' => null], ['>', 'seconds', 0]])->exists()) throw new GameError('BUILD_BUDGET_DECREASE', 'Помощники уже приняли работу. Их оплату нельзя уменьшить; бюджет можно увеличить.', 422);
            }
            $spending = new BudgetSpending(self::getDb());
            // Preserve the accepted funding account; a new commitment uses the owned parent budget when possible.
            $source = $this->fundingNode();
            $account = $this->commitment_id ? $spending->commitment((int)$this->commitment_id)['account_id'] : (new EconomyHierarchy(self::getDb()))->provision((int)$source->id, $operation)['budget']['id'];
            $fundingNode = (int)(new \yii\db\Query())->select('s.node_id')->from(['a' => 'economy_account'])->innerJoin(['s' => 'economy_subject'], '[[s.id]]=[[a.subject_id]]')->where(['a.id' => $account])->scalar(self::getDb());
            Node::requireOne($fundingNode)->requireOwner($user);
            if ($budget->compare($old) > 0) self::fund($user, Node::requireOne($fundingNode), (int)$account, $budget->subtract($old), $topUp, $operation);
            if ($this->commitment_id) $spending->release((int)$this->commitment_id);
            $this->commitment_id = null;
            if (!$budget->isZero()) {
                $this->commitment_id = $spending->reserve((int)$account, $budget, 'Строительство: ' . $node->name, $operation);
            }
            $this->labor_budget = $budget->decimal();
        }
        if ($this->isRepair()) {
            if (!$node->save(false)) throw new \RuntimeException('Repair settings write failed.'); }
        else $node->persist();
        $this->revision++; if (!$this->save(false)) throw new \RuntimeException('Build settings write failed.');
        if ($mayOpenHiring) $this->announceHiringIfOpen($operation);
        return domain\BuildReceipt::project($this);
    }
    public function fundingNode(): Node
    {
        if ($this->commitment_id) {
            $id = (new \yii\db\Query())->select('s.node_id')->from(['c' => 'economy_spending_commitment'])->innerJoin(['a' => 'economy_account'], 'a.id=c.account_id')->innerJoin(['s' => 'economy_subject'], 's.id=a.subject_id')->where(['c.id' => $this->commitment_id])->scalar(self::getDb());
            if ($id) return Node::requireOne($id);
        }
        if ($this->isRepair()) return $this->node;
        $parent = Node::requireOne($this->parent_id);
        return $parent->owner_user_id == $this->owner_user_id ? $parent : $this->node;
    }
    private static function fund(int $user, Node $source, int $account, Money $amount, bool $topUp, string $operation): void
    {
        $available = (new BudgetSpending(self::getDb()))->available($account);
        $gap = $amount->compare($available) > 0 ? $amount->subtract($available) : Money::parse('0');
        if ($gap->isZero()) return;
        if (!$topUp) throw new GameError('INSUFFICIENT_BUDGET', 'В бюджете недостаточно кредитов. Разрешите списать недостающую сумму с личного баланса.', 422);
        (new BudgetFunding(self::getDb()))->contribute($user, (int)$source->id, $gap, 'Оплата строительства', $operation);
    }
    public function finish(string $operation, bool $cancel = false, ?int $automationFinisher = null): void
    {
        self::requireTransaction(); $this->assertOpen();
        if (domain\EstateSeries::applies($this)) {
            if ($cancel) throw new GameError('ESTATE_PAUSE','Приостановите этап в карточке стоянки. Оплаченные части сохранятся.',409);
            if (!domain\EstateSeries::finish($this,$operation)) return;
        }
        if ($cancel) BuildClock::checkpoint($this, time());
        if (!$cancel && (int)$this->worked_seconds < (int)$this->required_seconds) return;
        if ($cancel && $this->isRepair() && $this->commitment_id
            && $this->getWork()->andWhere(['<>','user_id',$this->owner_user_id])->andWhere(['>','seconds',0])->exists()) {
            throw new GameError('REPAIR_IN_PROGRESS','Помощники уже работали. Завершите ремонт, чтобы они получили оплату.');
        }
        BuildPayment::settle($this, $operation, $automationFinisher);
        if ($cancel && !$this->isRepair()) BuildPayment::refundCancelled($this, $operation);
        if ($cancel && !$this->isRepair()) (new domain\StarterFunding(self::getDb()))->cancel((int)$this->node_id, $operation);
        if ($cancel && !$this->isRepair()) BuildMaterials::refund((int)$this->owner_user_id, Json::decode($this->materials_json), $operation, (int)$this->parent_id);
        BuildWork::closeAll((int)$this->id);
        $this->status = $cancel ? 'cancelled' : 'completed'; $this->finished_at = time(); $this->revision++;
        if ($this->hasAttribute('active_node_id')) $this->active_node_id = null;
        if (!$this->save(false)) throw new \RuntimeException('Build completion failed.');
        $node = Node::requireOne($this->node_id);
        $node->status = $this->isRepair() ? 'active' : ($cancel ? 'archived' : 'active');
        if (!$cancel) $node->condition = $node->max_condition;
        if ($node->node_type === 'BUILDING' && !$this->isRepair()) $node->operational_status = $cancel ? 'archived' : 'active';
        if ($this->isRepair()) {
            $care=json_decode($node->settings_json ?: '{}');
            if (isset($care->care_v1)) {
                $care->care_v1->at=time();
                if (!$cancel) $care->care_v1->remainder=0;
                $node->settings_json=Json::encode($care);
            }
            if (!$node->save(false)) throw new \RuntimeException('Repair completion write failed.'); }
        else $node->persist();
        if ($cancel && !$this->isRepair() && $this->parent_id) {
            // A refreshed parent snapshot must supersede cached children containing this object.
            if (Node::updateAllCounters(['revision' => 1], ['id' => $this->parent_id]) !== 1)
                throw new \RuntimeException('Cancelled build parent update failed.');
        }
        if ($this->commitment_id) domain\WorkSlot::vacancy((int)$node->id,'build-close:'.$this->id);
        if ($cancel) return;
        if (!$this->isRepair()) (new domain\WorldFinds(self::getDb()))->construction($this);
        if ($this->isRepair()) {
            $this->publishActivity($operation, 'world.building.repaired');
        } else {
            BuildFacilities::provision($node, $operation);
            // Freeze eligibility at completion. Pending historical events must never be backfilled.
            $badge = \common\modules\world\modules\progression\models\domain\FirstConstruction::definition(self::getDb());
            domain\WorldActivity::record(self::getDb(), $operation, (int)$this->owner_user_id, (int)$this->node_id,
                domain\ConstructionFinished::TYPE, ['build_id' => (int)$this->id] + ($badge ? ['first_build' => $badge] : []),
                (int)$this->finished_at);
            domain\EconomyRuntime::fact(self::getDb(), (int)$this->owner_user_id, 'built:' . $node->template->code, 1, $operation);
            if ($node->template->code !== 'starter-site') {
                (new \common\modules\world\modules\progression\models\domain\WorldRatingAwards(self::getDb()))->award(
                    (int)$this->owner_user_id, 'construction', 'build:' . $node->id, $operation,
                    [\common\modules\world\modules\progression\domain\WorldRatingPolicy::construction((int)$this->required_seconds)],
                    'Завершено строительство объекта №' . $node->id);
            }
        }
    }
    private function hasPaidOpening(): bool
    {
        return $this->status === 'building' && $this->commitment_id && (int)$this->worked_seconds < (int)$this->required_seconds
            && !Money::parse((string)$this->labor_budget)->isZero() && BuildWork::hasSlot($this);
    }
    public function announceHiringIfOpen(string $operation): void
    {
        if (!$this->hasPaidOpening()) return;
        domain\WorkSlot::vacancy((int)$this->node_id,'opening:'.$operation);
        $this->publishActivity($operation, $this->isRepair() ? 'world.repair.hiring' : 'world.build.hiring',
            ['labor_budget' => Money::parse((string)$this->labor_budget)->decimal()], 'force');
    }
    private function publishActivity(string $operation, string $type, array $facts = [], string $displayMode = 'ranked'): void
    {
        domain\WorldActivity::record(self::getDb(), $operation, (int)$this->owner_user_id, (int)$this->node_id, $type, ['build_id' => (int)$this->id] + $facts, displayMode: $displayMode);
    }
    public static function listing(int $user, array $filter): \yii\data\ActiveDataProvider
    {
        return (new BuildSearch())->search($user, $filter);
    }
    public function result(): ?array
    {
        if ($this->status === 'building') return null;
        $works = $this->getWork()->orderBy(['user_id' => SORT_ASC, 'id' => SORT_ASC])->asArray()->all();
        $names = (new \yii\db\Query())->select('username')->from('user')->where(['id' => array_unique(array_column($works, 'user_id'))])->indexBy('id')->column(self::getDb());
        $participants = []; $paid = Money::parse('0');
        foreach ($works as $work) {
            $id = (int)$work['user_id'];
            if (!isset($participants[$id])) $participants[$id] = ['user_id' => $id, 'name' => $names[$id] ?? ('Участник #' . $id), 'owner' => $id === (int)$this->owner_user_id, 'seconds' => 0, 'paid_cr' => '0.0000'];
            $amount = Money::parse((string)$work['paid_amount']);
            $participants[$id]['seconds'] += (int)$work['seconds'];
            $participants[$id]['paid_cr'] = Money::parse($participants[$id]['paid_cr'])->add($amount)->decimal();
            $paid = $paid->add($amount);
        }
        $budget = Money::parse((string)$this->labor_budget);
        $settings = json_decode($this->node->settings_json ?: '{}', true) ?: [];
        $price = Money::parse($this->isRepair() ? '0' : ($settings['accepted_build_price_cr'] ?? '0'));
        // Older projects predate the settings snapshot. Read their actual fee,
        // never the current template price, from the immutable creation operation.
        if (!$this->isRepair() && !isset($settings['accepted_build_price_cr']) && preg_match('/^build-([a-f0-9]{32})$/D', $this->node->code, $match)) {
            $amount = (new \yii\db\Query())->select('amount')->from('economy_transfer')->where(['operation_id' => $match[1], 'kind' => 'mandatory_fee'])->scalar(self::getDb());
            $price = Money::parse($amount === false ? '0' : (string)$amount);
        }
        if (domain\EstateSeries::applies($this)) {
            $price = Money::parse('0');
            foreach (domain\EstateSeries::rows($this) as $part) $price=$price->add(Money::parse((string)$part['price']));
        }
        return ['finished_at' => (int)$this->finished_at, 'participants' => array_values($participants),
            'labor_budget_cr' => $budget->decimal(), 'paid_cr' => $paid->decimal(), 'released_cr' => $budget->subtract($paid)->decimal(),
            'object_price_cr' => $price->decimal(), 'spent_cr' => $price->add($paid)->decimal(),
            'materials' => json_decode($this->materials_json ?: '{}', true) ?: [], 'material_refund_percent' => $this->status === 'cancelled' && !$this->isRepair() ? 70 : 0];
    }
    public function fields(): array
    {
        return ['id', 'node_id', 'parent_id', 'owner_user_id', 'required_seconds', 'worked_seconds', 'labor_budget', 'status', 'revision', 'created_at',
            'world_time_rate' => function () { return WorldTime::rate((int)$this->node->root_id); },
            'server_time' => function () { return time(); },
            'minimum_labor_budget' => function () { return $this->minimumLaborBudget(); },
            'can_reduce_budget' => function () { return !$this->getWork()->andWhere(['<>', 'user_id', $this->owner_user_id])->andWhere(['or', ['ended_at' => null], ['>', 'seconds', 0]])->exists(); },
            'builder_limit' => function () { return $this->builderLimit(); },
            'staged' => function () { return domain\EstateSeries::applies($this); },
            'stage_ready' => function () { return domain\EstateSeries::canWork($this); },
            'stage_end' => function () { return domain\EstateSeries::limit($this); },
            'job_kind' => function () { return $this->isRepair() ? 'repair' : 'construction'; },
            'initial_condition' => function () { return (int)$this->getAttribute('initial_condition'); },
            'max_condition' => function () { return (int)$this->node->max_condition; },
            'condition' => function () { return BuildStrength::forProject($this, (int)$this->worked_seconds); },
            'funding_node_id' => function () { return (int)$this->fundingNode()->id; },
            'budget_available' => function () { $accounts = (new EconomyHierarchy(self::getDb()))->accounts((int)$this->fundingNode()->id); return empty($accounts['budget']) ? '0.0000' : (new BudgetSpending(self::getDb()))->available((int)$accounts['budget']['id'])->decimal(); },
            'live_work' => function () { return $this->getWork()->select(['accounted_at', 'last_seen_at'])->andWhere(['ended_at' => null])->asArray()->all(); },
            'result' => function () { return $this->result(); }];
    }
}
