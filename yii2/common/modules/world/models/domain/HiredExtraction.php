<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\modules\economy\models\domain\{BudgetDisbursement, BudgetSpending, EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\Query;

/** Accepted reserved wages, employer stock and the worker's own tools. */
final class HiredExtraction
{
    public static function supports(Node $node): bool
    {
        return (bool)WorldSources::options($node) || ($node->template && $node->template->code === 'mine')
            || (new NpcInfrastructure(Node::getDb()))->managed($node->getAttributes(), ['source']);
    }
    public static function rates(Node $node): array
    {
        $settings = json_decode($node->settings_json ?: '{}', true) ?: [];
        $rule = $settings['hired_extraction'] ?? [];
        $npc = new NpcInfrastructure(Node::getDb());
        if ($npc->managed($node->getAttributes(), ['source'])) {
            $rule = ['enabled' => true, 'reward_cr' => $npc->policy((int)$node->root_id)['reward_cr']];
        }
        $multiplier = GardenEmployment::supports($node->plot_kind,$node->template?->code) ? 1 : DrillingRig::bonus($node)['reward_multiplier'] ?? 1;
        try { $base = Money::parse((string)($rule['reward_cr'] ?? '1.0000')); $amount = $base->multiply($multiplier); }
        catch (\InvalidArgumentException | \OverflowException $error) { throw new GameError('INVALID_WAGE', 'Проверьте базовую оплату и коэффициент буровой.', 422); }
        return ['places' => (int)($rule['places'] ?? EconomyRuntime::current(Node::getDb())['profile']['automation']['source_places'] ?? 1), 'enabled' => ($rule['enabled'] ?? false) === true, 'base_reward_cr' => $base->decimal(), 'reward_multiplier' => $multiplier, 'reward_cr' => $amount->decimal()];
    }
    public static function configuration(Node $node): array
    {
        return self::terms($node, self::storages($node));
    }
    private static function terms(Node $node, array $local): array
    {
        return self::rates($node) + ['storage_id' => $local ? (int)$local[0]['id'] : null];
    }
    public static function storages(Node $node, bool $accepted = false): array
    {
        return ExtractionStorage::local($node, $accepted);
    }
    public static function configure(Node $node, int $user, bool $enabled, string $reward, ?int $storage = null, ?int $places = null): array
    {
        $node->requireOwner($user);
        $garden = GardenEmployment::supports($node->plot_kind,$node->template?->code);
        if ((!$garden && !self::supports($node)) || $node->status !== 'active' || !NodeAvailability::activePath(Node::getDb(), (int)$node->id)) throw new GameError('HIRED_MINE_REQUIRED', 'Выберите действующий источник или огород.', 422);
        if ((new NpcInfrastructure(Node::getDb()))->managed($node->getAttributes(), ['source', 'garden'])) throw new GameError('NPC_WORK_POLICY', 'Работа в стартовых объектах NPC всегда открыта. Оплата задаётся общей политикой мира.', 409);
        $settings = json_decode($node->settings_json ?: '{}', true) ?: [];
        if (!$enabled && !empty($settings['hired_extraction']['enabled'])) $reward = $settings['hired_extraction']['reward_cr'] ?? $reward;
        try { $amount = Money::parse($reward); $amount->multiply(DrillingRig::bonus($node)['reward_multiplier'] ?? 1); }
        catch (\InvalidArgumentException | \OverflowException $error) { throw new GameError('INVALID_WAGE', 'Укажите положительную оплату за партию, до четырёх знаков после точки.', 422); }
        if ($amount->isZero() || $amount->isNegative()) throw new GameError('INVALID_WAGE', 'Укажите положительную оплату за партию.', 422);
        $local = self::storages($node);
        if ($enabled && !$local) throw new GameError('EMPLOYER_STORAGE_REQUIRED', 'Постройте действующий мини-склад внутри объекта.', 422);
        // storage_id from older clients is ignored: the destination is selected by the server.
        $places ??= (int)($settings['hired_extraction']['places'] ?? EconomyRuntime::current(Node::getDb())['profile']['automation']['source_places'] ?? 1);
        if ($places < 0 || $places > 100) throw new GameError('INVALID_EMPLOYMENT', 'Допустимо от 0 до 100 рабочих мест.', 422);
        $settings['hired_extraction'] = ['places' => $places, 'enabled' => $enabled, 'reward_cr' => $amount->decimal(), 'on_delivery' => true];
        $node->settings_json = json_encode($settings, JSON_THROW_ON_ERROR);
        if (!$node->save(false)) throw new \RuntimeException('Mine employment settings write failed.');
        if (!$garden && Node::getDb()->getTableSchema('world_automation') && !empty(EconomyRuntime::current(Node::getDb())['profile']['automation'])) AutomationWork::trim($node, $enabled ? $places : 0, (bool)$enabled);
        return ['changed_node_ids' => [(int)$node->id], 'employment' => self::terms($node, $local)];
    }
    public static function context(Node $node, int $user, bool $accepted = false, ?array $definition = null): array
    {
        $db = Node::getDb(); $rule = self::configuration($node);
        if ((!GardenEmployment::supports($node->plot_kind,$node->template?->code) && !self::supports($node)) || (!$accepted && !$rule['enabled'])) throw new GameError('HIRED_WORK_CLOSED', 'Владелец объекта пока не разрешил оплачиваемую работу.', 403);
        if ((int)$node->max_condition < 1 || (int)$node->condition * 2 < (int)$node->max_condition) throw new GameError('MINE_REPAIR_REQUIRED', 'Для работы прочность объекта должна быть не ниже 50%.');
        if (!$accepted && WorldFood::state($db, $user)['hp'] < 60) throw new GameError('WORKER_HEALTH_REQUIRED', 'Для начала оплачиваемой работы нужно не менее 60% здоровья.');
        $storages = self::storages($node, $accepted); $target = null;
        if ($definition !== null && !$accepted) $target = ExtractionStorage::nearest($node, $definition, true, false, true);
        else $target = $storages[0] ?? null;
        if (!$target) throw new GameError('EMPLOYER_STORAGE_REQUIRED', 'Постройте действующий мини-склад внутри объекта.');
        $accounts = (new EconomyHierarchy($db))->accounts((int)$node->id);
        if (!isset($accounts['budget'])) throw new GameError('BUDGET_UNAVAILABLE', 'Бюджет объекта ещё не подготовлен.');
        if (!$accepted && (new BudgetSpending($db))->available((int)$accounts['budget']['id'])->compare(Money::parse($rule['reward_cr'])) < 0) throw new GameError('INSUFFICIENT_WAGE_BUDGET', 'В бюджете объекта нет свободных средств на следующую партию.');
        // New city-backed shifts only. Never strand a worker who already owns the reservation.
        if (!$accepted && $definition && empty($definition['tools']) && (new Query())->from('economy_transfer')
            ->where(['kind'=>'npc_entry_funding','destination_account_id'=>$accounts['budget']['id']])->exists($db)) {
            $operator=new NpcInfrastructure($db);
            if ($operator->managed($node->attributes,['source'])
                && !(new NpcProductionStock($db,$operator->policy((int)$node->root_id)))->target((int)$node->id,$definition['output'])) {
                throw new GameError('SOURCE_STOCK_FULL','Запас уже набран. Выберите другой ресурс или дождитесь расхода.',409);
            }
        }
        return ['storage' => $target, 'budget_id' => (int)$accounts['budget']['id'], 'reward_cr' => $rule['reward_cr']];
    }
    public static function capacity(array $definition, array $target): void
    {
        if (!ExtractionStorage::fits($definition, $target)) throw new GameError('EMPLOYER_STORAGE_FULL', 'Мини-склад объекта заполнен. Владельцу нужно освободить место.');
    }
    public static function accept(Node $node, int $user, array $definition, string $operation): array
    {
        if ((new Query())->from('world_source_work')->where(['user_id' => $user])->andWhere(['not', ['active_key' => null]])->andWhere(['like', 'definition_json', '"employment"'])->exists(Node::getDb()))
            throw new GameError('HIRED_BATCH_UNFINISHED', 'Сначала завершите принятую оплачиваемую партию в другом объекте.', 409);
        (new NpcMaintenance(Node::getDb()))->ensureBudget($node, $operation);
        (new NpcMaintenance(Node::getDb()))->ensureOutputStorage($node, $definition, $operation);
        $p = self::context($node, $user, false, $definition);
        $db = Node::getDb();
        $terms = ['on_delivery'=>true];
        if ($db->getTableSchema('world_automation') && !empty(EconomyRuntime::current($db)['profile']['automation'])) {
            if (AutomationWork::freePlaces($node, $user) < 1) throw new GameError('WORKPLACES_FULL', 'Свободных мест нет.', 409);
            $hire = (new Query())->select('hire_id')->from('world_automation')->where(['world_id'=>$node->root_id,'user_id'=>$user,'job_node'=>$node->id])->scalar($db);
            $terms['seniority'] = $hire ?: CharacterAutomation::log($db,(int)$node->root_id,$user,'hired',(int)$node->id);
        }
        $hold = (new BudgetSpending($db))->reserve($p['budget_id'], Money::parse($p['reward_cr']), 'Оплата партии добычи #' . $node->id, $operation);
        return $definition + ['employment' => $terms + ['owner_user_id' => (int)$node->owner_user_id, 'storage_id' => (int)$p['storage']['id'], 'auto_storage' => true, 'budget_id' => $p['budget_id'], 'reward_cr' => $p['reward_cr'], 'commitment_id' => $hold]];
    }
    public static function target(Node $node, int $user, array $definition): array
    {
        if (isset($definition['employment']['owner_user_id']) && (int)$node->owner_user_id !== (int)$definition['employment']['owner_user_id']) {
            throw new GameError('EMPLOYER_CHANGED', 'Владелец объекта изменился.', 409);
        }
        self::context($node, $user, true);
        if (!empty($definition['employment']['auto_storage'])) return ExtractionStorage::nearest($node, $definition, true);
        foreach (self::storages($node, true) as $row) if ((int)$row['id'] === (int)$definition['employment']['storage_id']) return $row;
        throw new GameError('EMPLOYER_STORAGE_REQUIRED', 'Принятый склад партии временно недоступен.');
    }
    public static function pay(int $user, int $work, array $definition, string $operation): void
    {
        if (!isset($definition['employment'])) return;
        $p = $definition['employment'];
        (new BudgetDisbursement(Node::getDb()))->wage((int)$p['budget_id'], $user, Money::parse($p['reward_cr']), $operation, 'mine-wage-' . $work, 'Оплата партии добычи', (int)$p['commitment_id']);
    }
    public static function state(Node $node, int $user, ?array $work): array
    {
        $own = (int)$node->owner_user_id === $user; $rule = self::configuration($node); $reason = null;
        if (!$own) {
            $definition = $work ? json_decode($work['definition_json'], true, flags: JSON_THROW_ON_ERROR) : null;
            try {
                // Check the accepted destination exactly as on resume. Booking again
                // would count this batch twice against the remaining capacity.
                if (isset($definition['employment'])) self::target($node, $user, $definition);
                else self::context($node, $user, $work !== null);
            } catch (GameError $error) {
                $canAbandon = !empty($definition['employment']['on_delivery']) && $work['status'] !== 'working';
                $reason = match ($canAbandon ? $error->reason : null) {
                    'EMPLOYER_STORAGE_FULL' => 'Мини-склад заполнен. Дождитесь свободного места или откажитесь от партии.',
                    'EMPLOYER_STORAGE_REQUIRED' => 'Мини-склад недоступен. Дождитесь восстановления склада или откажитесь от партии.',
                    default => $error->getMessage(),
                };
            }
        }
        return $rule + ['owner' => $own, 'available' => $own || $reason === null, 'reason' => $reason,
            'accepted_reward_cr' => $work ? (json_decode($work['definition_json'], true)['employment']['reward_cr'] ?? null) : null,
            'storages' => $own ? array_map(static function ($row) { return ['id' => (int)$row['id'], 'name' => 'Склад #' . $row['node_id'], 'capacity' => (int)$row['capacity']]; }, self::storages($node)) : []];
    }
}
