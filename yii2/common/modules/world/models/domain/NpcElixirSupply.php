<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\Locks;
use yii\db\{Connection, Query};

/** One ordinary inventory dose, delivered by a human request using the NPC's existing account and campsite. */
final class NpcElixirSupply
{
    private const ACTION_INTERVAL = 86400;
    private const VISIT_INTERVAL = 172800;
    private const REST = 3600;

    public function __construct(private readonly Connection $db) {}

    private function policy(): Query
    {
        return (new Query())->select('p.*')->from(['p' => 'world_npc_policy'])
            ->innerJoin(['r' => 'world_registry'], 'r.active_world_id=p.world_id')
            ->innerJoin(['u' => 'user'], 'u.id=p.bot_user_id')
            ->innerJoin(['n' => 'world_node'], 'n.id=p.site_node_id AND n.root_id=p.world_id AND n.owner_user_id=p.bot_user_id')
            ->where(['r.id' => 1, 'p.enabled' => 1, 'n.status' => 'active', 'u.username' => 'bot']);
    }

    /** Permission for the background character only. Interactive admission continues through RBAC. */
    public function resident(int $world, int $user): ?array
    {
        if (!isset($this->db->getTableSchema('world_npc_policy')->columns['elixir_supplied_at'])) return null;
        return $this->policy()->andWhere(['p.world_id' => $world, 'p.bot_user_id' => $user])->one($this->db) ?: null;
    }

    /** Called under the bot's owner lock and the world registry lock by maintenance or a delivery. */
    public function enroll(array $policy, int $now): void
    {
        $world = (int)$policy['world_id'];
        $bot = (int)$policy['bot_user_id'];
        $key = ['user_id' => $bot, 'world_id' => $world];
        (new ActorResolver($this->db))->player($bot);
        if ((new Query())->from('world_membership')->where($key)->exists($this->db)) return;
        $this->db->createCommand()->insert('world_membership', $key + ['starter_site_id' => (int)$policy['site_node_id'],
            'joined_at' => $now, 'grace_until' => $now + 86400])->execute();
        $member = (new Query())->from('world_membership')->where($key)->one($this->db);
        (new WorldNights($this->db, new WorldFlags($this->db, \Yii::$app->getModule('world'))))->joined($member);
    }

    public function deliver(int $visitor, bool $gameAction, int $now): bool
    {
        $db = $this->db;
        if ($visitor < 1 || !isset($db->getTableSchema('world_npc_policy')->columns['elixir_supplied_at'])) return false;
        $cutoff = $now - ($gameAction ? self::ACTION_INTERVAL : self::VISIT_INTERVAL);
        $due = $this->policy()->andWhere(['<>', 'p.bot_user_id', $visitor])
            ->andWhere(['or', ['p.elixir_supplied_at' => null], ['<=', 'p.elixir_supplied_at', $cutoff]]);
        // Most visits avoid all write locks and catalog reads.
        $candidate = (clone $due)->one($db);
        if (!$candidate) return false;
        return $db->transaction(function () use ($db, $candidate, $due, $now, $visitor, $gameAction) {
            $bot = (int)$candidate['bot_user_id'];
            $world = (int)$candidate['world_id'];
            $locks = new Locks($db);
            $locks->row('craft_meta', ['id' => 1]);
            $locks->owners([$bot]);
            $locks->row('world_registry', ['id' => 1]);
            $policy = $due->andWhere(['p.world_id' => $world, 'p.bot_user_id' => $bot])->one($db);
            if (!$policy) return false;
            $flags = new WorldFlags($db, \Yii::$app->getModule('world'));
            $cap = $flags->capabilities();
            if (!$cap['world_write'] || !$cap['storage_v2']) return false;
            $rules = EconomyRuntime::current($db)['profile']['automation'] ?? null;
            if (!$rules) return false;
            $key = ['user_id' => $bot, 'world_id' => $world];
            $this->enroll($policy,$now);
            $until = (int)(new Query())->from('world_automation')->where($key)->max('until_at', $db);
            $dose = (new Query())->from('world_automation_log')->where($key + ['kind' => 'dose'])->max('created_at', $db);
            $lastEnd = max($until, $dose === null ? 0 : (int)$dose + $rules['dose_seconds']);
            if ($now < $lastEnd + self::REST || AutomationElixir::count($db, $bot) > 0) return false;
            $op = bin2hex(random_bytes(16));
            $db->createCommand()->insert('game_operation', ['id' => $op, 'user_id' => $bot, 'type' => 'world.bot.elixir.supply', 'created_at' => $now])->execute();
            AutomationElixir::move($db, $bot, 1, $op);
            $db->createCommand()->update('world_npc_policy', ['elixir_supplied_at' => $now], ['id' => $policy['id']])->execute();
            CharacterAutomation::log($db, $world, $bot, 'elixir_received', null, $now,
                ['quantity' => 1, 'trigger' => $gameAction ? 'action' : 'visit', 'visitor_id' => $visitor]);
            return true;
        });
    }

    /** A full backpack or an unavailable world must not invalidate the player's completed request. */
    public static function onVisit(Connection $db, int $visitor, bool $gameAction): void
    {
        try {
            (new self($db))->deliver($visitor, $gameAction, time());
        } catch (\Throwable $error) {
            \Yii::warning('Bot elixir supply deferred (' . get_class($error) . ').', __METHOD__);
        }
    }
}
