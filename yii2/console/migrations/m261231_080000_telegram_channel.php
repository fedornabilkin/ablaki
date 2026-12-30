<?php
use yii\db\{Migration, Query};

/** No enrolment or inventory writes during upgrade. Keep receipts across world resets. */
final class m261231_080000_telegram_channel extends Migration
{
    public function safeUp()
    {
        $config = [
            'revision'=>$this->integer()->notNull(), 'version'=>$this->integer()->notNull(),
            'enabled'=>$this->boolean()->notNull(), 'channel_id'=>$this->string(17)->notNull(),
            'url'=>$this->string(128)->notNull(), 'items_json'=>$this->text()->notNull(),
        ];
        $identity = [
            'user_id'=>$this->integer()->notNull(), 'identity_hash'=>$this->string(64)->notNull(),
            'version'=>$this->integer()->notNull(), 'revision'=>$this->integer()->notNull(),
            'channel_id'=>$this->string(17)->notNull(), 'bot_id'=>$this->string(16)->notNull(),
        ];
        $tables = [
            'telegram_campaign'=>['id'=>$this->integer()->notNull()->append('PRIMARY KEY'),
                'retry_at'=>$this->integer()->notNull()->defaultValue(0)] + $config,
            'telegram_campaign_log'=>$config + ['actor_id'=>$this->integer()->notNull(),
                'created_at'=>$this->integer()->notNull(), 'PRIMARY KEY (revision)'],
            'telegram_channel_check'=>$identity + ['identity_id'=>$this->integer()->notNull(),
                'binding_revision'=>$this->integer()->notNull(), 'proof'=>$this->string(32)->notNull(),
                'expires_at'=>$this->integer()->notNull(), 'PRIMARY KEY (user_id)'],
            'telegram_channel_receipt'=>$identity + ['operation_id'=>$this->string(64)->notNull()->unique(),
                'items_json'=>$this->text()->notNull(), 'created_at'=>$this->integer()->notNull(),
                'PRIMARY KEY (version, user_id)', 'UNIQUE (version, identity_hash)'],
        ];
        foreach ($tables as $name=>$columns) {
            if (!$this->db->schema->getTableSchema($name, true)) {
                $this->createTable($name, $columns, $this->db->driverName === 'mysql' ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : null);
            }
        }
        if (!(new Query())->from('telegram_campaign')->where(['id'=>1])->exists($this->db)) {
            $this->insert('telegram_campaign', ['id'=>1,'revision'=>0,'version'=>0,'enabled'=>false,'channel_id'=>'','url'=>'','items_json'=>'{}']);
        }
    }

    public function safeDown() { return false; }
}
