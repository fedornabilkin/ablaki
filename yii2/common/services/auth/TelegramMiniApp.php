<?php
namespace common\services\auth;

use yii\web\GoneHttpException;
use yii\web\ServiceUnavailableHttpException;
use yii\web\UnauthorizedHttpException;

/** https://core.telegram.org/bots/webapps#validating-data-for-third-party-use */
final class TelegramMiniApp
{
    private const TELEGRAM = 'e7bf03a2fa4602af4580703d88dda5bb59f32ed8b02a56c187fe7d34caed242d';

    public function __construct(private readonly string $publicKey = self::TELEGRAM) {}

    public function verify(#[\SensitiveParameter] string $raw, string $bot, int $now): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached') || !preg_match('/^[1-9][0-9]{0,15}$/D', $bot)) {
            throw new ServiceUnavailableHttpException('Вход через мини-приложение недоступен.');
        }
        $invalid = static fn() => new UnauthorizedHttpException('Откройте Аблакин заново из меню бота.');
        if (!$raw || strlen($raw) > 16384 || preg_match('/%(?![0-9a-fA-F]{2})/', $raw)) throw $invalid();
        $fields = [];
        foreach (explode('&', $raw) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) !== 2) throw $invalid();
            $key = urldecode($pair[0]);
            $value = urldecode($pair[1]);
            if (!preg_match('/^[a-z][a-z0-9_]*$/D', $key) || isset($fields[$key])
                || strpbrk($value, "\r\n\0") !== false) throw $invalid();
            $fields[$key] = $value;
        }
        $signature = $fields['signature'] ?? '';
        unset($fields['signature'], $fields['hash']);
        if (!preg_match('/^[A-Za-z0-9_-]{86}(?:==)?$/D', $signature)
            || !preg_match('/^[1-9][0-9]{9}$/D', $fields['auth_date'] ?? '')) throw $invalid();
        $bytes = base64_decode(strtr($signature, '-_', '+/'), true);
        ksort($fields, SORT_STRING);
        $message = $bot . ':WebAppData';
        foreach ($fields as $key => $value) $message .= "\n$key=$value";
        if ($bytes === false || strlen($bytes) !== 64
            || !sodium_crypto_sign_verify_detached($bytes, $message, hex2bin($this->publicKey))) throw $invalid();
        $issued = (int)$fields['auth_date'];
        if ($issued > $now + 30) throw $invalid();
        if ($issued + 300 <= $now) throw new GoneHttpException('Время входа истекло. Откройте приложение заново.');
        $user = json_decode($fields['user'] ?? '', false, 16);
        if (!is_int($user->id ?? null) || $user->id < 1 || $user->id > 4503599627370495 || ($user->is_bot ?? false)) throw $invalid();
        // Re-encoding fields or changing the excluded hash does not grant another login.
        return ['subject'=>(string)$user->id, 'issued'=>$issued, 'replay'=>hash('sha256', "mini-app\0" . $message)];
    }
}
