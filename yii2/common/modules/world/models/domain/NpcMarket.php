<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\WorldTime;
use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage, ProductionReservations, StorageAccessPolicy};
use common\modules\world\modules\economy\models\domain\FinanceReadSnapshot;
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

/** A city counter backed by the bot's real stock and finite personal wallet. */
final class NpcMarket
{
    public function __construct(private readonly Connection $db) {}

    /** The inventory location links the historic market record to its physical building. */
    public static function locations(bool $openOnly = false): Query
    {
        $query = (new Query())->select(['m.*', 'node_id' => 'n.id'])->from(['m' => 'world_npc_market'])
            ->innerJoin(['s' => 'craft_storage'], 's.id=m.storage_id AND s.owner_user_id=m.bot_user_id')
            ->innerJoin(['n' => 'world_node'], 'n.id=s.node_id AND n.parent_id=m.city_id AND n.owner_user_id=m.bot_user_id')
            ->andWhere(['n.node_type' => 'BUILDING', 'n.building_kind' => 'market']);
        if ($openOnly) {
            $query->innerJoin(['c' => 'world_node'], 'c.id=m.city_id AND c.owner_user_id=m.bot_user_id')
                ->innerJoin(['p' => 'world_npc_policy'], 'p.city_node_id=c.id AND p.bot_user_id=m.bot_user_id AND p.world_id=n.root_id')
                ->innerJoin(['r' => 'world_registry'], 'r.active_world_id=p.world_id')
                ->andWhere(['r.id' => 1, 'p.enabled' => 1, 'c.node_type' => 'SETTLEMENT', 'c.status' => 'active',
                    's.kind' => 'stockpile', 's.status' => 'active', 'n.status' => 'active', 'n.operational_status' => 'active']);
        }
        return $query;
    }

    public static function at(int $id, bool $openOnly = false): Query
    {
        // The city ID remains a supported alias for old clients and in-flight command retries.
        return self::locations($openOnly)->andWhere(['or', ['n.id' => $id], ['m.city_id' => $id]]);
    }

    /** Only the designated public depot in the policy city can share the city's settlement. */
    public static function depot(Connection $db, int $id): ?array
    {
        $row = NpcInfrastructure::saleStorages()
            ->select(['depot'=>'s.id','n.settings_json','p.city_node_id','p.bot_user_id'])
            ->innerJoin(['branch'=>'world_node_closure'], 'branch.descendant_id=n.id AND branch.ancestor_id=p.city_node_id')
            ->andWhere(['n.id'=>$id,'n.code'=>'npc-bot-warehouse','n.building_kind'=>'warehouse',
                'n.operational_status'=>'active','n.visibility'=>'public'])->one($db);
        if (!$row || (json_decode($row['settings_json'] ?? '', true)['allow_sales'] ?? false) !== true) return null;
        $market = self::locations(true)->andWhere(['m.city_id'=>$row['city_node_id'],'m.bot_user_id'=>$row['bot_user_id']])->one($db);
        return $market ? array_replace($market, ['storage_id'=>$row['depot'], 'node_id'=>$id, 'depot'=>true, 'last_restock_at'=>null]) : null;
    }

    public static function counter(Connection $db, int $id): ?array
    {
        return self::at($id, true)->one($db) ?: self::depot($db, $id);
    }

    private function context(int $id, int $user): array
    {
        EconomyRuntime::requireAccess($this->db, $user);
        $revision = EconomyRuntime::current($this->db);
        $market = $this->db->getTableSchema('world_npc_market') ? self::counter($this->db, $id) : null;
        if ($market) (new WorldQuery($this->db, new WorldAccessPolicy($user)))->record((int)$market['node_id']);
        if (!$market || !isset($revision['raw_profile']['market']) || !NodeAvailability::activePath($this->db, (int)$market['node_id'])) {
            throw new GameError('MARKET_UNAVAILABLE', 'Городской рынок сейчас недоступен.', 409);
        }
        $policy = $revision['raw_profile']['market'];
        if (!empty($market['depot'])) $policy['delivery_bps'] = 0;
        return [$market, $revision, $policy];
    }

