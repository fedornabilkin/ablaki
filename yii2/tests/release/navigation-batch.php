<?php
use common\modules\world\models\domain\{NpcInfrastructure, WorldAccessPolicy, WorldQuery};

require_once __DIR__ . '/fixtures/world-tree.php';

// Count policy reads rather than wall time on a shared CI runner.
(static function ($db) {
    $policy = (new NpcInfrastructure($db))->policy();
    $site = (int)$policy['site_node_id'];
    $view = new WorldQuery($db, new WorldAccessPolicy(9001));
    $cards = static fn() => FixtureNavigationVisitor::rows($view->snapshot($site));
    $logger = Yii::getLogger();
    $previous = [$logger->flushInterval, $logger->messages, $db->enableProfiling];
    try {
        $logger->flushInterval = 0;
        $logger->messages = [];
        $db->enableProfiling = true;
        $visible = $cards();
        $reads = array_filter($logger->getProfiling(), static fn($sql) =>
            preg_match('/FROM ["`]?world_npc_policy["`]? WHERE/i', $sql['info']));
    } finally {
        [$logger->flushInterval, $logger->messages, $db->enableProfiling] = $previous;
    }
    $sources = array_filter($visible, static fn($n) => in_array('public_work', $n->extensions ?? [], true));
    $workshops = array_filter($visible, static fn($n) => in_array('public_workspace', $n->extensions ?? [], true));
    $inn = array_filter($visible, static fn($n) => isset($n->details->inn_capacity));
    economyCheck(count($sources) > 1 && $workshops && $inn, 'navigation keeps sources, workshop and public inn');
    economyCheck(count($reads) === 1, 'one NPC policy read for all cards on one map, got ' . count($reads));
    $source = (int)array_key_first($sources);
    $outside = (new \yii\db\Query())->from('world_node')->where(['id'=>$policy['city_node_id']])->one($db);
    $outside['settings_json'] = '{"npc_role":"source"}';
    economyCheck(!(new NpcInfrastructure($db))->managed($outside, ['source']), 'a bot-owned node outside its site cannot impersonate a source');
    $tx = $db->beginTransaction();
    try {
        $db->createCommand()->update('world_node', ['owner_user_id'=>9001], ['id'=>$source])->execute();
        $changed = $cards();
        economyCheck(!in_array('public_work', $changed[$source]->extensions, true)
            && in_array('public_workspace', $changed[array_key_first($workshops)]->extensions, true),
            'same reader refreshes ownership and preserves other valid public services');
        $db->createCommand()->update('world_npc_policy', ['enabled'=>0], ['world_id'=>$policy['world_id']])->execute();
        $disabled = $cards();
        economyCheck(!in_array('public_workspace', $disabled[array_key_first($workshops)]->extensions, true)
            && !isset($disabled[array_key_first($inn)]->details->inn_capacity), 'policy revocation takes effect on the next snapshot');
    } finally {
        $tx->rollBack();
    }
})($db);
