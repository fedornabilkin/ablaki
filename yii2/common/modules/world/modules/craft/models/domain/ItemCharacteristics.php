<?php
namespace common\modules\world\modules\craft\models\domain;

use yii\db\Connection;


/** Public item properties; ownership and command identifiers are handled separately. */
class ItemCharacteristics
{
    public static function batch(Connection $db, array $definitions): array
    {
        return self::describe($definitions, ItemProfile::batch($db, $definitions));
    }

    public static function describe(array $definitions, array $profiles): array
    {
        $kinds = ['material' => 'Материал', 'tool' => 'Инструмент', 'station' => 'Станция', 'furniture' => 'Мебель', 'product' => 'Изделие', 'consumable' => 'Расходный предмет'];
        $result = [];
        foreach ($definitions as $item) {
            $profile = $profiles[$item['id']];
            $properties = [['label' => 'Тип', 'value' => $profile->chest ? 'Сундук' : ($profile->exposures !== null ? 'Предмет обстановки' : ($kinds[$profile->kind] ?? 'Предмет'))]];
            if ($profile->station !== null) $properties[] = ['label' => 'Станция', 'value' => $profile->station];
            if ($profile->lodging) $properties[] = ['label' => 'Ночлег', 'value' => 'Позволяет оборудовать место для сна'];
            if (!empty($item['stack_size'])) $properties[] = ['label' => 'В одной ячейке', 'value' => (string)$item['stack_size']];
            $rarities = ['common' => 'Обычная', 'uncommon' => 'Необычная', 'rare' => 'Редкая', 'epic' => 'Эпическая', 'legendary' => 'Легендарная'];
            if (!empty($item['rarity'])) $properties[] = ['label' => 'Редкость', 'value' => $rarities[$item['rarity']] ?? (string)$item['rarity']];
            $result[$item['id']] = $properties;
        }
        return $result;
    }
}