    /** Only priced packets actually posted to the policy depot. No city restock or buyback. */
    private function postedSeeds(array $market, array $revision): array
    {
        if (empty($market['depot']) || ($revision['profile']['crop']['seed'] ?? null) !== 'world-carrot-seed'
            || !$this->db->getTableSchema('world_harvest_lot')) return [];
        return array_fill_keys((new Query())->select('i.id')->from(['i'=>'craft_inventory'])
            ->innerJoin(['l'=>'world_harvest_lot'], 'l.inventory_id=i.id')
            ->innerJoin(['d'=>'craft_item'], 'd.id=i.item_id')
            ->where(['i.storage_id'=>$market['storage_id'], 'i.user_id'=>$market['bot_user_id'], 'd.code'=>'world-carrot-seed'])
            ->andWhere(['>', 'l.price', 0])->andWhere(['>', 'i.item_quantity', 0])->column($this->db), true);
    }

    public function catalogue(array $revision, bool $includeSeed = false): array
    {
        $codes = EconomyRuntime::rawCodes($this->db);
        if ($includeSeed) $codes[] = 'world-carrot-seed';
        $rows = (new Query())->select(['i.*', 'category' => 'c.code'])->from(['i' => 'craft_item'])
            ->innerJoin(['c' => 'craft_category'], 'c.id=i.category_id')
            ->where(['i.active' => 1, 'i.kind' => 'material', 'i.storage_kind' => 'none', 'i.code' => $codes])->indexBy('id')->all($this->db);
        return array_filter($rows, static fn(array $item): bool => isset($revision['profile']['items'][$item['code']]['reference_price_cr'])
            && Money::parse($revision['profile']['items'][$item['code']]['reference_price_cr'])->compare(Money::parse('0')) > 0);
    }

    /** Only called for a verified public map. No inventory keys, user quotas or wallet. */
    public function showcase(int $id): array
    {
        $revision = EconomyRuntime::current($this->db);
        $market = isset($revision['raw_profile']['market']) && $this->db->getTableSchema('world_npc_market')
            ? self::locations(true)->andWhere(['n.id' => $id])->one($this->db) : null;
        if (!$market || !NodeAvailability::activePath($this->db, $id)) throw new GameError('MARKET_UNAVAILABLE', 'Рынок закрыт.', 404);
        $items = $this->catalogue($revision);
        $rows = (new Query())->from('craft_inventory')->where(['storage_id'=>$market['storage_id'],
            'user_id'=>$market['bot_user_id'], 'item_id'=>array_keys($items)])->andWhere(['>', 'item_quantity', 0])->all($this->db);
        $reserved = $this->reserved($rows);
        $goods = [];
        foreach ($rows as $row) {
            $quantity = (int)$row['item_quantity'] - ($reserved[$row['id']] ?? 0);
            if ($quantity < 1) continue;
            $item = $items[$row['item_id']];
            $code = $item['code'];
            $goods[$code] = ['category'=>$item['category'], 'item_code'=>$code, 'name'=>$item['name'],
                'quantity'=>($goods[$code]['quantity'] ?? 0) + $quantity];
        }
        return ['items'=>array_values($goods), 'categories'=>array_values(array_unique(array_column($items, 'category')))];
    }

    private function reserved(array $rows): array
    {
        if (!$rows || !(new ProductionReservations($this->db))->installed()) return [];
        return (new Query())->from('inventory_reservation')->select(['volume'=>'SUM(quantity)', 'inventory_id'])
            ->where(['inventory_id'=>array_column($rows,'id'), 'released_at'=>null])
            ->groupBy('inventory_id')->indexBy('inventory_id')->column($this->db);
    }

