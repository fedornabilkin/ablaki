<?php
namespace common\modules\world\modules\craft\models\domain;

/** Do not replace texts edited by the owner of an installed catalogue. */
final class ItemDescription
{
    public static function text(array $definition): string
    {
        $text = trim((string)($definition['description'] ?? ''));
        if (!in_array($text, ['', 'Материал или изделие мастерской.', 'Материал', 'Изделие мастерской',
            'Ресурс выращивания. Источник приобретения и тариф настраиваются отдельно.'], true)) return $text;
        static $defaults;
        $defaults ??= require dirname(__DIR__, 2) . '/data/item-descriptions.php';
        return $defaults[$definition['code'] ?? ''] ?? '';
    }
}
