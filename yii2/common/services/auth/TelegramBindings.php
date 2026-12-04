<?php
namespace common\services\auth;

use yii\db\{Connection, Query};
use yii\web\ConflictHttpException;

final class TelegramBindings
{
    public const OWNERS = '{{%telegram_binding_owner}}';
    public const HISTORY = '{{%telegram_binding_history}}';

    public function __construct(private readonly Connection $db) {}

    public static function key(string $subject): string
    {
        return hash('sha256', 'telegram:' . $subject);
    }

    /** Called with the external identity row locked by the authentication transaction. */
    public function bind(array $identity, int $user): void
    {
        $key = self::key($identity['subject']);
        $this->db->createCommand()->upsert(self::OWNERS, [
            'identity_hash'=>$key, 'owner_id'=>(int)$identity['revision'] === 0 ? $user : null,
            'identity_id'=>$identity['id'],
        ], false)->execute();
        $owner = (new Query())->from(self::OWNERS)->where(['identity_hash'=>$key])->one($this->db);
        if ((int)$owner['owner_id'] !== $user) {
            throw new ConflictHttpException('Этот Telegram уже использовался. Привяжите его через профиль первоначального владельца.');
        }
        $this->db->createCommand()->update(self::OWNERS,['identity_id'=>$identity['id']],['identity_hash'=>$key])->execute();
        $this->record($identity, $user, 'linked');
    }

    public function record(array $identity, int $user, string $event): void
    {
        $this->db->createCommand()->insert(self::HISTORY, [
            'identity_hash'=>self::key($identity['subject']), 'user_id'=>$user,
            'event'=>$event, 'username'=>$identity['username'] ?? null, 'created_at'=>time(),
        ])->execute();
    }

    public function recentHistory(int $user): array
    {
        if (!$this->db->getTableSchema(self::HISTORY)) return [];
        return (new Query())->select(['id','event','username','created_at'])->from(self::HISTORY)
            ->where(['user_id'=>$user])->orderBy(['id'=>SORT_DESC])->limit(20)->all($this->db);
    }

    public static function verifiedUsers(): Query
    {
        return (new Query())->select('i.user_id')->from(['i'=>'{{%auth_identity}}'])
            ->innerJoin(['o'=>self::OWNERS],'o.identity_id=i.id AND o.owner_id=i.user_id')
            ->where(['i.provider'=>'telegram']);
    }

    public function verified(int $user): bool
    {
        return $this->db->getTableSchema(self::OWNERS) && self::verifiedUsers()->andWhere(['i.user_id'=>$user])->exists($this->db);
    }
}
