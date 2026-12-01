<?php
use common\modules\world\modules\craft\models\domain\{EquipmentExposure,EquipmentInstances};
use common\modules\world\support\{Locks,WorldMigration};
use yii\db\Query;

class m261201_120000_character_automation extends WorldMigration
{
    public function safeUp()
    {
        $this->table('world_automation', [
            'world_id' => $this->integer()->notNull(), 'user_id' => $this->reference('user') . ' NOT NULL',
            'until_at' => $this->integer()->notNull()->defaultValue(0), 'tick_at' => $this->integer()->notNull()->defaultValue(0),
            'due_at' => $this->integer()->notNull()->defaultValue(0), 'carry' => $this->integer()->notNull()->defaultValue(0),
            'phase' => $this->string(48)->notNull()->defaultValue('idle'), 'target_id' => $this->integer(),
            'job_node' => $this->integer(), 'job_build' => $this->integer(), 'action_code' => $this->string(80),
            'hire_id' => $this->integer(), 'step_id' => $this->integer(), 'PRIMARY KEY ([[world_id]], [[user_id]])',
        ]);
        $this->index('automation_due', 'world_automation', ['world_id', 'due_at']);
        $this->index('automation_hires', 'world_automation', ['job_node', 'hire_id']);
        $this->table('world_automation_log', ['id' => $this->primaryKey(), 'world_id' => $this->integer()->notNull(),
            'user_id' => $this->reference('user') . ' NOT NULL', 'kind' => $this->string(48)->notNull(), 'node_id' => $this->integer(),
            'created_at' => $this->integer()->notNull(), 'facts_json' => $this->text()]);
        $this->index('automation_diary', 'world_automation_log', ['world_id', 'user_id', 'id']);
        $this->db->transaction(function () {
            (new Locks($this->db))->row('craft_meta',['id'=>1]);
            $bed = (new Query())->from('craft_item')->where(['code'=>'classic-bed'])->one($this->db);
            if (!$bed) return;
            $instances = new EquipmentInstances($this->db);
            $rows = (new Query())->from('craft_inventory')->where(['item_id'=>$bed['id']])->andWhere(['>','item_quantity',0])->orderBy('id');
            foreach ($rows->each(200,$this->db) as $row) {
                $known = array_column($instances->units((int)$row['id']),'id');
                $missing = (int)$row['item_quantity']-count($known);
                if ($missing <= 0) continue;
                $instances->create($row,$bed,$missing);
                $storage = (new Query())->from('craft_storage')->where(['id'=>$row['storage_id'],'kind'=>'placement'])->one($this->db);
                if ($storage && (new Query())->from('world_slot')->where(['storage_id'=>$storage['id'],'position'=>$row['slot']])->exists($this->db)) {
                    $new = array_diff(array_column($instances->units((int)$row['id']),'id'),$known);
                    (new EquipmentExposure($this->db))->location(array_values($new),$storage,(int)$row['slot']);
                }
            }
        });

    }
}
