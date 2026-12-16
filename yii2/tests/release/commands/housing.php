<?php

return static function (WorldCommandCases $api): void {
    $db = $api->db;
    if ($api->forest !== null) {
        $api->manager();
        $api->fund($api->site);
        $input = ['offer_id' => $api->houseOffer()];
        $path = "nodes/$api->site/premises-buy";
        $quote = $api->request("$path-preview", $input);
        $balances = static fn() => (new \yii\db\Query())->from('economy_account')->orderBy('id')->all($db);
        $before = $balances();
        $denied = $api->request($path, $input + ['quote_id' => $quote->quote_id, 'request_key' => 'fixture-old-house-denied',
            'expected_revisions' => (array)$quote->expected_revisions], 'fresh-member', 409);
        economyCheck($denied->code === 'BUILD_REQUIRED' && $before === $balances()
            && !(new \yii\db\Query())->from('game_quote')->where(['id' => $quote->quote_id])->andWhere(['not', ['operation_id' => null]])->exists($db),
            'old ready-house purchase cannot bypass construction, spend a budget or consume the quote');
        return;
    }
    $city = $api->city();
    $db->createCommand()->insert('game_actor', ['user_id' => 9001, 'kind' => 'player'])->execute();
    $home = $api->buyHouse();
    $path = "nodes/$home->room_id";
    $api->quoted("$path/housing-lodge", ['replace_current' => true]);
    $leave = $api->quoted("$path/housing-leave");
    economyCheck(in_array($home->room_id, $leave->changed_node_ids, true)
        && in_array($home->building_id, $leave->changed_node_ids, true), 'lodging changes both room and house');
    $offer = (int)(new \yii\db\Query())->from('world_premises_offer')->where(['settlement_id' => $city, 'status' => 'published'])->max('id', $db);
    $api->quoted("nodes/$city/premises-withdraw", ['offer_id' => $offer]);
    $withdrawn = $api->request("nodes/$api->site/premises-buy-preview", ['offer_id' => $offer], 'craft-test', 404);
    economyCheck($withdrawn->code === 'PREMISES_OFFER_UNAVAILABLE', 'a withdrawn offer cannot be purchased again');
};
