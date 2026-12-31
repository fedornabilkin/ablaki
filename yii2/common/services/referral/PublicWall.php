<?php
namespace common\services\referral;

use common\modules\world\support\Locks;
use yii\db\{Connection, Query};
use yii\web\{ConflictHttpException, NotFoundHttpException, UnprocessableEntityHttpException};

final class PublicWall
{
    private const RESERVED = ['admin','api','login','register','settings','support','help','world','economy','referrals','system','official'];
    public function __construct(private readonly Connection $db) {}

    public function name(int $user, string $fallback): string
    {
        return (new Query())->select('name')->from('referral_handle')->where(['user_id'=>$user])->orderBy(['id'=>SORT_DESC])->scalar($this->db) ?: $fallback;
    }
    public function path(int $user, string $login): string
    {
        $name = $this->name($user,$login);
        $shadowed = (new Query())->from('referral_handle')->where(['name_key'=>strtolower($name)])->andWhere(['<>','user_id',$user])->exists($this->db);
        return ($shadowed ? '/wall/' : '/u/').rawurlencode($name);
    }
    public function rename(int $user, string $name, int $now): void
    {
        $key = strtolower(trim($name));
        if (!preg_match('/^[a-z0-9_]{3,24}$/D',$key) || in_array($key,self::RESERVED,true)) throw new UnprocessableEntityHttpException('Выберите свободное имя стены из 3–24 букв латиницы, цифр или _.');
        try {
            $this->db->transaction(function () use ($user,$key,$name,$now) {
                (new Locks($this->db))->owners([$user]);
                $last = (new Query())->from('referral_handle')->where(['user_id'=>$user])->orderBy(['id'=>SORT_DESC])->one($this->db);
                if (($last['name_key'] ?? null) === $key) return;
                if ($last && $last['created_at'] > $now-30*86400) throw new ConflictHttpException('Имя стены можно менять раз в 30 дней.');
                if ((new Query())->from('user')->where('LOWER([[username]]) = :name',[':name'=>$key])->andWhere(['<>','id',$user])->exists($this->db)) {
                    throw new ConflictHttpException('Имя уже занято.');
                }
                $this->db->createCommand()->insert('referral_handle',['name'=>trim($name),'name_key'=>$key,'user_id'=>$user,'created_at'=>$now])->execute();
            });
        } catch (\yii\db\IntegrityException $error) { throw new ConflictHttpException('Имя уже занято.'); }
    }

    /** Legacy login routes use exact account names. Short links also resolve past aliases. */
    private function visibleProfile(string $name, bool $exact, array $fields): array
    {
        $id = $exact ? null : (new Query())->select('user_id')->from('referral_handle')->where(['name_key'=>strtolower($name)])->scalar($this->db);
        $user = (new Query())->select($fields)->from('user')
            ->where($id ? ['id'=>$id] : ['username'=>$name])->andWhere(['blocked_at'=>null])->one($this->db);
        if (!$user) throw new NotFoundHttpException('Стена недоступна.');
        return $user;
    }

    private function earned(int $id): Query
    {
        return (new Query())->from(['e'=>'actor_achievement'])->innerJoin(['a'=>'game_actor'],'a.id=e.actor_id')
            ->innerJoin(['d'=>'achievement'],'d.id=e.achievement_id')->where(['a.user_id'=>$id,'a.kind'=>'player'])->orderBy(['e.earned_at'=>SORT_DESC,'d.id'=>SORT_ASC]);
    }

    /** Public names and dates only. Resolve the visible wall before counting the rows. */
    public function achievements(string $name, bool $exact, int $page): array
    {
        $user = $this->visibleProfile($name, $exact, ['id']);
        $query = $this->earned((int)$user['id']);
        $pagination = new \common\modules\world\support\ListPage($page);
        $total = (int)(clone $query)->count('*', $this->db);
        $rows = $query->select(['d.name','e.earned_at'])->offset($pagination->offset())->limit($pagination::SIZE)->all($this->db);
        return ['items'=>array_map(static fn($r)=>['name'=>$r['name'],'earned_at'=>(int)$r['earned_at']], $rows),
            '_meta'=>$pagination->metadata($total)];
    }

    public function profile(string $name): array
    {
        $user = $this->visibleProfile($name, false, ['id','username','created_at']);
        $id = (int)$user['id'];
        $profile = (new Query())->from('persone')->where(['user_id'=>$id])->one($this->db);
        $own = \Yii::$app instanceof \yii\web\Application && (int)\Yii::$app->user->id === $id;
        $public = ['rating'=>$profile['rating'] ?? 0,'description'=>$own || !empty($profile['description_approved']) ? ($profile['description'] ?? null) : null,
            'description_approved'=>!empty($profile['description_approved']),'forum_credits_sent'=>\common\modules\forum\services\CommentGiftSchema::sent($this->db,$id)];
        $earned = $this->earned($id)->select('d.name')->limit(12)->column($this->db);
        return $user + ['handle'=>$this->name($id,$user['username']),'person'=>$public,'achievements'=>$earned,
            'qualified_count'=>(int)(new Query())->from('referral_link')->where(['owner_id'=>$id,'review'=>'active'])->andWhere(['in','user_id',\common\services\auth\TelegramBindings::verifiedUsers()])->andWhere(['not',['qualified_at'=>null]])->count('*',$this->db)];
    }
}
