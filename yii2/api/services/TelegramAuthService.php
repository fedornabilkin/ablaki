<?php
namespace api\services;

use api\modules\v1\models\User;
use common\services\auth\{TelegramBindings, TelegramConfig};
use common\services\user\PasswordVerifier;
use yii\db\Connection;
use yii\db\Query;
use yii\web\ConflictHttpException;
use yii\web\ForbiddenHttpException;
use yii\web\GoneHttpException;
use yii\web\NotFoundHttpException;

/** Browser-owned, short-lived approval. The bot never receives a site session or browser proof. */
final class TelegramAuthService
{
    private const REQUESTS = '{{%telegram_auth_request}}';
    private const IDENTITIES = '{{%auth_identity}}';

    public function __construct(private Connection $db, private TelegramConfig $config, private TelegramAccounts $accounts) {}

    public function miniApp(#[\SensitiveParameter] string $raw): array
    {
        $provider = (new \common\services\auth\TelegramSettings($this->db))->read();
        if (!$this->config->available() || !$provider['enabled']) throw new ForbiddenHttpException('Вход отключён.');
        $proof = \Yii::createObject(\common\services\auth\TelegramMiniApp::class)
            ->verify($raw, (string)$provider['bot_id'], time());
        return $this->db->transaction(function () use ($proof, $provider) {
            // Same identity -> account order as unlink. Never reserve or create an unbound identity.
            $identity = $this->lock(self::IDENTITIES, ['provider'=>'telegram', 'subject'=>$proof['subject']]);
            $user = (int)($identity['user_id'] ?? 0);
            if (!$user || !(new TelegramBindings($this->db))->verified($user)) {
                throw new ForbiddenHttpException('Войдите обычным способом и привяжите Telegram в профиле.');
            }
            $this->lock('{{%user}}', ['id'=>$user]);
            $current = $this->lock('{{%auth_provider_settings}}', ['provider'=>'telegram']);
            $linked = (new Query())->from(TelegramBindings::HISTORY)
                ->where(['identity_hash'=>TelegramBindings::key($proof['subject']), 'event'=>'linked'])
                ->max('created_at', $this->db);
            if (!$current || !$current['enabled'] || (string)$current['bot_id'] !== (string)$provider['bot_id']
                || max((int)$identity['created_at'], (int)$linked) > $proof['issued'] || time() >= $proof['issued'] + 300) {
                throw new ConflictHttpException('Данные входа изменились. Откройте приложение заново.');
            }
            // The identity lock serializes uses. The expiring unique counter rolls back with the login.
            if ((new Query())->from('{{%auth_rate_limit}}')->where(['id'=>$proof['replay']])->exists($this->db)) {
                throw new ConflictHttpException('Этот запуск уже использован. Откройте приложение заново.');
            }
            $this->db->createCommand()->insert('{{%auth_rate_limit}}', [
                'id'=>$proof['replay'], 'hits'=>1, 'expires_at'=>$proof['issued']+360,
            ])->execute();
            $result = $this->accounts->session($user);
            $this->db->createCommand()->insert('{{%auth_audit}}', [
                'event'=>'telegram.mini.login', 'user_id'=>$user, 'created_at'=>time(),
            ])->execute();
            return $result;
        });
    }

    public function start(string $purpose, bool $allowSignup, ?int $userId, ?string $authKey): array
    {
        $id = self::randomToken();
        $proof = self::randomToken();
        $code = (string)random_int(100000, 999999);
        $expires = time() + $this->config->ttl;
        $this->db->createCommand()->insert(self::REQUESTS, [
            'id' => $id, 'proof_hash' => hash('sha256', $proof), 'status' => 'pending',
            'purpose' => $purpose, 'allow_signup' => $allowSignup,
            'target_user_id' => $purpose === 'link' ? $userId : null,
            'target_key_hash' => $purpose === 'link' ? hash('sha256', (string)$authKey) : null,
            'display_code' => $code, 'created_at' => time(), 'expires_at' => $expires,
        ])->execute();
        return ['request' => [
            'id' => $id, 'browser_secret' => $proof, 'status' => 'pending',
            'display_code' => $code, 'expires_at' => $expires, 'poll_after_ms' => 2000,
            'telegram_url' => 'https://t.me/' . $this->config->botUsername . '?start=login_' . $id,
        ]];
    }

    public function status(string $id, string $proof, ?int $userId, ?string $authKey): array
    {
        $row = $this->browserRequest($id, $proof, $userId, $authKey);
        return ['request' => $this->view($row)];
    }

    public function cancel(string $id, string $proof, ?int $userId, ?string $authKey): array
    {
        return $this->db->transaction(function () use ($id, $proof, $userId, $authKey) {
            $row = $this->browserRequest($id, $proof, $userId, $authKey, true);
            if (in_array($row['status'], ['pending', 'approved'], true)) {
                $this->update($id, ['status' => 'cancelled']);
                $row['status'] = 'cancelled';
            }
            return ['request' => $this->view($row)];
        });
    }

    /** Called on /start, before sending the confirmation keyboard. Binds approval to that Telegram user. */
    public function prepare(string $id, string $subject, ?string $username): array
    {
        return $this->db->transaction(function () use ($id, $subject, $username) {
            $row = $this->lockedRequest($id);
            $this->active($row);
            if ($row['subject'] !== null && $row['subject'] !== $subject) {
                throw new ConflictHttpException('Эта заявка уже открыта другим пользователем Telegram.');
            }
            if ($row['subject'] === null) {
                $identity = $this->lockedIdentity($subject);
                $this->update($id, ['subject' => $subject, 'username' => $username,
                    'identity_revision' => (int)$identity['revision']]);
            }
            return ['request' => [
                'id' => $id, 'purpose' => $row['purpose'], 'display_code' => $row['display_code'],
                'expires_at' => (int)$row['expires_at'], 'status' => $row['status'],
            ]];
        });
    }

    public function decide(string $id, string $subject, bool $approve): array
    {
        return $this->db->transaction(function () use ($id, $subject, $approve) {
            $row = $this->lockedRequest($id);
            if ($row['subject'] !== $subject) throw new ForbiddenHttpException('Подтверждать может только получатель сообщения.');
            // Repeated Telegram updates are acknowledgements, never a second account operation.
            $next = $approve ? 'approved' : 'denied';
            if ($row['status'] === $next || ($approve && $row['status'] === 'completed')) {
                return ['request' => ['status' => $row['status']]];
            }
            $this->active($row);
            if ($row['status'] !== 'pending') throw new ConflictHttpException('Ответ уже принят.');
            $this->update($id, ['status' => $next]);
            return ['request' => ['status' => $next]];
        });
    }

    public function complete(string $id, string $proof, ?int $userId, ?string $authKey, ?string $wallToken = null): array
    {
        return $this->db->transaction(function () use ($id, $proof, $userId, $authKey, $wallToken) {
            $row = $this->browserRequest($id, $proof, $userId, $authKey, true);
            if ($row['status'] === 'completed') {
                // A lost HTTP response can be retried briefly, but a logout/key rotation revokes it.
                if (time() > (int)$row['completed_at'] + 60) throw new GoneHttpException('Вход уже завершён. Начните заново.');
                $identity = $this->lockedIdentity($row['subject']);
                $this->validateIdentityRevision($row, $identity);
                if ((int)$identity['user_id'] !== (int)$row['result_user_id']) {
                    throw new ConflictHttpException('Привязка Telegram изменилась. Начните заново.');
                }
                if ($row['purpose'] === 'link') { $this->validateOwner($row); return ['linked' => true]; }
                $this->lock('{{%user}}', ['id' => $row['result_user_id']]);
                return $this->accounts->session((int)$row['result_user_id'], $row['result_key_hash']);
            }
            $this->active($row);
            if ($row['status'] !== 'approved') throw new ConflictHttpException('Дождитесь подтверждения в Telegram.');

            // One lock per external identity serializes parallel approvals for the same Telegram account.
            $identity = $this->lockedIdentity($row['subject']);
            $this->validateIdentityRevision($row, $identity);
            if ($row['purpose'] === 'link') {
                $this->validateOwner($row);
                if ($identity['user_id'] !== null && (int)$identity['user_id'] !== $userId) {
                    throw new ConflictHttpException('Этот Telegram уже привязан к другому аккаунту.');
                }
                $existing = (new Query())->from(self::IDENTITIES)->where(['provider' => 'telegram', 'user_id' => $userId])->one($this->db);
                if ($existing && $existing['subject'] !== $row['subject']) {
                    throw new ConflictHttpException('К аккаунту уже привязан другой Telegram.');
                }
                $resolvedUser = $userId;
                $response = ['linked' => true];
            } else {
                $resolvedUser = $identity['user_id'] ? (int)$identity['user_id'] : null;
                if ($resolvedUser === null) {
                    if (!(bool)$row['allow_signup']) throw new ConflictHttpException('Telegram ещё не привязан. Войдите паролем и привяжите его в профиле либо разрешите создание нового аккаунта.');
                    if ($identity['revision'] > 0 || (new Query())->from(TelegramBindings::OWNERS)
                        ->where(['identity_hash'=>TelegramBindings::key($row['subject'])])->exists($this->db)) {
                        throw new ConflictHttpException('Этот Telegram уже использовался. Войдите в прежний аккаунт по паролю.');
                    }
                    $resolvedUser = $this->accounts->create();
                    (new \common\services\referral\Invitations($this->db))->attach($resolvedUser,$wallToken);
                }
                $this->lock('{{%user}}', ['id' => $resolvedUser]);
                $response = $this->accounts->session($resolvedUser);
            }
            if ($identity['user_id'] === null) {
                (new TelegramBindings($this->db))->bind(array_replace($identity,['username'=>$row['username']]), $resolvedUser);
            }
            $this->db->createCommand()->update(self::IDENTITIES, [
                'user_id' => $resolvedUser, 'username' => $row['username'],
            ], ['id' => $identity['id']])->execute();
            $this->update($id, [
                'status' => 'completed', 'completed_at' => time(), 'result_user_id' => $resolvedUser,
                'result_key_hash' => isset($response['token']) ? hash('sha256', $response['token']) : null,
            ]);
            $this->db->createCommand()->insert('{{%auth_audit}}', [
                'event' => $row['purpose'] === 'link' ? 'telegram.link' : 'telegram.login',
                'user_id' => $resolvedUser, 'created_at' => time(),
            ])->execute();
            return $response;
        });
    }

    public function identity(int $userId): ?array
    {
        $row = (new Query())->from(self::IDENTITIES)->where(['provider' => 'telegram', 'user_id' => $userId])->one($this->db);
        return $row ? ['provider' => 'telegram', 'username' => $row['username'], 'connected' => true] : null;
    }

    public function unlink(int $userId, string $authKey, string $password): array
    {
        return $this->db->transaction(function () use ($userId, $authKey, $password) {
            // Same lock order as complete: identity, then user. Do not lock old requests here.
            $identity = $this->lock(self::IDENTITIES, ['provider' => 'telegram', 'user_id' => $userId]);
            $this->validateOwner(['target_user_id' => $userId, 'target_key_hash' => hash('sha256', $authKey)]);
            $user = User::findOne($userId);
            if (!$user || !(new PasswordVerifier())->verify($user, $password)) {
                throw new ForbiddenHttpException('Неверный пароль аккаунта. Для отвязки нужен действующий вход по паролю.');
            }
            if ($identity) {
                (new TelegramBindings($this->db))->record($identity, $userId, 'unlinked');
                $this->db->createCommand()->update(self::IDENTITIES, [
                    'user_id' => null, 'username' => null, 'revision' => (int)$identity['revision'] + 1,
                ], ['id' => $identity['id']])->execute();
                $this->db->createCommand()->insert('{{%auth_audit}}', [
                    'event' => 'telegram.unlink', 'user_id' => $userId, 'created_at' => time(),
                ])->execute();
            }
            return ['telegram' => null];
        });
    }

    private function lockedIdentity(string $subject): array
    {
        $this->db->createCommand()->upsert(self::IDENTITIES, [
            'provider' => 'telegram', 'subject' => $subject, 'created_at' => time(),
        ], false)->execute();
        return $this->lock(self::IDENTITIES, ['provider' => 'telegram', 'subject' => $subject]);
    }

    private function validateIdentityRevision(array $request, array $identity): void
    {
        if ((int)$request['identity_revision'] !== (int)$identity['revision']) {
            throw new ConflictHttpException('Привязка Telegram изменилась. Начните заново.');
        }
    }

    private function browserRequest(string $id, string $proof, ?int $userId, ?string $authKey, bool $lock = false): array
    {
        $row = $lock ? $this->lockedRequest($id) : (new Query())->from(self::REQUESTS)->where(['id' => $id])->one($this->db);
        if (!$row || !hash_equals($row['proof_hash'], hash('sha256', $proof))) throw new NotFoundHttpException('Заявка не найдена.');
        if ($row['purpose'] === 'link' && ((int)$row['target_user_id'] !== $userId
            || !hash_equals($row['target_key_hash'], hash('sha256', (string)$authKey)))) {
            throw new ForbiddenHttpException('Войдите в аккаунт, из которого начата привязка.');
        }
        return $row;
    }

    private function validateOwner(array $row): void
    {
        $owner = $this->lock('{{%user}}', ['id' => $row['target_user_id']]);
        if (!$owner || !empty($owner['blocked_at']) || !hash_equals($row['target_key_hash'], hash('sha256', (string)$owner['auth_key']))) {
            throw new ForbiddenHttpException('Сессия привязки завершена. Войдите заново.');
        }
    }

    private function view(array $row): array
    {
        $status = in_array($row['status'], ['pending', 'approved'], true) && (int)$row['expires_at'] <= time() ? 'expired' : $row['status'];
        return ['status' => $status, 'expires_at' => (int)$row['expires_at'],
            'telegram' => $status === 'approved' ? ['username' => $row['username']] : null];
    }

    private function active(array $row): void
    {
        if ((int)$row['expires_at'] <= time()) throw new GoneHttpException('Время подтверждения истекло. Начните заново.');
        if (!in_array($row['status'], ['pending', 'approved'], true)) throw new ConflictHttpException('Заявка уже закрыта.');
    }

    private function lockedRequest(string $id): array
    {
        $row = $this->lock(self::REQUESTS, ['id' => $id]);
        if (!$row) throw new NotFoundHttpException('Заявка не найдена.');
        return $row;
    }

    private function lock(string $table, array $where): ?array
    {
        $command = (new Query())->from($table)->where($where)->createCommand($this->db);
        $row = $this->db->createCommand($command->sql . ($this->db->driverName === 'sqlite' ? '' : ' FOR UPDATE'), $command->params)->queryOne();
        return $row ?: null;
    }

    private function update(string $id, array $values): void
    {
        $this->db->createCommand()->update(self::REQUESTS, $values, ['id' => $id])->execute();
    }

    private static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
