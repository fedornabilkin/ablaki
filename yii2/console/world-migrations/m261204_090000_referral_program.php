<?php
use common\modules\world\support\WorldDomainMigration;

final class m261204_090000_referral_program extends WorldDomainMigration
{
    public function safeUp()
    {
        $this->domain('referral_handle', ['name'=>$this->string(24)->notNull(),'name_key'=>$this->string(24)->notNull(),
            'created_at'=>$this->integer()->notNull()], ['user_id'=>['user']], [['name_key']], [['user_id','id']]);
        $this->domain('referral_member', [
            'enabled' => $this->smallInteger()->notNull()->defaultValue(1),
            'verified_email' => $this->string(254), 'email_hash' => $this->string(64),
            'challenge_email' => $this->string(254), 'challenge_hash' => $this->string(64), 'sent_at' => $this->integer(),
        ], ['user_id' => ['user']], [['email_hash']], [], ['user_id']);
        $this->domain('referral_visit', [
            'token_hash' => $this->string(64)->notNull(), 'expires_at' => $this->integer()->notNull(),
        ], ['owner_id' => ['user']], [], [['expires_at']], ['token_hash']);
        $this->domain('referral_link', [
            'registered_at' => $this->integer()->notNull(), 'qualified_at' => $this->integer(),
            'review' => $this->string(20)->notNull()->defaultValue('active'), 'reason' => $this->string(255),
        ], ['user_id' => ['user'], 'owner_id' => ['user'], 'ancestor_id' => ['user','id',false]], [], [['owner_id'],['ancestor_id'],['qualified_at']], ['user_id']);
        $this->domain('referral_reward', [
            'event' => $this->string(24)->notNull(), 'role' => $this->string(12)->notNull(),
            'credits' => $this->integer()->notNull(), 'rating' => $this->integer()->notNull(),
            'paid_rating' => $this->integer()->notNull()->defaultValue(0), 'due_at' => $this->integer()->notNull(),
            'status' => $this->string(20)->notNull(), 'released_at' => $this->integer(), 'reversed_at' => $this->integer(),
        ], ['invitee_id' => ['referral_link','user_id'], 'recipient_id' => ['user']], [['invitee_id','event','role']], [['recipient_id','released_at'],['status','due_at']]);
        $this->domain('referral_contest', ['week' => $this->string(10)->notNull(), 'closed_at' => $this->integer()->notNull()], [], [['week']]);
        $this->domain('referral_prize', [
            'place' => $this->integer()->notNull(), 'score' => $this->integer()->notNull(),
            'contents' => $this->text()->notNull(), 'awarded_at' => $this->integer()->notNull(), 'claimed_at' => $this->integer(),
        ], ['contest_id' => ['referral_contest'], 'user_id' => ['user'], 'operation_id' => ['game_operation','id',false]],
            [['contest_id','user_id'], ['contest_id','place'], ['operation_id']], [['user_id','id']]);
    }
}
