<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\craft\models\domain\CraftStorage;
use common\modules\world\support\{GameError, Locks};
use common\services\auth\{AuthRateLimit, TelegramBindings, TelegramCampaign};
use yii\db\{Connection, Query};

/** A short-lived check is bound to this campaign revision AND this generation of the link. */
final class ChannelReward
{
    public const CODE = 'telegram-channel';
    private const TTL = 90;
    private TelegramCampaign $campaign;

    public function __construct(private Connection $db)
    {
        $this->campaign = new TelegramCampaign($db);
    }

    private function identity(int $user, bool $lock = false): ?array
    {
        $row = $lock ? (new TelegramReward($this->db))->lockIdentity($user)
            : (new Query())->from('auth_identity')->where(['provider'=>'telegram','user_id'=>$user])->one($this->db);
        if (!$row || !preg_match('/^[1-9][0-9]{0,15}$/D', $row['subject']) || !(new TelegramBindings($this->db))->verified($user)) return null;
        return $row;
    }

    private function used(int $version, array $by): bool
    {
        return (new Query())->from('telegram_channel_receipt')->where(['version'=>$version]+$by)->exists($this->db);
    }

    public function state(int $user): ?array
    {
        $row = $this->campaign->active();
        if (!$row) return null;
        $version = (int)$row['version'];
        $names = $this->campaign->names();
        $items = [];
        foreach (json_decode($row['items_json'], true, 8, JSON_THROW_ON_ERROR) as $code=>$quantity) {
            if (!isset($names[$code])) return null;
            $items[] = ['name'=>$names[$code],'quantity'=>$quantity];
        }
        $linked = $this->identity($user);
        $claimed = $this->used($version, ['user_id'=>$user]);
        $blocked = $linked && !$claimed && $this->used($version, ['identity_hash'=>TelegramBindings::key($linked['subject'])]);
        return ['version'=>$version,'revision'=>(int)$row['revision'],'url'=>$row['url'],'items'=>$items,
            'linked'=>(bool)$linked,'claimed'=>$claimed,'blocked'=>$blocked];
    }

    private function context(int $user, array $request, bool $lock): array
    {
        $identity = $this->identity($user, $lock);
        if (!$identity) throw new GameError('CHANNEL_LINK', 'Сначала подключите Telegram в профиле.');
        $row = $this->campaign->active($lock);
        if (!$row || ($request['version'] ?? null) !== (int)$row['version']
            || ($request['revision'] ?? null) !== (int)$row['revision']) $this->campaign->stale();
        $key = TelegramBindings::key($identity['subject']);
        if ($this->used($row['version'], ['user_id'=>$user]) || $this->used($row['version'], ['identity_hash'=>$key])) {
            throw new GameError('CHANNEL_USED','Подарок в этой кампании уже получен.');
        }
        $basis = ['user_id'=>$user,'identity_hash'=>$key,'identity_id'=>(int)$identity['id'],
            'binding_revision'=>(int)$identity['revision'],'channel_id'=>$row['channel_id'],
            'bot_id'=>$this->campaign->bot($lock),'version'=>(int)$row['version'],'revision'=>(int)$row['revision']];
        return [$basis,$row,$identity['subject']];
    }

    private function limit(array $basis): void
    {
        $limiter = new AuthRateLimit($this->db);
        $limiter->hit('channel.account', (string)$basis['user_id'], 6);
        $limiter->hit('channel.subject', $basis['identity_hash'], 6);
    }

    public function check(int $user, array $request): array
    {
        [$basis,$row,$subject] = $this->context($user,$request,false);
        $this->limit($basis);
        $proof = bin2hex(random_bytes(16));
        // A later check supersedes an earlier one, even if the earlier response arrives last.
        $pending = $basis + ['proof'=>$proof,'expires_at'=>0];
        $this->db->createCommand()->upsert('telegram_channel_check',$pending,$pending)->execute();
        $this->campaign->inspect($row,$basis['bot_id'],$subject);
        return $this->db->transaction(function () use ($basis,$proof,$user,$request) {
            if ($this->context($user,$request,true)[0] !== $basis) $this->campaign->stale();
            $count = $this->db->createCommand()->update('telegram_channel_check',['expires_at'=>time()+self::TTL],
                $basis+['proof'=>$proof,'expires_at'=>0])->execute();
            if ($count !== 1) $this->campaign->stale();
            return ['proof'=>$proof,'ttl'=>self::TTL];
        });
    }

    private function proof(array $basis, array $request, bool $lock): void
    {
        $where = $basis + ['proof'=>$request['proof']];
        $check = $lock ? (new Locks($this->db))->row('telegram_channel_check',$where)
            : (new Query())->from('telegram_channel_check')->where($where)->one($this->db);
        if (!$check || (int)$check['expires_at'] <= time()) {
            throw new GameError('CHANNEL_EXPIRED','Снова проверьте подписку. Предыдущее подтверждение устарело.');
        }
    }

    /** Recheck permissions before entering the command bus. A receipt replay needs no Telegram access. */
    public function prepare(int $user, array $request): \Closure
    {
        if (!is_int($request['version'] ?? null) || !is_int($request['revision'] ?? null)
            || !is_string($request['proof'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D',$request['proof'])) $this->campaign->stale();
        if (!$this->campaign->current()) $this->campaign->stale();
        if ($this->used($request['version'], ['user_id'=>$user])) {
            return static fn() => throw new GameError('CHANNEL_USED','Подарок в этой кампании уже получен.');
        }
        [$basis,$row,$subject] = $this->context($user,$request,false);
        $this->proof($basis,$request,false);
        $this->limit($basis);
        $this->campaign->inspect($row,$basis['bot_id'],$subject);
        return function (string $operation) use ($basis,$user,$request) {
            if (!$this->db->getTransaction()) throw new \LogicException('Command transaction required.');
            [$current,$campaign] = $this->context($user,$request,true);
            if ($current !== $basis) $this->campaign->stale();
            $this->proof($current,$request,true);
            $store = new CraftStorage($this->db);
            $store->operationId = $operation;
            $items = json_decode($campaign['items_json'],true,8,JSON_THROW_ON_ERROR);
            foreach ($items as $code=>$quantity) {
                $item = (new Query())->from('craft_item')->where(['code'=>$code,'active'=>1])->one($this->db);
                if (!$item) throw new GameError('CHANNEL_ITEM','Предмет временно недоступен.');
                $store->move($user,$item,$quantity);
            }
            unset($current['identity_id'],$current['binding_revision']);
            $this->db->createCommand()->insert('telegram_channel_receipt',$current + [
                'operation_id'=>$operation,'items_json'=>$campaign['items_json'],'created_at'=>time(),
            ])->execute();
            $this->db->createCommand()->insert('craft_event',['user_id'=>$user,'action'=>'channel_reward',
                'quantity'=>array_sum($items),'credit_change'=>0,'created_at'=>time()])->execute();
            return ['channel_reward'=>['claimed'=>true,'version'=>$current['version']],'message'=>'Подарок за подписку в рюкзаке.'];
        };
    }
}
