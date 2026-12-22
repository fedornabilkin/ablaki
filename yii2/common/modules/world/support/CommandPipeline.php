<?php
namespace common\modules\world\support;

use common\modules\world\models\domain\EconomyRuntime;
use common\modules\world\models\domain\NpcElixirSupply;
use common\modules\world\models\domain\WorldFlags;
use yii\db\Connection;

/** Domain changes, wallet history, events and the replay receipt share one transaction. */
final class CommandPipeline
{
    public function __construct(
        private readonly Connection $db,
        private readonly WorldFlags $flags
    ) {
    }

    /** @param callable(string): array $handler Receives the persisted operation ID. */
    public function run(CommandRequest $command, callable $handler): array
    {
        $next = function (CommandRequest $request) use ($handler): array {
            $written = $this->db->createCommand()->insert('game_operation', [
                'id' => $request->operationId,
                'user_id' => $request->userId,
                'type' => $request->type,
                'created_at' => time(),
            ] + EconomyRuntime::operationContext($this->db, $request->payload))->execute();
            if ($written !== 1) {
                throw new \RuntimeException('Operation write failed.');
            }
            return $handler($request->operationId);
        };

        $middleware = [
            new CommandTransaction($this->db),
            new CommandReplay($this->db),
            new CommandAccess($this->db, $this->flags),
        ];
        foreach (array_reverse($middleware) as $stage) {
            $following = $next;
            $next = static fn(CommandRequest $request): array => $stage->handle($request, $following);
        }
        $result = $next($command);
        // Only a freshly committed interactive command can trigger a supply. Heartbeats,
        // retries, background simulation and administrative changes are not player actions.
        if (\Yii::$app instanceof \yii\web\Application && !$this->db->getTransaction()
            && !$command->administrative && ($result['operation_id'] ?? null) === $command->operationId
            && (int)\Yii::$app->user->id === $command->userId && !str_contains($command->type, 'heartbeat')
            && empty($command->payload['heartbeat'])) {
            if ($command->type !== 'world.presence.visit') {
                \common\modules\world\models\domain\PlayerDays::record($this->db, $command->userId, 'manual', $command->type);
            }
            NpcElixirSupply::onVisit($this->db, $command->userId, true);
        }
        return $result;
    }
}
