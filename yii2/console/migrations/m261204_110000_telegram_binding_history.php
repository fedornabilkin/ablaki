<?php

use common\services\auth\TelegramBindings;
use yii\db\{Migration, Query};

final class m261204_110000_telegram_binding_history extends Migration
{
    public function up()
    {
        $owners = TelegramBindings::OWNERS;
        $history = TelegramBindings::HISTORY;
        if (!$this->db->getTableSchema($owners,true)) {
            $this->createTable($owners, [
                'identity_hash'=>$this->string(64)->append('PRIMARY KEY'),
                'identity_id'=>$this->bigInteger()->unique(),
                'owner_id'=>$this->bigInteger(),
            ]);
        }
        if (!$this->db->getTableSchema($history,true)) {
            $this->createTable($history, [
                'id'=>$this->primaryKey(), 'identity_hash'=>$this->string(64)->notNull(),
                'user_id'=>$this->bigInteger(), 'username'=>$this->string(64), 'event'=>$this->string(24)->notNull(), 'created_at'=>$this->integer()->notNull(),
            ]);
        }

        if (!array_filter($this->db->schema->getTableIndexes($history,true), static fn($index) => $index->name === 'ix_tg_binding_history_user')) {
            $this->createIndex('ix_tg_binding_history_user',$history,['user_id','id']);
        }

        // Completed requests expire quickly. An unobserved unlink generation cannot prove sole ownership.
        $this->db->transaction(function () use ($owners,$history) {
            $evidence = [];
            foreach ((new Query())->from('{{%telegram_auth_request}}')->where(['status'=>'completed'])->each(500,$this->db) as $row) {
                if (!$row['subject'] || !$row['result_user_id']) continue;
                $key = TelegramBindings::key($row['subject']);
                $evidence[$key]['users'][$row['result_user_id']] = true;
                $evidence[$key]['generations'][(int)$row['identity_revision']] = true;
            }
            if ($this->db->getTableSchema('world_telegram_reward')) {
                foreach ((new Query())->select(['identity_hash','user_id'])->from('world_telegram_reward')->each(500,$this->db) as $reward) {
                    $evidence[$reward['identity_hash']]['users'][$reward['user_id']] = true;
                }
            }
            foreach ((new Query())->from('{{%auth_identity}}')->where(['provider'=>'telegram'])->each(500,$this->db) as $identity) {
                $key = TelegramBindings::key($identity['subject']);
                if (!$identity['user_id'] && !$identity['revision'] && !isset($evidence[$key])) continue;
                $revision = (int)$identity['revision'];
                if ($identity['user_id']) {
                    $evidence[$key]['users'][$identity['user_id']] = true;
                }
                $evidence[$key]['id'] = $identity['id'];
                for ($i=0; $i<$revision; $i++) {
                    if (!isset($evidence[$key]['generations'][$i])) { $evidence[$key]['uncertain'] = true; break; }
                }
            }
            foreach ($evidence as $key=>$entry) {
                if ((new Query())->from($owners)->where(['identity_hash'=>$key])->exists($this->db)) continue;
                $users = array_keys($entry['users'] ?? []);
                $owner = count($users) === 1 && empty($entry['uncertain']) ? $users[0] : null;
                $this->insert($owners,['identity_hash'=>$key,'identity_id'=>$entry['id'] ?? null,'owner_id'=>$owner]);
                foreach ($users ?: [null] as $user) {
                    $this->insert($history,['identity_hash'=>$key,'user_id'=>$user,
                        'event'=>$owner === null ? 'legacy_uncertain' : 'legacy_binding','created_at'=>time()]);
                }
            }
        });
    }

    public function down() { return false; }
}
