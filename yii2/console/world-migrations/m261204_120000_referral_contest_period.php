<?php
use common\modules\world\support\WorldMigration;

final class m261204_120000_referral_contest_period extends WorldMigration
{
    public function safeUp()
    {
        foreach (['title'=>$this->string(120), 'starts_at'=>$this->integer(), 'ends_at'=>$this->integer(), 'fund_json'=>$this->text()] as $column=>$type) {
            if (!$this->db->getTableSchema('referral_contest',true)->getColumn($column)) $this->addColumn('referral_contest',$column,$type);
        }
        $this->index('ux_referral_contest_period','referral_contest',['starts_at','ends_at'],true);
        $this->index('ix_referral_contest_due','referral_contest',['closed_at','ends_at']);
    }
}
