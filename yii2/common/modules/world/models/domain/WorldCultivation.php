<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\ItemDescription;

use common\modules\world\models\Node;
use common\modules\world\modules\craft\models\domain\CanonicalInventory;
use common\modules\world\modules\craft\models\domain\CraftStorage;
use common\modules\world\modules\craft\models\domain\EquipmentInstances;
use common\modules\world\modules\craft\models\domain\StorageAccessPolicy;
use common\modules\world\modules\economy\models\domain\FinanceReadSnapshot;
use common\modules\world\support\CanonicalJson;
use common\modules\world\support\CommandBus;
use common\modules\world\support\GameError;
use common\modules\world\support\ListPage;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;

/** Timed watering reduces missed yields; uncollected crops expire. GET only projects state. */
class WorldCultivation
{
    private $db;
    private $flags;
    private $access;
    public function __construct(Connection $db, WorldFlags $flags, WorldAccessPolicy $access) { $this->db = $db; $this->flags = $flags; $this->access = $access; }
    private function one(string $table, array $where): ?array { return (new Query())->from($table)->where($where)->one($this->db) ?: null; }
    private function timedRules(array $rules, ?array $cycle): array
    {
        $keys = ['grow_seconds', 'water_interval_seconds', 'water_window_seconds', 'harvest_window_seconds'];
        if ($cycle) {
            $accepted = json_decode($cycle['terms_json'] ?? '{}', true) ?: [];
            foreach ($keys as $key) if (isset($accepted[$key])) $rules[$key] = (int)$accepted[$key];
        } else {
            $rate = (int)(\common\modules\world\models\WorldTime::settings($this->db)['world_time_rate'] ?? 1);
            foreach ($keys as $key) if (isset($rules[$key]) && (int)$rules[$key] > 0) $rules[$key] = \common\modules\world\models\WorldTime::realSeconds((int)$rules[$key], $rate);
            if ($rules['water_item_id'] !== null) $rules['grow_seconds'] = max(2, (int)$rules['grow_seconds']);
        }
        return $rules;
    }
    private function resource(int $id): array
    {
        $item = $this->one('craft_item', ['id' => $id, 'active' => 1]);
        if (!$item || ($item['storage_kind'] ?? 'none') === 'chest' || (new EquipmentInstances($this->db))->tracked($item) || (int)$item['stack_size'] < 1) throw new GameError('CROP_RESOURCE_UNAVAILABLE', 'Выберите действующий расходный предмет из каталога крафта.', 422);
        return $item;
    }
    public function publication(array $body): array
    {
        if (!is_string($body['code'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{1,79}$/D', $body['code']) || !is_string($body['name'] ?? null) || trim($body['name']) === '' || mb_strlen($body['name'], 'UTF-8') > 120
            || !is_string($body['reason'] ?? null) || trim($body['reason']) === '' || mb_strlen($body['reason'], 'UTF-8') > 255) throw new GameError('INVALID_CROP', 'Укажите код, название культуры и причину публикации.', 422);
        $body += ['water_window_seconds' => 60, 'harvest_window_seconds' => 86400];
        $result = ['code' => $body['code'], 'name' => trim($body['name']), 'reason' => trim($body['reason'])];
        foreach (['seed_item_id', 'yield_item_id', 'seed_quantity', 'yield_quantity', 'grow_seconds', 'water_quantity', 'water_interval_seconds', 'water_window_seconds', 'harvest_window_seconds'] as $field) {
            $max = substr($field, -3) === '_id' ? 2147483647 : (substr($field, -8) === '_seconds' ? 31536000 : 10000);
            $min = in_array($field, ['water_quantity', 'water_interval_seconds'], true) ? 0 : 1;
            if (!is_int($body[$field] ?? null) || $body[$field] < $min || $body[$field] > $max) throw new GameError('INVALID_CROP', 'Некорректные ресурсы или длительность выращивания.', 422);
            $result[$field] = $body[$field];
        }
        $water = $body['water_item_id'] ?? null;
        if ($water !== null && (!is_int($water) || $water < 1 || $water > 2147483647)) throw new GameError('INVALID_CROP', 'Некорректный ресурс полива.', 422);
        if (($water === null && ($result['water_quantity'] || $result['water_interval_seconds'])) || ($water !== null && (!$result['water_quantity'] || !$result['water_interval_seconds']))) throw new GameError('INVALID_CROP', 'Для полива нужны ресурс, количество и интервал; либо отключите все три значения.', 422);
        $result['water_item_id'] = $water;
        return $result;
    }
    private function context(int $user, int $id, bool $allowDig = false, bool $readOnly = false): array
    {
        $this->flags->requireFlag('world_read'); $this->flags->requireFlag('storage_v2');
        $node = (new WorldQuery($this->db, new WorldAccessPolicy($user)))->node($id);
        $bed = $this->one('world_bed', ['node_id' => $id]);
        $foreign = !$node['permissions']['storage'];
        $shared = $node['code'] === 'npc-bot-garden-bed' && (new NpcInfrastructure($this->db))->managed($this->one('world_node', ['id'=>$id]), ['garden_bed']);
        $garden = $bed ? $this->one('world_node', ['id'=>$bed['garden_node_id']]) : null;
        $policy = json_decode($garden['settings_json'] ?? '{}', true)['hired_extraction'] ?? null;
        $contract = $policy && $garden['owner_user_id'] && (int)$garden['owner_user_id'] === (int)$this->one('world_node',['id'=>$id])['owner_user_id'];
        $engaged = $contract && $this->one('world_crop_cycle', ['bed_id'=>$id,'owner_user_id'=>$user,'closed_at'=>null]);
        if ($contract) $shared = !empty($policy['enabled']) || $engaged || !$foreign;
        if ($foreign && !$shared && $bed) {
            throw new GameError('HIRED_WORK_CLOSED','Владелец огорода не открыл наём.',403);
        }
        if (!$bed || !(int)$bed['unlocked'] || $node['type'] !== 'BED' || ($foreign && !$allowDig && !$shared) || $node['status'] !== 'active') throw new GameError('BED_UNAVAILABLE', 'Выберите доступную открытую грядку.', 403);
        if (!(new Query())->from('world_membership')->where(['user_id' => $user, 'world_id' => $node['root_id']])->exists($this->db)
            || (new Query())->from(['n' => 'world_node'])->innerJoin(['c' => 'world_node_closure'], '[[c.ancestor_id]]=[[n.id]]')->where(['c.descendant_id' => $id])->andWhere(['<>', 'n.status', 'active'])->exists($this->db)) throw new GameError('BED_UNAVAILABLE', 'Территория грядки недоступна.');
        $entitlement = $this->one('world_expansion_entitlement', ['node_id' => $id]);
        if (!$entitlement && !\common\modules\world\models\Build::find()->where(['node_id' => $id, 'status' => 'completed'])->exists()) throw new GameError('BED_NOT_PURCHASED', 'Сначала постройте грядку.');
        $guard = $this->one('world_bed_active_cycle', ['bed_id' => $id]);
        if ($foreign && !$shared && ($guard || $bed['dug_at'] !== null) && !$readOnly) throw new GameError('BED_WORK_UNAVAILABLE', 'Помочь можно только со вскапыванием свободной невскопанной грядки.', 403);
        if ($foreign && !$shared && $readOnly) $guard = null;
        $cycle = $guard ? $this->one('world_crop_cycle', ['id' => $guard['cycle_id'], 'owner_user_id' => $user, 'closed_at' => null]) : null;
        $occupied = $shared && $guard && !$cycle;
        if ($occupied) {
            $other = $this->one('world_crop_cycle',['id'=>$guard['cycle_id'],'closed_at'=>null]);
            if ($other) {
                $rules = $this->timedRules($this->one('world_crop_revision',['id'=>$other['crop_revision_id']]),$other);
                if (time() >= (int)$other['ready_at'] + (int)$rules['harvest_window_seconds']) {
                    $cycle = $other;
                    $occupied = false;
                }
            }
        }
        if ($occupied && !$readOnly) throw new GameError('BED_OCCUPIED', 'За этим посевом ухаживает другой персонаж.');
        if (!$occupied && $guard && !$cycle) throw new GameError('CROP_STATE_INVALID', 'Цикл выращивания требует сверки.');
        return compact('node', 'bed', 'cycle', 'foreign', 'shared', 'occupied', 'contract');
    }
    public function crops(int $page, string $search, int $user = 0): array
    {
        if ($page < 1 || $page > 1000000 || mb_strlen($search, 'UTF-8') > 120) throw new GameError('INVALID_FILTER', 'Некорректный фильтр культур.', 422);
        return (new FinanceReadSnapshot($this->db))->run(function () use ($page, $search, $user) {
            $this->flags->requireFlag('world_read');
            $query = (new Query())->select(['r.*', 'c.code', 'c.name', 'item_code' => 'i.code', 'item_description' => 'i.description'])->from(['r' => 'world_crop_revision'])
                ->innerJoin(['c' => 'world_crop'], '[[c.id]]=[[r.crop_id]]')
                ->leftJoin(['i' => 'craft_item'], '[[i.id]]=[[r.yield_item_id]]')->where(['r.status' => 'published']);
            if ($user > 0 && IntroCropPolicy::used($this->db, $user) >= (EconomyRuntime::current($this->db)['profile']['intro_crop']['sow_limit'] ?? PHP_INT_MAX)) $query->andWhere(['<>', 'c.code', 'starter-carrot']);
            if ($search !== '') $query->andWhere(['or', ['like', 'c.name', $search], ['like', 'c.code', $search]]);
            $pagination = new ListPage($page);
            $total = (int)(clone $query)->count('*', $this->db); $items = [];
            foreach ($query->orderBy(['r.id' => SORT_DESC])->offset($pagination->offset())->limit(ListPage::SIZE)->all($this->db) as $row) {
                $item = ['code' => $row['code'], 'name' => $row['name'], 'item_code' => $row['item_code'],
                    'description' => ItemDescription::text(['code' => $row['item_code'], 'description' => $row['item_description']])];
                foreach (['id', 'crop_id', 'version', 'seed_item_id', 'yield_item_id', 'water_item_id', 'seed_quantity', 'yield_quantity', 'grow_seconds', 'water_quantity', 'water_interval_seconds', 'water_window_seconds', 'harvest_window_seconds'] as $key) $item[$key] = $row[$key] === null ? null : (int)$row[$key];
                $items[] = $item;
            }
            return ['items' => $items, '_meta' => $pagination->metadata($total)];
        });
    }
    private function ownsPlot(int $user, array $context): bool
    {
        if ($context['foreign']) return false;
        $bed = $context['bed'];
        return (int)$this->one('world_node', ['id' => $bed['node_id']])['owner_user_id'] === $user
            && (int)$this->one('world_node', ['id' => $bed['garden_node_id']])['owner_user_id'] === $user;
    }
    public function state(int $user, int $bed): array
    {
        return (new FinanceReadSnapshot($this->db))->run(fn() => $this->inspect($user, $bed));
    }

    /** Inspect the same bed state under the worker's existing transaction. */
    public function inspect(int $user, int $bed): array
    {
        if (!$this->db->getTransaction()) throw new \LogicException('A transaction is required.');
        $c = $this->context($user, $bed, true, true); $cycle = $c['cycle']; $result = null; $now = time();
        if ($cycle) {
            $rules = $this->one('world_crop_revision', ['id' => $cycle['crop_revision_id']]);
            $environment = CultivationEnvironment::accepted($cycle); $rules = CultivationEnvironment::rules($rules, $environment);
            $rules = $this->timedRules($rules, $cycle);
            $cycle['event_loss_bps'] = CultivationEnvironment::damage($this->db, $cycle, $environment, $now)['loss_bps'];
            $result = ['id' => (int)$cycle['id'], 'crop_revision_id' => (int)$cycle['crop_revision_id'], 'revision' => (int)$cycle['revision']];
            $result = array_merge($result, CultivationClock::project($cycle, $rules, $now));
            if (($cost = CultivationMulch::available($cycle, $result, $user)) && $this->ownsPlot($user, $c)) {
                $result['mulch_fibre'] = $cost;
            }
            if ($cycle['water_due_at'] === null && isset(CultivationSchedule::accepted($cycle)['mulch_fibre'])) {
                $result['mulched'] = (new Query())->from('world_crop_action')->where(['cycle_id' => $cycle['id'], 'kind' => 'mulch'])->exists($this->db);
            }
            $result['name'] = $this->one('world_crop', ['id' => $rules['crop_id']])['name'];
        }
        $workAvailable = $c['shared'] ? !$c['occupied'] : (!$c['foreign'] || ($c['bed']['dug_at'] === null && !(new Query())->from('world_bed_active_cycle')->where(['bed_id' => $bed])->exists($this->db)));
        return ['bed_id' => $bed, 'owner' => !$c['foreign'], 'shared' => $c['shared'], 'occupied_by_other' => $c['occupied'], 'dug' => $c['bed']['dug_at'] !== null, 'cycle' => $result, 'writable' => $workAvailable && $this->flags->capabilities()['world_write'], 'server_time' => $now];
    }
    private function prepare(int $user, string $action, array $input): array
    {
        $this->flags->requireFlag('world_read');
        $registry = $this->one('world_registry', ['id' => 1]); $revisions = ['registry' => (int)$registry['content_revision']];
        if ($action === 'withdraw') {
            $this->access->requireAdmin();
            $current = $this->one('world_crop_revision', ['crop_id' => $input['crop_id'], 'status' => 'published']);
            if (!$current) throw new GameError('CROP_UNAVAILABLE', 'Культура уже снята с публикации.');
            return ['terms' => ['crop_id' => $input['crop_id'], 'revision_id' => (int)$current['id']], 'revisions' => $revisions];
        }
        if ($action === 'publish') {
            $this->access->requireAdmin(); $normalized = $this->publication($input); $crop = $this->one('world_crop', ['code' => $input['code']]);
            foreach (['seed_item_id', 'yield_item_id', 'water_item_id'] as $field) if ($normalized[$field] !== null) $this->resource($normalized[$field]);
            $version = $crop ? (int)(new Query())->from('world_crop_revision')->where(['crop_id' => $crop['id']])->max('version', $this->db) + 1 : 1;
            return ['terms' => $normalized + ['version' => $version, 'existing_cycles_unchanged' => true], 'revisions' => $revisions];
        }
        $c = $this->context($user, $input['bed_id'], $action === 'dig'); $cycle = $c['cycle'];
        if ($c['contract'] && $c['foreign'] && in_array($action,['dig','sow'],true)) {
            $employer = Node::requireOne($c['bed']['garden_node_id']);
            HiredExtraction::context($employer, $user);
            if ($action === 'dig') {
                $room = false;
                foreach (ExtractionStorage::local($employer) as $storage) {
                    if ((new Query())->from('craft_inventory')->where(['storage_id'=>$storage['id']])
                        ->andWhere(['>', 'item_quantity',0])->count('*',$this->db) < $storage['capacity']) $room = true;
                }
                if (!$room) throw new GameError('EMPLOYER_STORAGE_FULL', 'Мини-склад огорода заполнен.');
            }
        }
        $revisions['node:' . $input['bed_id']] = $c['node']['revision'];
        if ($action === 'dig') {
            if ($cycle) throw new GameError('BED_OCCUPIED', 'Сначала соберите или уберите урожай.');
            if ($c['bed']['dug_at'] !== null) throw new GameError('BED_ALREADY_DUG', 'Грядка уже вскопана.');
            $shovel = GardenTools::shovel($this->db, $user);
            $profile = EconomyRuntime::current($this->db);
            $wage = $c['foreign'] && !$c['contract'] ? (string)($profile['profile']['crop']['dig_wage_cr'] ?? '1.0000') : '0.0000';

            if ($c['foreign'] && !$c['contract']) {
                $accounts = (new \common\modules\world\modules\economy\models\domain\EconomyHierarchy($this->db))->accounts((int)$c['bed']['garden_node_id']);
                if (empty($accounts['budget']) || (new \common\modules\world\modules\economy\models\domain\BudgetSpending($this->db))->available((int)$accounts['budget']['id'])->compare(\common\modules\world\modules\economy\value\Money::parse($wage)) < 0) {
                    if (!$c['shared']) throw new GameError('GARDEN_WAGE_UNAVAILABLE', 'Владелец должен пополнить бюджет огорода для оплаты вскапывания.');
                    $wage = '0.0000';
                }
            }
            return $c + ['terms' => ['bed_id' => $input['bed_id'], 'action' => 'dig', 'tool' => $shovel['result'],
                'price_cr' => '0.0000', 'worker_reward_cr' => $wage, 'payer_node_id' => (int)$c['bed']['garden_node_id']], 'revisions' => $revisions + $shovel['revisions']];
        }
        if ($action === 'sow') {
            if ($c['bed']['dug_at'] === null) throw new GameError('BED_NOT_DUG', 'Сначала вскопайте грядку.');
            if ($cycle) throw new GameError('BED_OCCUPIED', 'На грядке уже растёт культура.');
            $rules = $this->one('world_crop_revision', ['id' => $input['crop_revision_id'], 'status' => 'published']);
            if ($rules) IntroCropPolicy::requireAvailable($this->db, $user, $rules);
        } else {
            if (!$cycle) throw new GameError('CROP_NOT_FOUND', 'На грядке нет активного посева.', 404);
            $rules = $this->one('world_crop_revision', ['id' => $cycle['crop_revision_id']]);
        }
        if (!$rules) throw new GameError('CROP_UNAVAILABLE', 'Культура недоступна.', 404);
        $environment = $cycle ? CultivationEnvironment::accepted($cycle) : CultivationEnvironment::forSowing(
            $this->db, (int)$input['bed_id'], $user, $c['foreign'] && $c['contract']);
        $rules = CultivationEnvironment::rules($rules, $environment);
        $rules = $this->timedRules($rules, $cycle);
        $weather = $cycle ? CultivationEnvironment::damage($this->db, $cycle, $environment, time()) : ['loss_bps' => 0, 'effects' => []];
        if ($cycle) $cycle['event_loss_bps'] = $weather['loss_bps'];
        $terms = ['bed_id' => $input['bed_id'], 'cycle_id' => $cycle ? (int)$cycle['id'] : null, 'cycle_revision' => $cycle ? (int)$cycle['revision'] : null, 'crop_revision_id' => (int)$rules['id'], 'grow_seconds' => (int)$rules['grow_seconds'], 'water_interval_seconds' => (int)$rules['water_interval_seconds'], 'water_window_seconds' => (int)$rules['water_window_seconds'], 'harvest_window_seconds' => (int)$rules['harvest_window_seconds'], 'cancel_refund' => false];
        if ($action === 'sow') {
            $terms['watering_schedule'] = CultivationSchedule::forSowing($rules);
            if ($rules['water_item_id'] !== null && ($cost = CultivationMulch::cost()) && $this->ownsPlot($user, $c)
                && $this->one('craft_item', ['code' => CultivationMulch::MATERIAL, 'active' => 1])) {
                $terms['watering_schedule']['mulch_fibre'] = $cost;
            }
        }
        $accepted = json_decode($rules['config_json'], true) ?: [];
        $terms += ['price_cr' => in_array($action, ['cancel', 'mulch'], true) ? '0.0000' : ($accepted['fees'][$action] ?? '0.0000'), 'payer_node_id' => (int)$c['bed']['garden_node_id']];
        if ($c['foreign'] && $c['shared']) {
            $terms['payer_node_id'] = (int)$this->one('world_membership', ['user_id'=>$user, 'world_id'=>$c['node']['root_id']])['starter_site_id'];
        }
        // The first watering used to be included in sowing. Splitting the UI must not add a fee.
        if ($action === 'water' && CultivationSchedule::step($cycle) === 1) $terms['price_cr'] = '0.0000';
        $terms['environment'] = $environment; $terms['event_loss_bps'] = $cycle['event_loss_bps'] ?? 0;
        $terms['weather_effects'] = $weather['effects'];
        if ($action === 'cancel') return $c + compact('rules', 'terms', 'revisions');
        $clock = $cycle ? CultivationClock::project($cycle, $rules, time()) : null;
        $terms['water_missed'] = $clock ? $clock['water_missed'] : false;
        if ($action === 'water' && !$clock['can_water']) throw new GameError('WATER_NOT_DUE', 'Полив пока не требуется.');
        if ($action === 'harvest' && $clock['state'] === 'expired') throw new GameError('CROP_EXPIRED', 'Урожай погиб. Уберите остатки и вскопайте грядку заново.');
        if ($action === 'harvest' && $clock['state'] !== 'ripe') throw new GameError('CROP_NOT_RIPE', 'Урожай ещё не созрел.');
        $required = [];
        if ($action === 'mulch') {
            $cost = CultivationMulch::available($cycle, $clock, $user);
            if (!$cost || !$this->ownsPlot($user, $c)) {
                throw new GameError('MULCH_UNAVAILABLE', 'Укрыть свой посев можно после первого полива до пропуска второго.', 409);
            }
            $fibre = $this->one('craft_item', ['code' => CultivationMulch::MATERIAL, 'active' => 1]);
            if (!$fibre) throw new GameError('CROP_RESOURCE_UNAVAILABLE', 'Волокно недоступно.');
            $required[(int)$fibre['id']] = $cost;
            $terms['replaced_watering'] = 2;
            $terms['mulch_fibre'] = $cost;
        }
        if ($action === 'sow') $required[(int)$rules['seed_item_id']] = (int)$rules['seed_quantity'];
        if ($action === 'water' && $rules['water_item_id'] !== null) $required[(int)$rules['water_item_id']] = (int)$rules['water_quantity'];
        $items = []; foreach ($required as $id => $quantity) $items[$id] = $this->resource($id);
        $output = $this->resource((int)$rules['yield_item_id']);
        $efficiency = $action === 'harvest' ? (new NightWorkEfficiency($this->db))->basisPoints($user) : 10000;
        $quantity = $action === 'harvest' ? max(1, intdiv((int)$rules['yield_quantity'] * $efficiency * ($clock['yield_factor_bps'] ?? 10000), 100000000)) : 0;
        $store = new CraftStorage($this->db); $inventory = new CanonicalInventory($store); $backpack = $inventory->backpack($user);
        if (!$backpack) throw new GameError('BACKPACK_UNAVAILABLE', 'Рюкзак ещё не подготовлен.');
        $source = (new StorageAccessPolicy($this->db))->storage($user, (int)$backpack['id'], true);
        $target = $source;
        $gardenId = (int)$c['bed']['garden_node_id'];
        if ($c['foreign'] && in_array($action, ['sow', 'harvest'], true)) {
            if ($action === 'sow' && !ExtractionStorage::local(Node::requireOne($gardenId))) {
                throw new GameError('EMPLOYER_STORAGE_REQUIRED', 'Для найма садовода нужен мини-склад огорода.');
            }
            if ($action === 'sow') {
                $yield = (int)$rules['yield_quantity'];
                $reserved = ExtractionStorage::nearest(Node::requireOne($gardenId), ['output'=>[$output['code']=>$yield]], true, true, true);
                $terms['crop_storage_id'] = (int)$reserved['id'];
                $terms['crop_slots'] = (int)ceil($yield / (int)$output['stack_size']);
            }
            $terms += (new GardenEmployment($this->db))->quote($gardenId, $output['code'],
                $action === 'sow' ? (int)$rules['yield_quantity'] : $quantity, $cycle);
        }
        if ($action === 'harvest') {
            if ($c['foreign'] || ($c['shared'] && !$c['contract'])) {
                $target = ExtractionStorage::nearest(Node::requireOne($gardenId), ['output' => [$output['code'] => $quantity]], true, true);
                $settings = json_decode($this->one('world_node', ['id' => $target['node_id']])['settings_json'] ?? '{}', true);
                if ($c['foreign'] && !$c['contract'] && ($settings['allow_sales'] ?? true) === true && in_array($output['kind'], ['material', 'product'], true)
                    && NpcMaintenance::salePrice(EconomyRuntime::current($this->db) ?? [], $output['code']) !== null) {
                    $terms['sale_node_id'] = (int)$target['node_id'];
                }
            } else {
                $target = GardenHarvest::provision($this->db, $gardenId, $user);
            }
        }
        $plan = $inventory->planCraft([$source], $target, $required, $items, $output, $quantity);
        $revisions['storage:' . $source['id']] = (int)$source['revision'];
        $revisions['storage:' . $target['id']] = (int)$target['revision']; $revisions['catalog'] = (int)$this->one('craft_meta', ['id' => 1])['revision'];
        $terms += ['work_efficiency_bps' => $efficiency, 'materials' => $plan['materials'], 'consume' => $plan['consume'], 'grant' => $plan['grant'], 'output' => ['item_id' => (int)$output['id'], 'quantity' => $quantity, 'storage_id' => (int)$target['id'], 'fits' => $plan['output_fits']]];
        return $c + compact('rules', 'terms', 'revisions', 'store', 'items', 'output', 'target', 'plan');
    }
    public function preview(int $user, string $action, array $input): array
    {
        if (!in_array($action, ['publish', 'withdraw', 'dig', 'sow', 'water', 'mulch', 'harvest', 'cancel'], true)) throw new GameError('INVALID_ACTION', 'Неизвестное действие.', 422);
        return (new CommandBus($this->db, $this->flags))->preview($user, 'world.crop.' . $action, $input, function () use ($user, $action, $input) { return $this->prepare($user, $action, $input); });
    }
    public function execute(int $user, string $action, array $input, string $key, string $quote, array $revisions): array
    {
        if (!in_array($action, ['publish', 'withdraw', 'dig', 'sow', 'water', 'mulch', 'harvest', 'cancel'], true)) throw new GameError('INVALID_ACTION', 'Неизвестное действие.', 422);
        $bus = new CommandBus($this->db, $this->flags);
        return $bus->execute($user, $key, 'world.crop.' . $action, $input, $quote, $revisions, fn($payload, $terms, $operation) =>
            $this->apply($user, $action, $payload, $operation, $terms));
    }

    public function tend(int $user, string $action, array $input, string $operation): void
    {
        if (!in_array($action, ['dig', 'sow', 'water', 'mulch', 'harvest', 'cancel'], true)) throw new \InvalidArgumentException('Unsupported farming action.');
        $this->apply($user, $action, $input, $operation);
    }

    private function apply(int $user, string $action, array $payload, string $operation, ?array $terms = null): array
    {
        if (!$this->db->getTransaction()) throw new \LogicException('A transaction is required.');
        $this->flags->requireFlag('world_write');
        $bus = new CommandBus($this->db, $this->flags);
        $p = $this->prepare($user, $action, $payload);
        // A retry returns the stored receipt before reaching this point. Automated tending
        // has its own travel transaction and never presents an interactive quote.
        if ($terms !== null && ($p['foreign'] ?? false) && $action !== 'cancel') {
            (new WorldPresence($this->db))->requireAt($user,(int)$payload['bed_id']);
        }
        $diary = $terms === null ? ['diary_user' => $user] : [];
        $gardener = $diary && in_array($action, ['dig', 'sow', 'harvest'], true)
            ? ['actor' => WorldActivity::actor($this->db, $user)] : [];
        $terms ??= $p['terms'];
        if (CanonicalJson::encode($p['terms']) !== CanonicalJson::encode($terms)) throw new GameError('CROP_CHANGED', 'Условия выращивания изменились. Повторите расчёт.');
        $now = time();
        if (isset($terms['price_cr'])) EconomyPayments::charge($this->db, $user, $terms['payer_node_id'], \common\modules\world\modules\economy\value\Money::parse($terms['price_cr']), (bool)($payload['top_up'] ?? false), $operation, 'Огород: ' . $action);
        if ($action === 'dig') {
            if (!$terms['tool']['available']) throw new GameError('SHOVEL_REQUIRED', 'Для вскапывания нужна исправная лопата в рюкзаке.');
            (new \common\modules\world\modules\craft\models\domain\EquipmentExposure($this->db))->use($terms['tool']['instance_id'], 1, 1, false);
            if ($p['foreign'] && $terms['worker_reward_cr'] !== '0.0000') {
                $accounts = (new \common\modules\world\modules\economy\models\domain\EconomyHierarchy($this->db))->accounts((int)$p['bed']['garden_node_id']);
                (new \common\modules\world\modules\economy\models\domain\BudgetDisbursement($this->db))->wage((int)$accounts['budget']['id'], $user,
                    \common\modules\world\modules\economy\value\Money::parse($terms['worker_reward_cr']), $operation, 'dig-' . $payload['bed_id'], 'Вскапывание грядки #' . $payload['bed_id']);
            }
            $this->db->createCommand()->update('world_bed', ['dug_at' => $now], ['node_id' => $payload['bed_id']])->execute();
            $this->db->createCommand()->update('world_node', ['revision' => new Expression('[[revision]]+1')], ['id' => $payload['bed_id']])->execute();
            EconomyRuntime::fact($this->db, $user, 'bed_dug', 1, $operation);
            $result = WorldChanges::affected([$payload['bed_id']], []);
            $bus->emit($operation, $user, 'world.crop.dig', $result + $gardener + ['activity' => WorldActivity::context($this->db, $payload['bed_id']) + $diary]);
            return $result;
        }
        if ($action === 'withdraw') {
            $this->db->createCommand()->update('world_crop_revision', ['status' => 'withdrawn'], ['id' => $terms['revision_id'], 'status' => 'published'])->execute();
            $this->db->createCommand()->update('world_registry', ['content_revision' => new Expression('[[content_revision]]+1')], ['id' => 1])->execute();
            $result = ['crop_id' => $terms['crop_id']] + WorldChanges::affected([]);
            $bus->emit($operation, $user, 'world.crop.withdrawn', $result); return $result;
        }
        if ($action === 'publish') {
            $crop = $this->one('world_crop', ['code' => $terms['code']]);
            if (!$crop) { $this->db->createCommand()->insert('world_crop', ['code' => $terms['code'], 'name' => $terms['name']])->execute(); $crop = ['id' => (int)$this->db->getLastInsertID()]; }
            else $this->db->createCommand()->update('world_crop', ['name' => $terms['name']], ['id' => $crop['id']])->execute();
            $this->db->createCommand()->update('world_crop_revision', ['status' => 'superseded'], ['crop_id' => $crop['id'], 'status' => 'published'])->execute();
            $values = array_intersect_key($terms, array_flip(['version', 'seed_item_id', 'yield_item_id', 'water_item_id', 'seed_quantity', 'yield_quantity', 'grow_seconds', 'water_quantity', 'water_interval_seconds', 'water_window_seconds', 'harvest_window_seconds']));
            $this->db->createCommand()->insert('world_crop_revision', $values + ['crop_id' => $crop['id'], 'status' => 'published', 'author_user_id' => $user, 'published_at' => $now, 'config_json' => CanonicalJson::encode(['reason' => $terms['reason'], 'operation_id' => $operation])])->execute();
            $result = ['crop_id' => (int)$crop['id'], 'crop_revision_id' => (int)$this->db->getLastInsertID()] + WorldChanges::affected([]);
            $this->db->createCommand()->update('world_registry', ['content_revision' => new Expression('[[content_revision]]+1')], ['id' => 1])->execute();
        } else {
            if ($action !== 'cancel') { $p['store']->operationId = $operation; (new CanonicalInventory($p['store']))->applyCraft((int)$p['target']['owner_user_id'], $p['plan'], $p['target'], $p['items'], $p['output'], 'cultivation.' . $action); }
            if ($action === 'harvest') {
                $price = $p['shared'] && !$p['contract'] ? NpcMaintenance::salePrice(EconomyRuntime::current($this->db) ?? [], $p['output']['code']) : null;
                (new GardenHarvest($this->db, $this->flags))->recordHarvest($p['target'], $p['plan'], $operation, $price);
            }
            if ($action === 'sow' || $action === 'harvest') EconomyRuntime::fact($this->db, $user, $action === 'sow' ? 'carrot_sown' : 'carrot_harvested', 1, $operation);
            if ($action === 'sow') {
                if (isset($terms['harvest_reward_cr'])) {
                    $terms['harvest_commitment_id'] = (new GardenEmployment($this->db))->reserve($terms, $operation);
                }
                $this->db->createCommand()->insert('world_crop_cycle', ['bed_id' => $payload['bed_id'], 'owner_user_id' => $user, 'crop_revision_id' => $p['rules']['id'], 'operation_id' => $operation, 'status' => 'growing', 'planted_at' => $now, 'ready_at' => $now + (int)$p['rules']['grow_seconds'], 'water_due_at' => $p['rules']['water_item_id'] === null ? null : $now, 'terms_json' => CanonicalJson::encode($terms)])->execute();
                $cycleId = (int)$this->db->getLastInsertID();
                $this->db->createCommand()->update('world_bed', ['dug_at' => null], ['node_id' => $payload['bed_id']])->execute();
                $this->db->createCommand()->insert('world_bed_active_cycle', ['bed_id' => $payload['bed_id'], 'cycle_id' => $cycleId])->execute();
            } else {
                $cycleId = (int)$p['cycle']['id'];
                if ($action === 'mulch') {
                    // The old reader also treats a NULL due time as complete. Keep the accepted terms intact.
                    $values = ['water_due_at' => null];
                } elseif ($action === 'water') {
                    $values = ['water_missed' => (int)$terms['water_missed'], 'water_due_at' => CultivationSchedule::nextWatering($p['cycle'], $p['rules'])];
                }
                else {
                    (new GardenEmployment($this->db))->close($p['cycle'], $terms, $user, $operation);
                    $values = ['status' => $action === 'harvest' ? 'harvested' : 'cancelled', 'closed_at' => $now];
                    if ($this->db->createCommand()->delete('world_bed_active_cycle', ['bed_id' => $payload['bed_id'], 'cycle_id' => $cycleId])->execute() !== 1) throw new \RuntimeException('Crop guard changed.');
                    if ($action === 'harvest') $this->db->createCommand()->insert('world_harvest_result', ['cycle_id' => $cycleId, 'item_id' => $p['output']['id'], 'storage_id' => $p['target']['id'], 'operation_id' => $operation, 'quantity' => $terms['output']['quantity'], 'created_at' => $now])->execute();
                }
                if ($this->db->createCommand()->update('world_crop_cycle', $values + ['revision' => new Expression('[[revision]]+1')], ['id' => $cycleId, 'closed_at' => null, 'revision' => $p['cycle']['revision']])->execute() !== 1) throw new \RuntimeException('Crop cycle changed.');
            }
            $this->db->createCommand()->insert('world_crop_action', ['cycle_id' => $cycleId, 'operation_id' => $operation, 'kind' => $action, 'quantity' => $action === 'harvest' ? $terms['output']['quantity'] : ($terms['mulch_fibre'] ?? 0), 'created_at' => $now])->execute();
            if ($this->db->createCommand()->update('world_node', ['revision' => new Expression('[[revision]]+1')], ['id' => $payload['bed_id']])->execute() !== 1) throw new \RuntimeException('Bed revision update failed.');
            $result = ['cycle_id' => $cycleId] + WorldChanges::affected(
                [$payload['bed_id'], (int)$p['bed']['garden_node_id']],
                $action === 'cancel' ? [] : [(int)$p['target']['id']]
            );
        }
        $event = $result + $gardener;
        if ($action === 'sow' || $action === 'harvest') $event['activity'] = WorldActivity::context($this->db, $payload['bed_id']) + $diary;
        $bus->emit($operation, $user, $action === 'harvest' ? 'world.crop.harvested' : 'world.crop.' . $action, $event);
        return $result;
    }
}