    public function listing(int $id, int $user): array
    {
        return (new FinanceReadSnapshot($this->db))->run(function () use ($id, $user) {
            [$market, $revision, $policy] = $this->context($id, $user);
            $posted = $this->postedSeeds($market, $revision);
            $items = $this->catalogue($revision, (bool)$posted); $stock = $backpack = [];
            $pack = (new CanonicalInventory(new CraftStorage($this->db)))->backpack($user);
            $storages = [(int)$market['storage_id']]; if ($pack) $storages[] = (int)$pack['id'];
            $rows = (new Query())->from('craft_inventory')->where(['storage_id' => $storages, 'item_id' => array_keys($items)])->andWhere(['>', 'item_quantity', 0])->orderBy('id')->all($this->db);
            $reserved = $this->reserved($rows);
            foreach ($rows as $row) {
                if ((int)$row['user_id'] !== ((int)$row['storage_id'] === (int)$market['storage_id'] ? (int)$market['bot_user_id'] : $user)) continue;
                if ((int)$row['storage_id'] !== (int)$market['storage_id'] && ((int)$row['slot'] > (int)$pack['capacity'] || (int)$row['slot'] < 1)) continue;
                $available = (int)$row['item_quantity'] - ($reserved[$row['id']] ?? 0);
                if ($available < 1) continue;
                $item = $items[$row['item_id']];
                if ($item['code'] === 'world-carrot-seed' && !isset($posted[$row['id']])) continue;
                $dto = ['inventory_id' => (int)$row['id'], 'item_id' => (int)$item['id'], 'category' => $item['category'], 'revision' => (int)$row['revision']]
                    + ResourceView::stock($item, $available)
                    + ['prices' => MarketPricing::unit($revision['profile']['items'][$item['code']]['reference_price_cr'], $policy)];
                if ((int)$row['storage_id'] === (int)$market['storage_id']) $stock[] = $dto; else $backpack[] = $dto;
            }
            $wallet = Money::parse((string)(new Query())->select('credit')->from('persone')->where(['user_id' => $market['bot_user_id']])->scalar($this->db));
            $reserve = Money::parse($policy['bot_reserve_cr']);
            return ['categories' => array_values(array_unique(array_column($items, 'category'))), 'market' => ['direct' => !empty($market['depot']), 'city_id' => (int)$market['city_id'], 'node_id' => (int)$market['node_id'], 'profile_version' => $revision['version'], 'max_quantity' => $policy['max_quantity'],
                'next_delivery_at' => $market['last_restock_at'] ? (int)$market['last_restock_at'] + $policy['refill_seconds'] : 0,
                'buyback_available_cr' => ($wallet->compare($reserve) > 0 ? $wallet->subtract($reserve) : Money::parse('0'))->decimal(),
                'fees' => array_intersect_key($policy, array_flip(['delivery_bps', 'city_bps', 'owner_bps', 'sell_burn_bps']))],
                'buy' => ['items' => $stock, 'limits' => $this->purchaseUsage($user, $policy)],
                'sell' => ['items' => $backpack, 'limits' => EconomyQuota::state($this->db, $user, 'sales_daily')]];
        });
    }

    private function purchaseUsage(int $user, array $policy): array
    {
        $window = WorldTime::dayWindow($this->db, time()); $spent = Money::parse('0');
        $rows = (new Query())->from('world_market_trade')->where(['user_id' => $user, 'direction' => 'buy'])->andWhere(['>=', 'created_at', $window['start']])->all($this->db);
        foreach ($rows as $row) $spent = $spent->add(Money::parse((string)$row['total_cr']));
        return ['remaining' => max(0, $policy['buy_daily_operations'] - count($rows)), 'spent_cr' => $spent->decimal(), 'maximum_cr' => $policy['buy_daily_cr'], 'resets_at' => $window['end']];
    }

