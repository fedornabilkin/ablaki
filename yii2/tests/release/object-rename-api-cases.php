<?php

use common\modules\world\models\Node;
use yii\db\Connection;

function checkObjectRenameApiCases(Connection $db, string $token): void
{
    $tx = $db->beginTransaction();
    try {
        $node = Node::requireOne(['code' => 'source-mini-storage']);
        $id = (int)$node->id;
        $initialName = $node->name;
        $db->createCommand()->update('world_node', ['owner_user_id' => 9001], ['id' => $id])->execute();
        $rename = static function (int $id, string $expected, string $name, string $key, int $want) use ($token) {
            [$status, , $result] = fixtureApiRequest('POST', "v1/world/objects/$id/rename", $token, [],
                ['expected_name' => $expected, 'name' => $name], ['Idempotency-Key' => $key]);
            if ($status !== $want) throw new RuntimeException("Object rename: expected $want, received $status");
            return $result;
        };

        $saved = $rename($id, $initialName, "  Северный\u{00a0}  склад  ", 'fixture-rename-first', 200);
        economyCheck($saved->node->id === $id && $saved->node->name === 'Северный склад'
            && in_array($id, $saved->changed_node_ids, true), 'owner renames a placed storage and Unicode spaces are normalized');
        $again = $rename($id, $initialName, 'Северный склад', 'fixture-rename-first', 200);
        economyCheck(is_string($saved->operation_id) && $again->operation_id === $saved->operation_id && $again == $saved,
            'retry returns the original rename receipt even after the name has changed');
        economyCheck($rename($id, $initialName, 'Другой склад', 'fixture-rename-stale', 409)->code === 'NODE_NAME_CHANGED',
            'another edit based on the old name is rejected');
        economyCheck($rename($id, 'Северный склад', 'Склад<1>', 'fixture-rename-invalid', 422)->code === 'INVALID_WORLD_NAME',
            'invalid characters are rejected before changing the name');
        [$status, , $current] = fixtureApiRequest('GET', "v1/world/objects/$id", $token);
        economyCheck($status === 200 && $current->name === 'Северный склад', 'object read returns the persisted name after rejected edits');

        $automatic = $rename($id, 'Северный склад', '   ', 'fixture-rename-automatic', 200);
        economyCheck($automatic->node->name === $node->template->name . ' №' . $id
            && Node::requireOne($id)->label === $automatic->node->name, 'blank name restores the template label with this object’s ID');

        $db->createCommand()->update('world_node', ['owner_user_id' => 9002], ['id' => $id])->execute();
        economyCheck($rename($id, $automatic->node->name, 'Чужой склад', 'fixture-rename-foreign', 403)->code === 'OWNER_REQUIRED'
            && Node::requireOne($id)->name === $automatic->node->name, 'the previous owner cannot rename a transferred storage');
    } finally {
        $tx->rollBack();
    }
}
