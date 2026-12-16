<?php

use yii\db\Query;

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    $city = $api->city();
    $token = 'new-settler';
    $user = 9015;
    $db->createCommand()->insert('user', ['id' => $user, 'username' => 'NewSettler'])->execute();
    $db->createCommand()->insert('persone', ['id' => $user, 'user_id' => $user, 'credit' => '250.0000', 'balance' => '0.0000'])->execute();
    $db->createCommand()->insert('world_test_participant', ['user_id' => $user, 'cohort' => 'mvp-fixture', 'enabled' => 1, 'created_at' => time()])->execute();
    $auth = Yii::$app->authManager;
    $auth->assign($auth->getRole('world-tester'), $user);
    $first = $db->beginTransaction();
    try {
        $started = $api->direct('start', ['city_id' => $city], $token);
        $again = $api->direct('start', ['city_id' => $city], $token);
        economyCheck($started->node->id === $again->node->id && $started->build->node_id === $started->node->id, 'starting twice keeps a single site');
    } finally {
        $first->rollBack();
    }
    $member = $api->quoted('onboarding/join', ['settlement_id' => $city], $token, 'onboarding/preview');
    economyCheck($member->node->id === $member->onboarding->starter_site_id
        && (int)(new Query())->from('world_membership')->where(['user_id' => $user])->count('*', $db) === 1,
        'the joined player receives only the membership site');

    $home = $api->id('fixture-site');
    $api->quoted("nodes/$home/supplies-starter");
    $api->quoted("nodes/$home/supplies-gather");
    foreach (['starter', 'gather'] as $action) {
        economyCheck($api->request("nodes/$home/supplies-$action-preview", [], 'craft-test', 409)->code === 'SUPPLIES_ALREADY_CLAIMED',
            "a new quote cannot repeat $action");
    }
    $gather = $api->direct("objects/$api->site/gather");
    economyCheck(!$gather->gather_available && count($gather->gathered_items) > 0
        && $api->request("objects/$api->site/gather", [], 'fresh-member', 409, 'fixture-another-gather')->code === 'SUPPLIES_ALREADY_CLAIMED',
        'gather closes the daily allowance for a new key');
};