    /** Caller uses Command::run: catalogue, all wallet owners and registry are already locked. */
    public function trade(int $user, array $input, string $operation): array
    {
        if (!$this->db->getTransaction()) throw new \LogicException('Market trade requires a locked transaction.');
        [$market, $revision, $policy] = $this->context($input['city_id'], $user);
        $node = (int)$market['node_id'];
        if ((new WorldPresence($this->db))->current($user)['node_id'] !== $node) {
            throw new GameError('MARKET_VISIT_REQUIRED', !empty($market['depot']) ? 'Для сделки дойдите до склада.' : 'Для сделки дойдите до городского рынка.', 409, ['node_id' => $node]);
        }
        $direction = $input['direction']; $quantity = $input['quantity'];
        if (!in_array($direction, ['buy', 'sell'], true) || !is_int($quantity) || $quantity < 1 || $quantity > $policy['max_quantity'] || $user === (int)$market['bot_user_id']) throw new GameError('INVALID_TRADE', 'Проверьте направление и количество сделки.', 422);
        $row = (new Query())->from('craft_inventory')->where(['id' => $input['inventory_id']])->one($this->db);
        $posted = $direction === 'buy' && $row && isset($this->postedSeeds($market, $revision)[$row['id']]);
        $item = $row ? ($this->catalogue($revision, $posted)[$row['item_id']] ?? null) : null;
        if (!$item || ((!empty($market['depot']) || isset($input['stock_revision']))
            && (($input['stock_revision'] ?? null) !== (int)$row['revision'] || ($input['item_id'] ?? null) !== (int)$row['item_id'])))
            throw new GameError('MARKET_STOCK_CHANGED', 'Этот ресурс больше недоступен.', 409);
        $prices = MarketPricing::unit($revision['profile']['items'][$item['code']]['reference_price_cr'], $policy);
        $unit = $prices[$direction . '_cr']; $total = Money::parse($unit)->multiply($quantity);
        if ($input['profile_version'] !== $revision['version'] || $input['unit_price_cr'] !== $unit) throw new GameError('MARKET_PRICE_CHANGED', 'Цены изменились. Обновите рынок и подтвердите сумму.', 409);
        $store = new CraftStorage($this->db); $store->operationId = $operation;
        $inventory = new CanonicalInventory($store); $access = new StorageAccessPolicy($this->db);
        $bot = (int)$market['bot_user_id'];
        if ($direction === 'buy') {
            if ((int)$row['storage_id'] !== (int)$market['storage_id'] || (int)$row['user_id'] !== $bot) throw new GameError('INVALID_STOCK', 'Выберите ячейку рынка.', 422);
            $usage = $this->purchaseUsage($user, $policy);
            if (!$usage['remaining'] || Money::parse($usage['spent_cr'])->add($total)->compare(Money::parse($policy['buy_daily_cr'])) > 0) throw new GameError('MARKET_QUOTA_EXHAUSTED', 'Дневной лимит покупок исчерпан.', 409);
            $target = $inventory->backpack($user);
            if (!$target) throw new GameError('BACKPACK_UNAVAILABLE', 'Сначала получите рюкзак в мире.', 409);
            $target = $access->storage($user, (int)$target['id'], true);
            $recipient = $user;
        } else {
            $inventory->inspectOrderDelivery($user, (int)$row['id'], (int)$item['id'], $quantity);
            $gross = Money::parse($prices['bid_cr'])->multiply($quantity);
            $wallet = Money::parse((string)(new Query())->select('credit')->from('persone')->where(['user_id' => $bot])->scalar($this->db));
            if ($wallet->subtract($gross)->compare(Money::parse($policy['bot_reserve_cr'])) < 0) throw new GameError('MARKET_FUNDS_LOW', 'Резерв выкупа исчерпан. Средства вернутся после покупок других игроков.', 409);
            EconomyQuota::consume($this->db, $user, 'sales_daily', 1, $operation, $gross->decimal());
            $target = $access->storage($bot, (int)$market['storage_id'], true); $recipient = $bot;
        }
        $plan = $inventory->planCraft([], $target, [], [], $item, $quantity);
        if (!$plan['output_fits']) throw new GameError('MARKET_STORAGE_FULL', $direction === 'buy' ? 'Освободите место в рюкзаке.' : 'Склад рынка заполнен.', 409);
        if ($direction === 'buy') $inventory->consumeHarvest($bot, (int)$row['id'], $quantity, 'harvest.sold');
        else $inventory->consumeMarket($user, (int)$row['id'], (int)$item['id'], $quantity);
        $inventory->applyCraft($recipient, $plan, $target, [], $item, 'market');
        $burn = (new MarketSettlement($this->db))->settle($market, $user, $direction, $prices, $quantity, $operation);
        $this->db->createCommand()->insert('world_market_trade', ['market_id' => $market['id'], 'user_id' => $user, 'direction' => $direction,
            'item_id' => $item['id'], 'quantity' => $quantity, 'unit_price_cr' => $unit, 'total_cr' => $total->decimal(), 'burned_cr' => $burn->decimal(),
            'operation_id' => $operation, 'profile_id' => $revision['id'], 'created_at' => time()])->execute();
        $name = (new Query())->select('username')->from('user')->where(['id' => $user])->scalar($this->db);
        WorldActivity::record($this->db, $operation, $user, $node, $direction === 'buy' ? 'world.market.bought' : 'world.market.sold', [
            'actor' => ['id' => $user, 'name' => $name], 'items' => [['code' => $item['code'], 'name' => $item['name'], 'quantity' => $quantity]],
        ]);
        return ['trade' => ['direction' => $direction, 'quantity' => $quantity, 'total_cr' => $total->decimal(), 'burned_cr' => $burn->decimal()]] + WorldChanges::affected([$node, (int)$market['city_id']]);
    }
}
