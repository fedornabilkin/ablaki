<?php
use common\modules\world\domain\WorldName;
use common\modules\world\support\{Locks, WorldMigration};
use yii\db\{Expression, Query};

class m261202_060000_number_default_object_names extends WorldMigration
{
    public function safeUp()
    {
        if (!isset($this->db->getTableSchema('world_node')->columns['template_id'])) return;
        $this->db->transaction(function () {
            (new Locks($this->db))->row('world_registry', ['id' => 1]);
            $nodes = (new Query())->select(['n.id', 'n.code', 'n.name', 'n.label', 'template' => 't.name'])
                ->from(['n' => 'world_node'])->leftJoin(['t' => 'world_template'], 't.id=n.template_id')
                ->where(['<>', 'n.status', 'archived'])->orderBy('n.id');
            // Older purchases copied the house name into its unnamed room.
            $purchases = (new Query())->select(['r.id', 'room' => 'r.name', 'house' => 'b.name'])->from(['p' => 'world_premises_purchase'])
                ->innerJoin(['r' => 'world_node'], 'r.id=p.room_id')->innerJoin(['b' => 'world_node'], 'b.id=p.building_id')
                ->where('r.name=b.name');
            $copiedRooms = [];
            foreach ($purchases->each(200, $this->db) as $row) {
                if ($row['room'] === $row['house']) $copiedRooms[$row['id']] = true;
            }
            $changed = false;
            foreach ($nodes->each(200, $this->db) as $node) {
                $name = trim((string)$node['name']);
                $label = trim((string)$node['label']);
                // The old construction form prefilled the template. Preserve distinct user and map labels.
                if ($label !== '' && $label !== $name) continue;
                if (!isset($copiedRooms[$node['id']]) && $name !== '' && ($name !== $node['template'] ||
                    !preg_match('/^(build|camp|shelter|premises|construction|garden|mvp-stockpile)-/', $node['code']))) continue;
                $numbered = WorldName::automatic($node['template'] ?? (isset($copiedRooms[$node['id']]) ? 'Комната' : 'Объект'), (int)$node['id']);
                $this->db->createCommand()->update('world_node', ['name' => $numbered, 'label' => $numbered,
                    'revision' => new Expression('[[revision]]+1'), 'updated_at' => time()], ['id' => $node['id']])->execute();
                $changed = true;
            }
            if ($changed) $this->db->createCommand()->update('world_registry', ['content_revision' => new Expression('[[content_revision]]+1')], ['id' => 1])->execute();
        });
    }
}
