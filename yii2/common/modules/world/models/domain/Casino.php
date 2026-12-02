<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

final class Casino
{
    public const CODE = 'npc-bot-casino';

    public function __construct(private readonly Connection $db) {}

    public function building(): array
    {
        $db = $this->db;
        $node = $db->getTableSchema('world_npc_policy') ? (new Query())->select('n.*')->from(['n' => 'world_node'])
            ->innerJoin(['p' => 'world_npc_policy'], 'p.site_node_id=n.parent_id AND p.world_id=n.root_id AND p.bot_user_id=n.owner_user_id')
            ->innerJoin(['r' => 'world_registry'], 'r.active_world_id=p.world_id')
            ->where(['r.id' => 1, 'p.enabled' => 1, 'n.code' => self::CODE, 'n.status' => 'active',
                'n.node_type' => 'BUILDING', 'n.operational_status' => 'active'])->one($db) : null;
        if (!$node || NpcInfrastructure::role($node) !== 'casino' || !NodeAvailability::activePath($db, (int)$node['id'])) {
            throw new GameError('CASINO_UNAVAILABLE', 'Казино на стоянке бота сейчас закрыто.', 404);
        }
        return $node;
    }

    public function requireNodeEntry(int $user, string $code): void
    {
        if ($code === self::CODE) $this->requireEntry($user, $this->building());
    }

    public function requireEntry(int $user, array $node): void
    {
        $hp = WorldFood::hitPoints($this->db, (int)$node['root_id'], $user);
        $funded = (new Query())->from('persone')->where(['user_id' => $user])->andWhere(['>', 'credit', 0])->exists($this->db);
        if ($user <= 0 || $hp !== 100 || !$funded) {
            throw new GameError('CASINO_ENTRY_DENIED', 'Для входа в казино нужны 100% здоровья и положительный остаток кредитов (Cr).', 403);
        }
    }

    public function requireGames(int $user): void
    {
        $this->requireEntry($user, $this->requireVisit($user));
    }

    public function requireVisit(int $user): array
    {
        $node = $this->building();
        EconomyRuntime::requireAccess($this->db, $user);
        $location = (new WorldPresence($this->db))->current($user);
        if ($location['node_id'] !== (int)$node['id']) {
            throw new GameError('CASINO_VISIT_REQUIRED', 'Чтобы играть, дойдите до казино на стоянке бота.', 403);
        }
        return $node;
    }
}
