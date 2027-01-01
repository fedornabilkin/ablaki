<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\Node;
use common\modules\world\modules\economy\models\domain\{EconomyHierarchy, TreasuryLedger, WalletSchema};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\{GameError, Locks};
use yii\db\{Connection, Query};

final class NpcCanteen
{
    public const DISH = 'world-cooked-carrot';

    /** Reuse a public field kitchen belonging to the configured bot at its camp. */
    public static function place(Connection $db): ?array
    {
        if (!$db->schema->getTableSchema('world_npc_policy')) return null;
        return (new Query())->select('n.*')->from(['n' => 'world_node'])
            ->innerJoin(['p' => 'world_npc_policy'], 'p.site_node_id=n.parent_id AND p.bot_user_id=n.owner_user_id AND p.world_id=n.root_id')
            ->innerJoin(['r' => 'world_registry'], 'r.active_world_id=p.world_id')
            ->innerJoin(['u' => 'user'], 'u.id=p.bot_user_id')
            ->innerJoin(['t' => 'world_template'], 't.id=n.template_id')
            ->where(['r.id' => 1, 'p.enabled' => 1, 'u.username' => 'bot', 't.code' => 'field-kitchen', 'n.status' => 'active'])
            ->andWhere(['n.id' => Node::visibleTo(0)->select('id')])->orderBy('n.id')->one($db) ?: null;
    }

    /** One prepared serving, eaten at the counter. Its price follows the published food catalog. */
    public static function catalog(Connection $db, int $node): ?array
    {
        $place = self::place($db);
        if (!$place || (int)$place['id'] !== $node || !NodeAvailability::activePath($db, $node) || !WalletSchema::ready($db)) return null;
        $dish = EconomyRuntime::current($db)['profile']['items'][self::DISH] ?? null;
        if (empty($dish['restore_health']) || !isset($dish['sale_price_cr'])) return null;
        $price = Money::parse($dish['sale_price_cr']);
        if ($price->isZero() || $price->isNegative() || !(new Query())->from('craft_item')->where(['code' => self::DISH, 'kind' => 'consumable', 'active' => 1])->exists($db)) return null;
        $rule = (new EconomyHierarchy($db))->current($node);
        if (!$rule || $rule['status'] !== 'published' || !$rule['loss_policy']) return null;
        return ['code' => self::DISH, 'name' => $dish['name'], 'unit_price' => $price->decimal(), 'restore_hp' => (int)$dish['restore_health']];
    }

    public static function menu(Connection $db, int $node, ?int $buyer = null): array
    {
        $offer = self::catalog($db,$node);
        $supply = new CanteenSupply($db);
        if (!$offer || !$supply->ready()) return ['offer'=>$offer];
        $place = self::place($db);
        $stock = $supply->stock($place);
        $own = $buyer === (int)$place['owner_user_id'];
        return ['offer'=>$stock['available'] && !$own ? $offer : null, 'servings'=>$stock + ['own'=>$own]];
    }

    public static function offer(Connection $db, int $node): ?array
    {
        return self::menu($db,$node)['offer'];
    }

    /** Called under the food command's player and registry locks. */
    public static function pay(Connection $db, int $user, array $meal, string $code, array $purchase, string $operation): ?array
    {
        $offer = $meal['offer'];
        if (!$offer || $offer['code'] !== $code || $offer['unit_price'] !== $purchase['unit_price'] || $meal['meal']['current']['starts_at'] !== $purchase['starts_at']) {
            throw new GameError('MEAL_OFFER_CHANGED', 'Предложение столовой изменилось. Обновите меню.', 409);
        }
        $price = Money::parse($offer['unit_price']);
        $balance = (new Query())->select('credit')->from('persone')->where(['user_id' => $user])->scalar($db);
        $share=$purchase['share']??'0.0000';
        $short=$balance===false || Money::parse((string)$balance)->compare($price)<0;
        if (!$short && $share!=='0.0000') throw new GameError('AID_CHANGED','Обновите сумму к оплате.',409);
        $node = $meal['node_id'];
        $place = self::place($db);
        if (!$place || (int)$place['id'] !== $node || (int)$place['owner_user_id'] === $user) {
            throw new GameError('MEAL_OFFER_CHANGED','Нельзя купить собственную порцию.',409);
        }
        $supply = new CanteenSupply($db);
        $budget = static fn() => (new EconomyHierarchy($db))->accounts($node)['budget'] ?? null;
        $before = $supply->ready() ? $budget() : null;
        $purpose='Питание в столовой — '.$offer['name'];
        if ($short) {
            $aid=$supply->ready() && ($share!=='0.0000' || !empty($purchase['automatic'])) ? DistrictAid::open($db,$user,$node) : null;
            if (!$aid) throw new GameError('INSUFFICIENT_CREDIT','На порцию не хватает кредитов.',409);
            $service=new AidService($aid,true);
            if (!empty($purchase['automatic'])) $share=$service->quote('meal',$offer['unit_price'])['share'];
            $grant=$service->settle($node,'meal',(string)$purchase['starts_at'],$operation,$offer['unit_price'],$share,$purpose);
            $item=(int)(new Query())->from('craft_item')->where(['code'=>$code,'active'=>1])->select('id')->scalar($db);
            return $supply->take($place,$item,$operation,$grant['transfer'],$price,Money::parse('0'))
                +['personal'=>$grant['personal'],'share'=>$grant['share']];
        }
        $transfer=(new TreasuryLedger($db))->receivePersonalPayment($user,$node,$price,$operation,$purpose,'meal_purchase');
        if (!$supply->ready()) return null;
        $after = $budget();
        $net = Money::parse('0');
        if ($before && $after && $before['id'] === $after['id']) {
            $delta = Money::parse((string)$after['amount'])->subtract(Money::parse((string)$before['amount']));
            if (!$delta->isNegative()) $net = $delta->compare($price) > 0 ? $price : $delta;
        }
        $item = (int)(new Query())->select('id')->from('craft_item')->where(['code'=>$code,'active'=>1])->scalar($db);
        return $supply->take($place,$item,$operation,$transfer,$price,$net);
    }

    public static function announce(Connection $db): void
    {
        $place = self::place($db);
        if (!$place) return;
        $node = (int)$place['id'];
        $window = WorldFood::mealWindow(null, $db)['current'];
        if (!$window) return;
        // A durable operation per serving period also survives outbox pruning.
        $operation = substr(hash('sha256', 'canteen/' . $node . '/' . $window['starts_at']), 0, 32);
        $recorded = (new Query())->from('game_operation')->where(['id' => $operation]);
        if ($recorded->exists($db)) return;
        $db->transaction(static function () use ($db, $node, $window, $operation, $recorded, $place) {
            (new Locks($db))->row('world_registry', ['id' => 1]);
            if ($recorded->exists($db) || WorldFood::mealWindow(null, $db)['current'] !== $window) return;
            $offer = self::offer($db, $node);
            if (!$offer) return;
            $db->createCommand()->insert('game_operation', ['id' => $operation, 'user_id' => $place['owner_user_id'],
                'type' => 'world.canteen.serving', 'created_at' => time()] + EconomyRuntime::operationContext($db, ['node_id' => $node]))->execute();
            WorldActivity::record($db, $operation, null, $node, 'world.canteen.serving', [
                'meal_code' => $window['code'], 'starts_at' => $window['starts_at'], 'ends_at' => $window['ends_at'],
                'resource' => ['code' => $offer['code'], 'name' => $offer['name']], 'unit_price' => $offer['unit_price'],
            ]);
        });
    }
}
