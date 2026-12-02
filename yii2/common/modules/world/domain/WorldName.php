<?php
namespace common\modules\world\domain;

use common\modules\world\support\GameError;

final class WorldName
{
    public const MAX_LENGTH = 24;

    /** An empty value requests the template name followed by the object's ID. */
    public static function normalize(mixed $value): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            throw self::invalid('Введите название текстом.');
        }
        $name = trim(preg_replace('/\p{Zs}+/u', ' ', $value), ' ');
        if ($name === '') return '';
        if (mb_strlen($name, 'UTF-8') > self::MAX_LENGTH) throw self::invalid('Название может содержать до 24 символов.');
        if (!preg_match("/\A[\p{L}\p{N}][\p{L}\p{M}\p{N}]*(?:[ '’-][\p{L}\p{N}][\p{L}\p{M}\p{N}]*)*\z/u", $name)) {
            throw self::invalid('Используйте буквы и цифры. Между словами допустимы пробел, дефис или апостроф.');
        }
        return $name;
    }

    private static function invalid(string $message): GameError
    {
        return new GameError('INVALID_WORLD_NAME', $message, 422, ['name' => [$message]]);
    }

    public static function automatic(string $base, int $id): string
    {
        $suffix = ' №' . $id;
        $base = trim($base);
        return rtrim(mb_substr($base === '' ? 'Объект' : $base, 0, 120 - mb_strlen($suffix, 'UTF-8'), 'UTF-8')) . $suffix;
    }
}
