<?php

use common\modules\world\support\WorldMigration;

class m261202_040000_index_outbox_subscriptions extends WorldMigration
{
    public function safeUp()
    {
        $this->index('idx_game_outbox_type_pending', 'game_outbox', ['event_type', 'dispatched_at']);
    }
}
