<?php
namespace common\services\referral;

use common\modules\world\models\Command;
use common\modules\world\modules\craft\models\domain\CraftStorage;
use common\modules\world\support\Locks;
use yii\db\{Connection, Query};
use yii\web\{ConflictHttpException, NotFoundHttpException};

final class ContestPrizes
{
    /** One composition per weekly draw. The place determines its quantity. */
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
            if (!$round['fund_json']) {
                $catalog = ContestFund::catalog($this->db);
                $available = array_values(array_filter(self::BOXES,static function (array $basket) use ($catalog) {
                    foreach ($basket as $code=>$quantity) {
                        if (empty($catalog[$code]['price'])) return false;
                    }
                    return true;
                }));
                if (!$available) throw new \RuntimeException('Для недельного конкурса нет активных наборов с ценой.');
                $basket = $available[random_int(0,count($available)-1)];
                $fund = ContestFund::calculate($catalog,array_fill(1,3,$basket));
                $settings = ['starts_at'=>$start->getTimestamp(),'ends_at'=>$start->modify('+1 week')->getTimestamp(),
                    'title'=>'Недельный конкурс','fund_json'=>json_encode($fund,JSON_THROW_ON_ERROR)];
                $this->db->createCommand()->update('referral_contest',$settings,['id'=>$round['id']])->execute();
                $round = array_replace($round,$settings);
            }
            $this->award($round,$now);
            return (int)$round['id'];
        });
    }

    /** A published period and its valuation are immutable. Repeated publication cannot create a second draw. */
    public function schedule(string $title, int $start, int $end, array $fund, int $now): void
    {
        if (trim($title)==='' || mb_strlen($title)>120 || $start >= $end || $end <= $now) {
            throw new \InvalidArgumentException('Укажите название и период с окончанием в будущем.');
        }
        $zone = new \DateTimeZone('Europe/Moscow');
        $local = (new \DateTimeImmutable('@'.$start))->setTimezone($zone);
        $weekly = $local->format('N H:i:s')==='1 00:00:00' && $local->modify('+1 week')->getTimestamp()===$end;
        $key = $weekly ? $local->format('Y-m-d') : bin2hex(random_bytes(5));
        try {
            $this->db->transaction(fn() => $this->db->createCommand()->insert('referral_contest',['week'=>$key,'title'=>trim($title),'starts_at'=>$start,
                'ends_at'=>$end,'closed_at'=>0,'fund_json'=>json_encode($fund,JSON_THROW_ON_ERROR)])->execute());
        } catch (\yii\db\IntegrityException $error) {
            if (!(new Query())->from('referral_contest')->where(['starts_at'=>$start,'ends_at'=>$end])->exists($this->db)) throw $error;
            throw new \InvalidArgumentException('Конкурс на этот период уже зарегистрирован.');
        }
    }

    public function closeDue(int $now): void
    {
        $due = (new Query())->select('id')->from('referral_contest')->where(['closed_at'=>0])->andWhere(['<=','ends_at',$now])->orderBy('id');
        foreach ($due->column($this->db) as $id) {
            $this->db->transaction(function () use ($id,$now) {
                $round = (new Locks($this->db))->row('referral_contest',['id'=>$id]);
                if (!(int)$round['closed_at']) $this->award($round,$now);
            });
        }
    }

    private function award(array $round, int $now): void
    {
        $fund = json_decode($round['fund_json'],true,16,JSON_THROW_ON_ERROR);
        $winners = (new Query())->select(['r.recipient_id','score'=>'COUNT(*)','first_release'=>'MIN(r.released_at)'])
            ->from(['r'=>'referral_reward'])->innerJoin(['u'=>'user'],'u.id=r.recipient_id')
            ->innerJoin(['invited'=>\common\services\auth\TelegramBindings::verifiedUsers()],'invited.user_id=r.invitee_id')
            ->innerJoin(['host'=>\common\services\auth\TelegramBindings::verifiedUsers()],'host.user_id=r.recipient_id')
            ->where(['r.event'=>'qualified','r.role'=>'direct','r.status'=>'released','u.blocked_at'=>null])
            ->andWhere(['>=','r.released_at',$round['starts_at']])->andWhere(['<','r.released_at',$round['ends_at']])
            ->groupBy('r.recipient_id')->orderBy(['score'=>SORT_DESC,'first_release'=>SORT_ASC,'r.recipient_id'=>SORT_ASC])->limit(3)->all($this->db);
        foreach ($winners as $index=>$winner) {
            $items = $fund['contents'][$index+1];
            $this->db->createCommand()->insert('referral_prize',['contest_id'=>$round['id'],'place'=>$index+1,
                'user_id'=>$winner['recipient_id'],'score'=>$winner['score'],'awarded_at'=>$now,'contents'=>json_encode($items,JSON_THROW_ON_ERROR)])->execute();
        }
        $this->db->createCommand()->update('referral_contest',['closed_at'=>$now],['id'=>$round['id']])->execute();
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
