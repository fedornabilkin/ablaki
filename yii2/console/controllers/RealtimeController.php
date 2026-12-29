<?php
namespace console\controllers;

use common\models\user\User;
use common\modules\world\models\domain\EconomyRuntime;
use common\modules\world\models\domain\NotificationCenter;
use common\modules\world\models\domain\WorldActivity;
use common\modules\world\models\domain\WorldFlags;
use common\modules\world\models\domain\WorldPresence;
use common\modules\world\support\GameError;
use common\services\user\PresenceService;
use Yii;
use yii\db\Query;

/** Private JSON-lines bridge; its only transport is the gateway's child-process pipes. */
final class RealtimeController extends \yii\console\Controller
{
    public function actionServe(): int
    {
        if (!getenv('WORLD_SOCKET_PRESENCE_DIR') && Yii::getAlias('@api', false)) {
            putenv('WORLD_SOCKET_PRESENCE_DIR=' . Yii::getAlias('@api/runtime/presence'));
        }
        while (($line = fgets(STDIN)) !== false) {
            $request = json_decode($line, true);
            try {
                $result = ['data' => $this->dispatch($request)];
            } catch (GameError $error) {
                $result = ['status' => $error->status];
            } catch (\Throwable $error) {
                if ($error instanceof \yii\db\Exception) Yii::$app->db->close();
                fwrite(STDERR, 'Realtime operation failed: ' . get_class($error) . PHP_EOL);
                $result = ['status' => 503];
            }
            echo json_encode(['id' => $request['id']] + $result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
            fflush(STDOUT);
            Yii::getLogger()->flush(true);
        }
        return 0;
    }

    private function dispatch(array $request): array
    {
        $db = Yii::$app->db;
        $action = $request['action'];
        $presence = new WorldPresence($db);
        if ($action === 'socket-users') {
            PresenceService::publishSockets($request['users']);
            return [];
        }
        if ($action === 'changes') {
            $high = (int)(new Query())->select('value')->from('world_activity_clock')->where(['id' => 1])->scalar($db);
            $since = (int)$request['after'];
            // A large gap is repaired by normal subscription replay rather than a large fan-out list.
            $changed = $high > $since && $high - $since <= 500
                ? (new Query())->select(['scope', 'user_id',
                    'map_id'=>new \yii\db\Expression("CASE WHEN scope = 'map' THEN node_id ELSE NULL END")])->distinct()->from('world_activity')
                    ->where(['between', 'id', $since + 1, $high])->all($db) : [];
            $occupancy = ($request['presence'] ?? true) && $presence->ready() ? $presence->occupancy()->all($db) : [];
            return ['high' => $high, 'changed' => $changed, 'occupancy' => $occupancy];
        }
        $flags = new WorldFlags($db, Yii::$app->getModule('world'));
        if ($action === 'chronicle') {
            $flags->requireFlag('world_read');
            return (new WorldActivity($db))->history(0, 'chronicle', null, null, $request['after']);
        }
        $token = $request['token'] ?? null;
        $identity = is_string($token) && $token !== '' ? User::findIdentityByAccessToken($token) : null;
        if (!$identity || $identity->getAttribute('blocked_at')) throw new GameError('UNAUTHORIZED', '', 401);
        $user = (int)$identity->id;
        if ($action === 'auth') return ['user' => $user];
        if ($action === 'inbox') return (new NotificationCenter($db))->listing($user, null);
        if ($action === 'touch') {
            PresenceService::recordActivity($user);
            if (($request['visit'] ?? false) === true) {
                \common\modules\world\models\domain\PlayerDays::record($db, $user, 'visit');
                \common\modules\world\models\domain\NpcElixirSupply::onVisit($db, $user, false);
            }
            return [];
        }
        // Yii's RBAC manager caches assignments for one request. Each bridge call is a new request.
        Yii::$app->set('authManager', Yii::$app->getComponents()['authManager']);
        EconomyRuntime::requireAccess($db, $user);
        $flags->requireFlag('world_read');
        if ($action === 'personal') return (new WorldActivity($db))->history($user, 'personal', null, null, $request['after']);
        $node = (int)$request['node'];
        if ($action === 'presence') return $presence->state($user, $node);
        if ($action === 'lease') {
            // Heartbeats can only renew the same position; entering a node remains an explicit command.
            $flags->requireFlags(['world_write', 'storage_v2']);
            return $db->transaction(fn() => $presence->visit($user, $node, $request['revision'], true));
        }
        if ($action === 'object' || $action === 'world') {
            return (new WorldActivity($db))->history($user, $action, $node, null, $request['after']);
        }
        throw new GameError('INVALID_CHANNEL', '', 400);
    }
}
