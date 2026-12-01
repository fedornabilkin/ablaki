<?php
use common\modules\world\models\domain\AbsenceSummary;
use common\modules\world\support\{Locks, WorldMigration};
use yii\db\{Expression, Query};

class m261202_000000_absence_notifications extends WorldMigration
{
    public function safeUp()
    {
        $this->db->transaction(function () {
            $registry = (new Locks($this->db))->row('world_registry', ['id'=>1]);
            if (empty($registry['active_world_id'])) return;
            $latest = (new Query())->select(new Expression('MAX(id)'))->from('world_absence')
                ->where(['world_id'=>$registry['active_world_id']])->groupBy('user_id');
            $rows = (new Query())->select(['id','user_id'])->from('world_absence')->where(['id'=>$latest,'read_log'=>null]);
            foreach ($rows->all($this->db) as $period) {
                AbsenceSummary::enqueue($this->db,(int)$period['user_id'],(int)$period['id']);
            }
        });
    }
}
