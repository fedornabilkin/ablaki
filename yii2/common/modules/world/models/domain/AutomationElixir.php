<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftInventory, CraftStorage, ProductionReservations};
use common\modules\world\modules\economy\models\domain\{EconomyHierarchy, TreasuryLedger, WalletSchema};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

final class AutomationElixir
{
    public const CODE = 'world-automation-elixir';

    public static function stock(): Query
    {
        return (new Query())->from(['i' => 'craft_inventory'])->innerJoin(['s' => 'craft_storage'], 's.id=i.storage_id AND s.owner_user_id=i.user_id')
            ->innerJoin(['d' => 'craft_item'], 'd.id=i.item_id')->where(['s.status' => 'active', 's.kind' => 'backpack', 'd.active' => 1, 'd.code' => self::CODE])
            ->andWhere(['>', 'i.item_quantity', 0])->andWhere('i.slot BETWEEN 1 AND s.capacity');
    }

    public static function count(Connection $db, int $user): int
    {
        $limit = (new CraftInventory(new CraftStorage($db)))->capacity($user)['active_slots'];
        $reservations = new ProductionReservations($db); $quantity = 0;
        foreach (self::stock()->select('i.*')->andWhere(['i.user_id' => $user])->andWhere(['<=', 'i.slot', $limit])->all($db) as $row)
            $quantity += max(0, (int)$row['item_quantity'] - $reservations->quantity((int)$row['id']));
        return $quantity;
    }

    public static function move(Connection $db, int $user, int $amount, string $operation): void
    {
        $item = (new Query())->from('craft_item')->where(['active' => 1, 'code' => self::CODE])->one($db);
        if (!$item) throw new GameError('ELIXIR_UNAVAILABLE', 'Эликсир пока недоступен.', 409);
        $store = new CraftStorage($db); $store->operationId = $operation;
        (new CanonicalInventory($store))->change($user, $item, $amount);
    }

    public static function offer(Connection $db, int $node): ?array
    {
        $profile = EconomyRuntime::current($db)['profile'] ?? [];
        if ($node < 1 || !(new CraftStorage($db))->isCanonical() || empty($profile['automation']) || (int)(NpcCanteen::place($db)['id'] ?? 0) !== $node || !NodeAvailability::activePath($db, $node) || !WalletSchema::ready($db)) return null;
        $item = $profile['items'][self::CODE];
        if (!(new Query())->from('craft_item')->where(['active'=>1,'kind'=>'consumable','code'=>self::CODE])->exists($db)) return null;
        $rule = (new EconomyHierarchy($db))->current($node);
        if (!$rule || $rule['status'] !== 'published' || !$rule['loss_policy']) return null;
        return ['unit_price' => $item['reference_price_cr'], 'dose_seconds' => $profile['automation']['dose_seconds']];
    }

    public static function buy(Connection $db, int $user, int $node, string $price, string $operation): array
    {
        $offer = self::offer($db, $node);
        if (!$offer || $price !== $offer['unit_price']) throw new GameError('ELIXIR_OFFER_CHANGED', 'Обновите предложение бота.', 409);
        $amount = Money::parse($price);
        $wallet = (new Query())->select('credit')->from('persone')->where(['user_id' => $user])->scalar($db);
        if ($wallet === false || Money::parse((string)$wallet)->compare($amount) < 0) throw new GameError('INSUFFICIENT_CREDIT', 'Не хватает кредитов на эликсир.', 409);
        self::move($db, $user, 1, $operation);
        (new TreasuryLedger($db))->receivePersonalPayment($user, $node, $amount, $operation, 'Эликсир самостоятельности', 'elixir_purchase');
        return ['paid_cr' => $price, 'quantity' => 1] + WorldChanges::affected([$node]);
    }
}
