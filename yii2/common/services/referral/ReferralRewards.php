<?php
namespace common\services\referral;

use common\modules\world\support\Locks;
use common\services\user\CreditLedger;
use yii\db\{Connection, Expression, Query};

final class ReferralRewards
{
    private const DELAY = 48 * 3600;

    public function __construct(private readonly Connection $db) {}

    /** One relation at a time. All recipients are locked in the same order as game commands. */
    public function process(int $user, int $now): void
    {
        $this->db->transaction(function () use ($user, $now) {
            $locks = new Locks($this->db);
            $link = $locks->row('referral_link',['user_id'=>$user]);
            if (!$link || $link['review'] !== 'active') return;
            $owner = (int)$link['owner_id'];
            $ancestor = (int)$link['ancestor_id'];
            $locks->owners(array_filter([$user,$owner,$ancestor]), false);
            $program = new Invitations($this->db);
            if (!$program->eligible($user,false,$now) || !$program->eligible($owner,true,$now)) return;
            $actions = $program->actions($user, $now)->andWhere(['>=','created_at',(int)$link['registered_at']]);
            if (!$link['qualified_at']) {
                if ((clone $actions)->count('*',$this->db) < 3) return;
                $this->db->createCommand()->update('referral_link',['qualified_at'=>$now],['user_id'=>$user])->execute();
                $this->schedule($user,$owner,'qualified','direct',100,10,$now);
                $this->schedule($user,$user,'qualified','newcomer',50,5,$now);
                if ($ancestor && $program->eligible($ancestor,true,$now)) $this->schedule($user,$ancestor,'qualified','second',25,3,$now);
            }
            if ((clone $actions)->andWhere(['>=','created_at',(int)$link['registered_at'] + 7*86400])->exists($this->db)) {
                $this->schedule($user,$owner,'week','direct',25,3,$now);
                $this->schedule($user,$user,'week','newcomer',25,2,$now);
            }
            if ((new Query())->from(['p'=>'actor_profession'])->innerJoin(['a'=>'game_actor'],'a.id=p.actor_id')
                ->where(['a.user_id'=>$user,'a.kind'=>'player'])->andWhere(['>=','p.level',3])->exists($this->db)) {
                $this->schedule($user,$owner,'level3','direct',0,5,$now);
            }
            $due = (new Query())->from('referral_reward')->where(['invitee_id'=>$user,'status'=>'pending'])
                ->andWhere(['<=','due_at',$now])->orderBy('id')->all($this->db);
            foreach ($due as $award) {
                $recipient = (int)$award['recipient_id'];
                if ($award['role'] === 'second' && !$program->eligible($recipient,true,$now)) continue;
                $rating = $this->cappedRating($recipient,(int)$award['rating'],$now);
                $this->payment($award,(int)$award['credits'],$rating,$now,false);
                $this->db->createCommand()->update('referral_reward',['status'=>'released','released_at'=>$now,'paid_rating'=>$rating],['id'=>$award['id']])->execute();
            }
        });
    }

    private function schedule(int $child, int $recipient, string $event, string $role, int $credits, int $rating, int $now): void
    {
        $this->db->createCommand()->upsert('referral_reward',['invitee_id'=>$child,'recipient_id'=>$recipient,'event'=>$event,
            'role'=>$role,'credits'=>$credits,'rating'=>$rating,'due_at'=>$now+self::DELAY,'status'=>'pending'],false)->execute();
    }

    private function cappedRating(int $recipient, int $requested, int $now): int
    {
        $local = (new \DateTimeImmutable('@'.$now))->setTimezone(new \DateTimeZone('Europe/Moscow'))->setTime(0,0);
        $paid = (new Query())->from('referral_reward')->where(['recipient_id'=>$recipient])->andWhere(['<=','released_at',$now]);
        $day = (int)(clone $paid)->andWhere(['>=','released_at',$local->getTimestamp()])->sum('paid_rating',$this->db);
        $month = (int)$paid->andWhere(['>=','released_at',$local->modify('first day of this month')->getTimestamp()])->sum('paid_rating',$this->db);
        return max(0,min($requested,100-$day,1000-$month));
    }

    private function payment(array $award, int $credits, int $rating, int $now, bool $reverse): void
    {
        $user = (int)$award['recipient_id'];
        $reason = ($reverse ? 'Отзыв' : 'Награда').' по приглашению #'.$award['id'];
        $ledger = new CreditLedger($this->db);
        if ($credits) $ledger->change($user,$credits,'referral',$reason);
        if (!$rating) return;
        $person = $ledger->lock('persone',['user_id'=>$user]);
        if (!$person) throw new \RuntimeException('Missing rating account.');
        $this->db->createCommand()->update('persone',['rating'=>new Expression('COALESCE([[rating]],0) + :delta',[':delta'=>$rating])],['user_id'=>$user])->execute();
        $balance = (new Query())->select('rating')->from('persone')->where(['user_id'=>$user])->scalar($this->db);
        $this->db->createCommand()->insert('history_rating',['user_id'=>$user,'rating'=>$balance,'rating_up'=>$rating,
            'type'=>'referral','comment'=>$reason,'created_at'=>$now])->execute();
    }

    public function reject(int $user, string $reason, int $now): void
    {
        if (trim($reason)==='' || mb_strlen($reason)>255) throw new \InvalidArgumentException('Укажите основание проверки (до 255 символов).');
        $this->db->transaction(function () use ($user,$reason,$now) {
            $locks = new Locks($this->db);
            $link = $locks->row('referral_link',['user_id'=>$user]);
            if (!$link) throw new \InvalidArgumentException('Нет такой связи.');
            if ($link['review']==='rejected') return;
            $locks->owners(array_filter([$user,$link['owner_id'],$link['ancestor_id']]),false);
            foreach ((new Query())->from('referral_reward')->where(['invitee_id'=>$user])->all($this->db) as $award) {
                $released = $award['status']==='released';
                if ($released) $this->payment($award,-(int)$award['credits'],-(int)$award['paid_rating'],$now,true);
                $this->db->createCommand()->update('referral_reward',['status'=>$released?'revoked':'rejected','reversed_at'=>$now],['id'=>$award['id']])->execute();
            }
            $this->db->createCommand()->update('referral_link',['review'=>'rejected','reason'=>trim($reason)],['user_id'=>$user])->execute();
        });
    }
}
