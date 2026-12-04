<?php
namespace common\modules\world\models\domain;

use common\modules\world\domain\ConstructionTime;
use common\modules\world\modules\craft\models\domain\{CanonicalInventory, CraftStorage};
use yii\db\{Connection, Expression, Query};

final class BuilderElixir
{
    /** Called under the catalog lock, after the alchemy ingredients have been seeded. */
    public static function seed(Connection $db): void
    {
        $items = (new Query())->select(['id', 'code'])->from('craft_item')
            ->where(['code' => [ConstructionTime::ELIXIR, 'classic-bottle', 'world-magic-herb']])->indexBy('code')->all($db);
        $category = (new Query())->select('id')->from('craft_category')->where(['code' => 'classic-alchemy'])->scalar($db);
        $id = $items[ConstructionTime::ELIXIR]['id'] ?? null;
        $changed = false;
        if (!$id) {
            $name = 'Особый эликсир строителя';
            $db->createCommand()->insert('craft_item', ['code' => ConstructionTime::ELIXIR, 'name' => $name, 'label' => $name,
                'description' => 'Одна доза ускоряет установку стоянки в 66⅔ раза.', 'category_id' => $category, 'kind' => 'consumable',
                'rarity' => 'rare', 'icon' => 'hammer', 'stack_size' => 100, 'destroyable' => 1, 'use_xp' => 0,
                'gather_quantity' => 0, 'active' => 1, 'storage_kind' => 'none'])->execute();
            $id = $db->getLastInsertID();
            $changed = true;
        }
        if (!(new Query())->from('craft_recipe')->where(['code' => ConstructionTime::ELIXIR])->exists($db)) {
            $db->createCommand()->insert('craft_recipe', ['code' => ConstructionTime::ELIXIR, 'name' => 'Создать: Особый эликсир строителя',
                'category_id' => $category, 'item_id' => $id, 'description' => 'Для ускоренной установки стоянки.',
                'output_quantity' => 1, 'cost_credits' => 1000, 'experience' => 20, 'min_level' => 1, 'active' => 1])->execute();
            $recipe = $db->getLastInsertID();
            foreach (['classic-bottle' => 1, 'world-magic-herb' => 3] as $code => $quantity) {
                // The original alchemy seed also recognized ingredients by their historical names.
                $legacyName = $code === 'classic-bottle' ? 'Бутылка' : 'Волшебные травы';
                $ingredient = $items[$code]['id'] ?? (new Query())->select('id')->from('craft_item')->where(['name' => $legacyName])->scalar($db);
                if (!$ingredient) throw new \RuntimeException('Missing builder elixir ingredient: ' . $code);
                $db->createCommand()->insert('craft_recipe_item', ['recipe_id' => $recipe, 'item_id' => $ingredient, 'item_quantity' => $quantity])->execute();
            }
            $changed = true;
        }
        if ($changed) $db->createCommand()->update('craft_meta', ['revision' => new Expression('[[revision]]+1')], ['id' => 1])->execute();
    }

    /** Consume only an available dose in the builder's backpack, in the build transaction. */
    public static function consume(Connection $db, int $user, string $operation): bool
    {
        return self::backpackDose($db, $user, $operation);
    }

    public static function available(Connection $db, int $user): bool
    {
        return self::backpackDose($db, $user, null);
    }

    private static function backpackDose(Connection $db, int $user, ?string $operation): bool
    {
        $store = new CraftStorage($db);
        $store->operationId = $operation;
        $item = (new Query())->from('craft_item')->where(['code' => ConstructionTime::ELIXIR, 'active' => 1])->one($db);
        if (!$item) return false;
        $id = (int)$item['id'];
        if (!$store->isCanonical()) {
            if (($store->quantities($user)[$id] ?? 0) < 1) return false;
            if ($operation !== null) $store->move($user, $item, -1);
            return true;
        }
        $inventory = new CanonicalInventory($store);
        $backpack = $inventory->backpack($user);
        if (!$backpack) return false;
        $plan = $inventory->planCraft([$backpack], $backpack, [$id => 1], [$id => $item], $item, 0);
        if (!$plan['materials'][0]['available']) return false;
        if ($operation !== null) $inventory->applyCraft($user, $plan, $backpack, [$id => $item], $item, 'construction.elixir');
        return true;
    }
}
