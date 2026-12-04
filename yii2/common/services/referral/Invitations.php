<?php
namespace common\services\referral;

use common\modules\world\support\Locks;
use yii\db\{Connection, Query};
use yii\web\{ConflictHttpException, UnprocessableEntityHttpException};

final class Invitations
{
    public const TTL = 30 * 86400;
    // Successful commands are committed once with their game operation. Reads and heartbeats do not count.
    public const ACTIONS = ['world.join', 'world.build.create', 'world.crop.sow', 'world.crop.water',
        'world.crop.harvest', 'world.crop.dig', 'craft.completed', 'world.source.complete'];

    public function __construct(private readonly Connection $db) {}

    public function actions(int $id): Query
    {
        return (new Query())->from('game_operation')->where(['user_id' => $id, 'type' => self::ACTIONS]);
    }

    public function eligible(int $id, bool $host, int $now): bool
    {
        $user = (new Query())->from('user')->where(['id' => $id, 'blocked_at' => null])->one($this->db);
        $member = (new Query())->from('referral_member')->where(['user_id' => $id])->one($this->db);
        if ((new Query())->from('referral_link')->where(['user_id'=>$id,'review'=>['hold','rejected']])->exists($this->db)) return false;
        if (!$user || !$member || !$member['email_hash'] || ($user['email'] && strtolower(trim($user['email'])) !== $member['verified_email'])) return false;
        if ($host && (!$member['enabled'] || (int)$user['created_at'] <= 0 || (int)$user['created_at'] > $now - 3 * 86400)) return false;
        return (new Query())->from('world_membership')->where(['user_id' => $id])->exists($this->db)
            && (new Query())->from('game_actor')->where(['user_id' => $id,'kind' => 'player'])->exists($this->db)
            && $this->actions($id)->andWhere(['>=', 'created_at', $host ? $now - self::TTL : 0])->exists($this->db);
    }

    public function visit(string $login, ?string $prior, bool $choose): ?array
    {
        $user = (new Query())->from('user')->where(['username' => $login])->one($this->db);
        if (!$user || !$this->eligible((int)$user['id'], true, time())) return null;
        $first = $choose ? null : $this->resolve($prior);
        if ($first && $this->eligible((int)$first['owner_id'], true, time())) {
            return ['token' => $prior, 'username' => $first['username'], 'expires_at' => (int)$first['expires_at']];
        }
        $token = bin2hex(random_bytes(32));
        $expires = time() + self::TTL;
        $this->db->createCommand()->insert('referral_visit', ['token_hash' => hash('sha256',$token),
            'owner_id' => $user['id'], 'expires_at' => $expires])->execute();
        return ['token' => $token, 'username' => $user['username'], 'expires_at' => $expires];
    }

    private function resolve(?string $token): ?array
    {
        if (!$token || !preg_match('/^[a-f0-9]{64}$/D', $token)) return null;
        return (new Query())->select(['v.*','u.username'])->from(['v'=>'referral_visit'])
            ->innerJoin(['u'=>'user'],'u.id=v.owner_id')->where(['v.token_hash'=>hash('sha256',$token)])
            ->andWhere(['>', 'v.expires_at', time()])->one($this->db) ?: null;
    }

    /** Called only by new-account writers in their transaction. A visit can enroll one account. */
    public function attach(int $newUser, ?string $token): void
    {
        if (!$token || !$this->db->getTableSchema('referral_visit')) return;
        if (!$this->db->getTransaction()) throw new \LogicException('New account transaction required.');
        $locks = new Locks($this->db);
        $person = $locks->row('persone',['user_id'=>$newUser]);
        if (!$person || (int)$person['refovod']>0) return;
        $visit = $locks->row('referral_visit',['token_hash'=>hash('sha256',$token)]);
        if (!$visit || (int)$visit['expires_at'] <= time()) return;
        $owner = (int)$visit['owner_id'];
        if (!$this->eligible($owner,true,time())) return;
        $seen = [$newUser => true];
        $cursor = $owner;
        $ancestor = null;
        while ($cursor) {
            if (isset($seen[$cursor])) return;
            $seen[$cursor] = true;
            $parents = (new Query())->select('refovod')->from('persone')->where(['user_id'=>$cursor])->limit(2)->column($this->db);
            if (count($parents)!==1) return;
            $cursor = max(0,(int)$parents[0]);
            if (count($seen) === 2) $ancestor = $cursor ?: null;
        }
        $this->db->createCommand()->insert('referral_link',['user_id'=>$newUser,'owner_id'=>$owner,
            'ancestor_id'=>$ancestor,'registered_at'=>time()])->execute();
        $this->db->createCommand()->update('persone',['refovod'=>$owner],['user_id'=>$newUser])->execute();
        $this->db->createCommand()->delete('referral_visit',['token_hash'=>$visit['token_hash']])->execute();
    }

    public function preference(int $user, bool $enabled): void
    {
        $this->db->createCommand()->upsert('referral_member',['user_id'=>$user,'enabled'=>(int)$enabled],['enabled'=>(int)$enabled])->execute();
    }

    public function sendCode(int $user, string $address): void
    {
        $account = (new Query())->from('user')->where(['id'=>$user])->one($this->db);
        $email = strtolower(trim($account['email'] ?: $address));
        if (strlen($email)>254 || !filter_var($email,FILTER_VALIDATE_EMAIL)) throw new UnprocessableEntityHttpException('Укажите действующий email.');
        $code = bin2hex(random_bytes(12));
        $this->db->transaction(function () use ($user,$email,$code) {
            (new Locks($this->db))->owners([$user]);
            $this->db->createCommand()->upsert('referral_member',['user_id'=>$user],false)->execute();
            $this->db->createCommand()->update('referral_member',['challenge_email'=>$email,'challenge_hash'=>hash('sha256',$code),'sent_at'=>time()],['user_id'=>$user])->execute();
            $mailer = \Yii::$app->mailer;
            if (($mailer->useFileTransport && !YII_ENV_DEV && !YII_ENV_TEST) || !$mailer->compose()->setFrom(\Yii::$app->params['adminEmail'])
                ->setTo($email)->setSubject('Подтверждение почты для приглашений')->setTextBody("Код подтверждения: ".$code."\nОн действует 15 минут.")->send()) {
                throw new \yii\web\ServiceUnavailableHttpException('Отправка почты временно недоступна.');
            }
        });
    }

    public function verify(int $user, string $code): void
    {
        try {
            $this->db->transaction(function () use ($user,$code) {
                $m = (new Locks($this->db))->row('referral_member',['user_id'=>$user]);
                if (!$m || !$m['challenge_hash'] || $m['sent_at'] <= time()-900 || !hash_equals($m['challenge_hash'],hash('sha256',trim($code)))) {
                    throw new UnprocessableEntityHttpException('Код неверен или истёк.');
                }
                $this->db->createCommand()->update('referral_member',['verified_email'=>$m['challenge_email'],
                    'email_hash'=>hash('sha256',$m['challenge_email']),'challenge_hash'=>null,'challenge_email'=>null],['user_id'=>$user])->execute();
            });
        } catch (\yii\db\IntegrityException $error) { throw new ConflictHttpException('Адрес уже участвует в программе.'); }
    }
}
