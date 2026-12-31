<?php
namespace common\services\auth;

use common\modules\world\support\GameError;

/** Read-only Bot API. Only the server knows the token, chat and both subjects. */
final class TelegramChannelClient
{
    public function __construct(private ?\Closure $transport = null) {}

    public function validate(array $campaign, string $bot): void
    {
        $id = $campaign['channel_id'];
        $chat = $this->read('getChat', ['chat_id'=>$id], $bot);
        if (($chat['type'] ?? null) !== 'channel' || (string)($chat['id'] ?? '') !== $id
            || !is_string($chat['username'] ?? null)
            || strcasecmp('https://t.me/'.$chat['username'], $campaign['url']) !== 0) {
            throw new GameError('CHANNEL_MISMATCH', 'Проверьте ID и публичную ссылку канала.');
        }
        $this->member($id, $bot, $bot, true);
    }

    public function verify(array $campaign, string $bot, string $subject): void
    {
        $this->validate($campaign, $bot);
        $this->member($campaign['channel_id'], $bot, $subject, false);
    }

    private function member(string $id, string $bot, string $subject, bool $isBot): void
    {
        $result = $this->read('getChatMember', ['chat_id'=>$id,'user_id'=>$subject], $bot);
        $statuses = $isBot ? ['administrator','creator'] : ['member','administrator','creator'];
        if ((string)($result['user']['id'] ?? '') !== $subject || ($result['user']['is_bot'] ?? null) !== $isBot
            || !in_array($result['status'] ?? null, $statuses, true)) {
            if ($isBot) throw new GameError('CHANNEL_BOT', 'Боту нужны права администратора канала.', 503);
            throw new GameError('CHANNEL_MEMBERSHIP', 'Подписка не подтверждена. Проверьте канал и связанный аккаунт.');
        }
    }

    private function read(string $method, array $fields, string $bot): array
    {
        $unavailable = new GameError('CHANNEL_UNAVAILABLE', 'Telegram временно недоступен. Повторите проверку позже.', 503);
        if (!preg_match('/^[1-9][0-9]{0,15}$/D', $bot)) throw $unavailable;
        try {
            [$status,$body] = $this->transport ? ($this->transport)($method, $fields) : $this->request($method, $fields, $bot);
        } catch (\Throwable) {
            throw $unavailable;
        }
        if ($status === 429 || ($body['error_code'] ?? null) === 429) {
            $seconds = max(1, min(86400, (int)($body['parameters']['retry_after'] ?? 60)));
            throw new GameError('CHANNEL_LIMIT', "Telegram просит подождать $seconds с.", 429, ['wait'=>$seconds]);
        }
        if ($status !== 200 || ($body['ok'] ?? null) !== true || !is_array($body['result'] ?? null)) throw $unavailable;
        return $body['result'];
    }

    private function request(string $method, array $fields, string $bot): array
    {
        $token = (string)getenv('TELEGRAM_CHANNEL_BOT_TOKEN');
        if (!preg_match('/^'.$bot.':[A-Za-z0-9_-]{20,128}$/D', $token)) return [0,null];
        $handle = curl_init('https://api.telegram.org/bot'.$token.'/'.$method);
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER=>true, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_CONNECTTIMEOUT_MS=>1200,
            CURLOPT_TIMEOUT_MS=>3500, CURLOPT_POSTFIELDS=>http_build_query($fields),
        ]);
        $raw = curl_exec($handle);
        return [curl_getinfo($handle, CURLINFO_RESPONSE_CODE), json_decode((string)$raw, true, 32, JSON_BIGINT_AS_STRING)];
    }
}
