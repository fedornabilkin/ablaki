<?php
namespace common\modules\world\support;

use common\modules\world\models\domain\FreightReceipt;
use common\modules\world\models\BuildWork;
use common\modules\world\models\domain\NpcMarket;
use common\modules\world\models\Node;
use yii\db\Connection;
use yii\db\Query;

/** Serializes retries and locks every possible payroll recipient before the registry. */
final class CommandTransaction implements CommandMiddleware
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function handle(CommandRequest $command, callable $next): array
    {
        $retry = $command->type === 'world.mining.heartbeat' && $command->key !== ''
            && $command->version === CommandRequest::DIRECT && $this->db->driverName === 'pgsql'
            && !$this->db->getTransaction();
        $attempt = function () use ($command, $next, &$retry) {
            $locks = new Locks($this->db);
            $catalog = $locks->row('craft_meta', ['id' => 1]);
            if (!$catalog && $command->version === CommandRequest::QUOTED) {
                throw new GameError('SCHEMA_NOT_READY', 'Каталог ещё не подготовлен.', 503);
            }

            if ($command->type === 'world.goal.claim' && in_array($command->payload['code'] ?? null, ['telegram-link', 'telegram-channel'], true)) {
                (new \common\modules\world\models\domain\TelegramReward($this->db))->lockIdentity($command->userId);
            }

            if ($command->version === CommandRequest::DIRECT) {
                $locks->owners($this->participants($command), false);
            }
            $locks->owners([$command->userId]);
            $registry = $locks->row('world_registry', ['id' => 1]);
            if (!$registry && $command->version === CommandRequest::QUOTED) {
                throw new GameError('SCHEMA_NOT_READY', 'Мир ещё не подготовлен.', 503);
            }

            // No retry after entering domain code, on commit errors or in a savepoint.
            $retry = false;
            return $next($command);
        };
        try {
            return $this->db->transaction($attempt);
        } catch (\yii\db\Exception $e) {
            if (!$retry || ($e->errorInfo[0] ?? null) !== '40P01'
                || $this->db->getTransaction() || $this->db->pdo->inTransaction()) {
                throw $e;
            }
            // Yii has rolled back. Reacquire the entire lock set once, with the same request.
            return $this->db->transaction($attempt);
        }
    }

    private function participants(CommandRequest $command): array
    {
        $owners = [$command->userId];
        if (isset($command->payload['build_id'])) {
            $owners = array_merge($owners, BuildWork::participants((int)$command->payload['build_id']));
        }
        if (isset($command->payload['mining_node_id'])) {
            $nodeId = $command->payload['mining_node_id'];
            $owners[] = (int)Node::requireOne($nodeId)->owner_user_id;
            $workers = (new Query())
                ->select('user_id')
                ->from('world_source_work')
                ->where(['node_id' => $nodeId])
                ->andWhere(['not', ['active_key' => null]])
                ->column($this->db);
            $owners = array_merge($owners, $workers);
        }
        if ($command->type==='world.pantry.action' && $command->payload['action']==='recall'
            && $this->db->getTableSchema('world_pantry_fare')) {
            $mine=(new Query())->select('trip_id')->from('world_pantry_fare')->where(['active_buyer'=>$command->userId]);
            $owners=array_merge($owners,FreightReceipt::parties($this->db,['or',['active_carrier'=>$command->userId],['id'=>$mine]]));
        }
        if ($command->type==='world.pantry.action' && $command->payload['action']==='finish'
            && $this->db->getTableSchema('world_pantry_job') && $this->db->getTableSchema('world_pantry_portion')) {
            $seller=(new Query())->select('p.owner_id')->from(['j'=>'world_pantry_job'])
                ->innerJoin(['p'=>'world_pantry_portion'],'p.id=j.portion_id AND p.world_id=j.world_id')
                ->where(['j.active_user'=>$command->userId,'j.operation'=>$command->payload['token'],
                    'j.intent'=>'buy','p.sale_op'=>null])->scalar($this->db);
            if ($seller) $owners[]=(int)$seller;
        }
        if ($command->type === 'world.market.trade' && $this->db->schema->getTableSchema('world_npc_market')) {
            $market = NpcMarket::counter($this->db, (int)($command->payload['city_id'] ?? 0));
            if ($market) $owners = array_merge($owners, [(int)$market['bot_user_id'], (int)$market['owner_user_id']]);
        }
        return $owners;
    }
}
