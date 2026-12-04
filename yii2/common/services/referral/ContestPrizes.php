<?php
namespace common\services\referral;

use common\modules\world\models\Command;
use common\modules\world\modules\craft\models\domain\CraftStorage;
use common\modules\world\support\Locks;
use yii\db\{Connection, Query};
use yii\web\{ConflictHttpException, NotFoundHttpException};

final class ContestPrizes
{
    /** Equal chances per box. Placeable objects use their existing portable catalogue item. */
    private const BOXES = [
        ['classic-log'=>5, 'classic-water'=>10],
        ['world-travel-ration'=>2],
        ['classic-bed'=>1],
    ];

    public function __construct(private readonly Connection $db) {}

    /** A run can be retried after any interruption, even for an empty week. */
    public function close(string $monday, int $now): int
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d',$monday,new \DateTimeZone('Europe/Moscow'));
        if (!$start || $start->format('Y-m-d') !== $monday || $start->format('N') !== '1' || $start->modify('+1 week')->getTimestamp() > $now) {
            throw new \InvalidArgumentException('Укажите понедельник завершившейся недели по Москве (ГГГГ-ММ-ДД).');
        }
        return $this->db->transaction(function () use ($monday,$start,$now) {
            $this->db->createCommand()->upsert('referral_contest',['week'=>$monday,'closed_at'=>0],false)->execute();
            $round = (new Locks($this->db))->row('referral_contest',['week'=>$monday]);
            if ((int)$round['closed_at'] !== 0) return (int)$round['id'];
            $winners = (new Query())->select(['r.recipient_id','score'=>'COUNT(*)','first_release'=>'MIN(r.released_at)'])
                ->from(['r'=>'referral_reward'])->innerJoin(['u'=>'user'],'u.id=r.recipient_id')
                ->where(['r.event'=>'qualified','r.role'=>'direct','r.status'=>'released','u.blocked_at'=>null])
                ->andWhere(['>=','r.released_at',$start->getTimestamp()])->andWhere(['<','r.released_at',$start->modify('+1 week')->getTimestamp()])
                ->groupBy('r.recipient_id')->orderBy(['score'=>SORT_DESC,'first_release'=>SORT_ASC,'r.recipient_id'=>SORT_ASC])->limit(3)->all($this->db);
            foreach ($winners as $index=>$winner) {
                $items = self::BOXES[random_int(0,count(self::BOXES)-1)];
                $this->db->createCommand()->insert('referral_prize',['contest_id'=>$round['id'],'place'=>$index+1,
                    'user_id'=>$winner['recipient_id'],'score'=>$winner['score'],'awarded_at'=>$now,'contents'=>json_encode($items,JSON_THROW_ON_ERROR)])->execute();
            }
            $this->db->createCommand()->update('referral_contest',['closed_at'=>$now],['id'=>$round['id']])->execute();
            return (int)$round['id'];
        });
    }

    public function claim(int $user, int $prize): array
    {
        // The business identity survives browser/device changes and lost responses.
        return Command::run($user,'referral-prize-claim-'.$prize,'referral.prize.claim',['prize_id'=>$prize],
            fn(string $operation) => $this->deliver($user,$prize,$operation));
    }

    public function deliver(int $user, int $prize, string $operation): array
    {
        $row = (new Locks($this->db))->row('referral_prize',['id'=>$prize,'user_id'=>$user]);
        if (!$row) throw new NotFoundHttpException('Такого приза нет.');
        $items = json_decode($row['contents'],true,16,JSON_THROW_ON_ERROR);
        if (!$row['claimed_at']) {
            $store = new CraftStorage($this->db);
            $store->operationId = $operation;
            foreach ($items as $code=>$quantity) {
                $item = (new Query())->from('craft_item')->where(['code'=>$code,'active'=>1])->one($this->db);
                if (!$item) throw new ConflictHttpException('Предмет приза временно недоступен. Ящик сохранён.');
                $store->move($user,$item,$quantity);
            }
            $row['claimed_at'] = time();
            $row['operation_id'] = $operation;
            $this->db->createCommand()->update('referral_prize',['claimed_at'=>$row['claimed_at'],'operation_id'=>$operation],['id'=>$prize])->execute();
        }
        return ['prize_id'=>$prize,'claimed_at'=>(int)$row['claimed_at'],'operation_id'=>$row['operation_id'],'items'=>$items];
    }
}
