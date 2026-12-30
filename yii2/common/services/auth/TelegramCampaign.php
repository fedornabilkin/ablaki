<?php
namespace common\services\auth;

use common\modules\world\support\{GameError, Locks};
use yii\db\{Connection, Query};

final class TelegramCampaign
{
    // Existing stackable catalogue goods only. No credit, price or default bundle.
    public const GOODS = ['classic-log','classic-water','world-carrot-seed','world-travel-ration','world-vegetable-broth'];

    public function __construct(private Connection $db) {}

    public function current(bool $lock = false): ?array
    {
        if (!$this->db->schema->getTableSchema('telegram_campaign')) return null;
        if ($lock) return (new Locks($this->db))->row('telegram_campaign', ['id'=>1]);
        return (new Query())->from('telegram_campaign')->where(['id'=>1])->one($this->db) ?: null;
    }

    public function active(bool $lock = false): ?array
    {
        $row = $this->current($lock);
        return !empty($row['enabled']) ? $row : null;
    }

    public function names(): array
    {
        if (!$this->db->schema->getTableSchema('craft_item')) return [];
        return (new Query())->from('craft_item')->select(['name','code'])->indexBy('code')
            ->where(['active'=>1,'code'=>self::GOODS])->column($this->db);
    }

    public function bot(bool $lock = false): string
    {
        $row = $lock ? (new Locks($this->db))->row('auth_provider_settings', ['provider'=>'telegram'])
            : (new TelegramSettings($this->db))->read();
        $bot = (string)($row['bot_id'] ?? '');
        if ($bot === '') throw new GameError('CHANNEL_BOT', 'Сначала подключите бота.', 503);
        return $bot;
    }

    /** No network call under an inventory, identity or settings lock. */
    public function inspect(array $row, string $bot, ?string $subject = null): void
    {
        if ($this->db->getTransaction()) throw new \LogicException('Bot API cannot run in a transaction.');
        if ((int)$row['retry_at'] > time()) throw new GameError('CHANNEL_LIMIT','Telegram просит повторить позже.',429);
        $client = \Yii::createObject(TelegramChannelClient::class);
        try {
            if ($subject === null) $client->validate($row, $bot);
            else $client->verify($row, $bot, $subject);
        } catch (GameError $error) {
            if (isset($error->details['wait'])) {
                $until = time() + $error->details['wait'];
                $this->db->createCommand()->update('telegram_campaign', ['retry_at'=>$until], ['and',['id'=>1],['<','retry_at',$until]])->execute();
            }
            throw $error;
        }
    }

    public function save(int $actor, array $input): void
    {
        $old = $this->current();
        if (!$old || ($input['revision'] ?? null) !== (string)$old['revision']) $this->stale();
        $version = $input['version'] ?? null;
        $id = $input['channel_id'] ?? null;
        $url = $input['url'] ?? null;
        $enabled = $input['enabled'] ?? null;
        $items = $input['items'] ?? null;
        if (!is_string($version) || !preg_match('/^[1-9][0-9]{0,8}$/D', $version)
            || !is_string($id) || !preg_match('/^-100[1-9][0-9]{5,11}$/D', $id)
            || !is_string($url) || !preg_match('~^https://t\.me/[a-zA-Z][a-zA-Z0-9_]{3,31}$~D', $url)
            || !in_array($enabled, ['0','1'], true) || !is_array($items) || array_diff(array_keys($items), self::GOODS)) {
            throw new GameError('CHANNEL_INVALID','Проверьте версию, числовой ID, публичный адрес и предметы.');
        }
        $pack = [];
        foreach (self::GOODS as $code) {
            $quantity = $items[$code] ?? '0';
            if (!is_string($quantity) || !preg_match('/^(0|[1-9][0-9]?|100)$/D', $quantity)) {
                throw new GameError('CHANNEL_INVALID','Укажите целое количество от 0 до 100.');
            }
            if ((int)$quantity) $pack[$code] = (int)$quantity;
        }
        if (!$pack) throw new GameError('CHANNEL_INVALID','Выберите хотя бы один предмет.');
        $data = ['revision'=>(int)$old['revision']+1, 'version'=>(int)$version, 'enabled'=>$enabled === '1',
            'channel_id'=>$id, 'url'=>$url, 'items_json'=>json_encode($pack, JSON_THROW_ON_ERROR)];
        if ((int)$version < (int)$old['version'] || ((int)$version === (int)$old['version']
            && ($id !== $old['channel_id'] || $data['items_json'] !== $old['items_json']))) {
            throw new GameError('CHANNEL_IMMUTABLE','Для другого канала или набора увеличьте версию. Начнётся новая выдача.');
        }
        $bot = null;
        if ($data['enabled']) {
            if (array_diff_key($pack, $this->names())) throw new GameError('CHANNEL_INVALID','Проверьте предметы в каталоге.');
            (new AuthRateLimit($this->db))->hit('channel.admin', (string)$actor, 6);
            $bot = $this->bot();
            $this->inspect($data + ['retry_at'=>$old['retry_at']], $bot);
        }
        $this->db->transaction(function () use ($data,$actor,$old,$bot) {
            if ((int)$this->current(true)['revision'] !== (int)$old['revision'] || ($bot !== null && $this->bot(true) !== $bot)) $this->stale();
            $this->db->createCommand()->update('telegram_campaign', $data, ['id'=>1])->execute();
            $this->db->createCommand()->insert('telegram_campaign_log', $data + ['actor_id'=>$actor,'created_at'=>time()])->execute();
        });
    }

    public function stale(): never
    {
        throw new GameError('CHANNEL_STALE', 'Условия изменились. Обновите страницу и снова проверьте подписку.');
    }
}
