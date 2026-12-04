<?php
namespace common\services\referral;

use common\services\auth\TelegramBindings;
use yii\db\{Connection, Query};
use yii\web\BadRequestHttpException;

final class ReferralDashboard
{
    public function __construct(private readonly Connection $db) {}

    public function read(int $user, string $view, int $page, string $search = '', int $level = 0): array
    {
        $size = 20;
        $account = (new Query())->from('user')->where(['id'=>$user])->one($this->db);
        $member = (new Query())->from('referral_member')->where(['user_id'=>$user])->one($this->db);
        $personal = (new Query())->from('referral_reward')->where(['recipient_id'=>$user]);
        $totals = ['pending'=>0,'released'=>0,'revoked'=>0];
        foreach ((clone $personal)->select(['status','amount'=>'SUM(credits)'])->groupBy('status')->all($this->db) as $row) {
            if (isset($totals[$row['status']])) $totals[$row['status']] = (int)$row['amount'];
        }
        if ($view === 'people') {
            $query = (new Query())->select(['p.user_id','u.username','p.refovod','l.registered_at','l.qualified_at','l.review','telegram_ok'=>'tg.user_id','actor_id'=>'a.id','award_status'=>'w.status'])
                ->from(['p'=>'persone'])->innerJoin(['u'=>'user'],'u.id=p.user_id')->leftJoin(['l'=>'referral_link'],'l.user_id=p.user_id')
                ->leftJoin(['tg'=>TelegramBindings::verifiedUsers()],'tg.user_id=p.user_id')->leftJoin(['a'=>'game_actor'],'a.user_id=p.user_id')
                ->leftJoin(['w'=>'referral_reward'],"w.invitee_id=p.user_id AND w.event='qualified' AND w.role='newcomer'")
                ->leftJoin(['parent'=>'persone'],'parent.user_id=p.refovod');
            $direct = ['p.refovod'=>$user];
            $second = ['and',['parent.refovod'=>$user],['<>','p.refovod',$user]];
            $query->where(match($level) {1=>$direct,2=>$second,default=>['or',$direct,$second]})
                ->andWhere(['<>','p.user_id',$user])->andFilterWhere(['like','u.username',$search])->orderBy(['p.user_id'=>SORT_DESC]);
        } elseif ($view === 'rewards') {
            $query = (new Query())->select(['r.id','r.event','r.role','r.credits','r.rating','r.paid_rating','r.status','r.due_at','r.released_at','r.reversed_at','u.username'])
                ->from(['r'=>'referral_reward'])->innerJoin(['u'=>'user'],'u.id=r.invitee_id')
                ->where(['r.recipient_id'=>$user])->andFilterWhere(['like','u.username',$search])->orderBy(['r.id'=>SORT_DESC]);
        } elseif ($view === 'prizes') {
            $query = (new Query())->select(['p.id','c.week','c.title','c.starts_at','c.ends_at','c.fund_json','p.place','p.score','p.awarded_at','p.claimed_at','p.operation_id','p.contents'])
                ->from(['p'=>'referral_prize'])->innerJoin(['c'=>'referral_contest'],'c.id=p.contest_id')->where(['p.user_id'=>$user])->orderBy(['p.id'=>SORT_DESC]);
        } else throw new BadRequestHttpException('Неизвестный раздел.');
        $total = (int)(clone $query)->count('*',$this->db);
        $items = $query->limit($size)->offset(($page-1)*$size)->all($this->db);
        foreach ($items as &$row) {
            if ($view==='people') {
                $row['level'] = (int)$row['refovod'] === $user ? 1 : 2;
                $row['status'] = match (true) {
                    !$row['registered_at'] => 'legacy',
                    $row['review']==='hold' => 'hold',
                    $row['review']==='rejected' => $row['award_status'] === 'revoked' ? 'revoked' : 'rejected',
                    !$row['telegram_ok'] && $row['award_status'] !== 'released' => 'telegram_pending',
                    $row['award_status'] !== null => $row['award_status'],
                    !$row['actor_id'] => 'verified',
                    default => 'character_created'
                };
                unset($row['refovod'],$row['review'],$row['award_status'],$row['telegram_ok'],$row['actor_id']);
            }
            if ($view==='prizes') {
                $row['items'] = $row['claimed_at'] ? json_decode($row['contents'],true,16,JSON_THROW_ON_ERROR) : null;
                $fund = json_decode($row['fund_json'] ?? 'null',true,16,JSON_THROW_ON_ERROR);
                $row['item_names'] = $row['items'] ? array_intersect_key($fund['names'] ?? [],$row['items']) : null;
                unset($row['contents'],$row['fund_json']);
            }
        }
        $via = (new Query())->from(['l'=>'referral_link'])->innerJoin(['u'=>'user'],'u.id=l.owner_id')
            ->select('u.username')->where(['l.user_id'=>$user])->scalar($this->db);
        $confirmed = (new TelegramBindings($this->db))->verified($user);
        $connected = $confirmed || (new Query())->from('{{%auth_identity}}')->where(['provider'=>'telegram','user_id'=>$user])->exists($this->db);
        return ['items'=>$items,'page'=>$page,'pages'=>(int)ceil($total/$size),'total'=>$total,'totals'=>$totals,
            'username'=>$account['username'],'wall_path'=>(new PublicWall($this->db))->path($user,$account['username']),'inviter'=>$via ?: null,'enabled'=>(bool)($member['enabled'] ?? true),
            'verified'=>$confirmed, 'telegram_status'=>$confirmed ? 'confirmed' : ($connected ? 'unverified_history' : 'unlinked'),
            'has_email'=>!empty($account['email']), 'can_invite'=>(new Invitations($this->db))->eligible($user,true,time())];
    }
}
