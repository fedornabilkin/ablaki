<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\WorldTime;
use common\modules\world\modules\economy\models\domain\{BudgetRules,EconomyHierarchy,WalletSchema};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\{GameError,Locks};
use common\services\user\CreditLedger;
use yii\db\{Connection,Expression,Query};

/** A consent is for one resident in one district. The account is neither a
 * spendable object budget nor a second copy of anyone's wallet. */
final class DistrictAid
{
    public const ROLE='district_aid';
    public const CHOICE='world_aid_choice';
    public const JOURNAL='world_aid_entry';

    private function __construct(public readonly Connection $db,public readonly int $world,
        public readonly int $city,public readonly int $user,public readonly ?array $choice) {}

    public static function installed(Connection $db): bool
    {
        return $db->getTableSchema(self::CHOICE) && $db->getTableSchema(self::JOURNAL)
            && BudgetRules::installed($db) && WalletSchema::ready($db);
    }

    public static function open(Connection $db,int $user,?int $service=null,bool $membersOnly=true): ?self
    {
        if ($user<1 || !self::installed($db)) return null;
        $world=EconomyRuntime::world($db);
        if (!$world) return null;
        $choice=(new Query())->from(self::CHOICE)->where(['world_id'=>$world,'user_id'=>$user])->orderBy('id DESC')->one($db) ?: null;
        if ($membersOnly && empty($choice['enabled'])) return null;
        $site=(new Query())->select('starter_site_id')->from('world_membership')->where(['world_id'=>$world,'user_id'=>$user])->scalar($db);
        if (!$site) return null;
        $route=new DistrictRoute($db,$world);
        $city=(int)($route->settlement((int)$site)['id']??0);
        if (!$city || ($membersOnly && (int)$choice['city_id']!==$city)
            || ($service && $city!==(int)($route->settlement($service)['id']??0))
            || !$route->resident($user,$city)) return null;
        if ((new EconomyHierarchy($db))->financialNode($city)!==$city) return null;
        // Operator sales already have a separate budget-allocation mandate.
        if ((new Query())->from('world_npc_policy')->where(['world_id'=>$world,'bot_user_id'=>$user])->exists($db)) return null;
        return new self($db,$world,$city,$user,$choice);
    }

    public function participating(): bool
    {
        return !empty($this->choice['enabled']) && (int)$this->choice['city_id']===$this->city;
    }

    public function residents(): int
    {
        return (int)(new Query())->from(['m'=>'world_membership'])
            ->innerJoin(['c'=>'world_node_closure'],'c.descendant_id=m.starter_site_id')
            ->innerJoin(['n'=>'world_node'],'n.id=m.starter_site_id AND n.root_id=m.world_id')
            ->where(['m.world_id'=>$this->world,'c.ancestor_id'=>$this->city,'n.status'=>'active'])
            ->count('DISTINCT m.user_id',$this->db);
    }

    public function token(): string
    {
        return hash('sha256',implode('/', ['aid-v1',$this->world,$this->city,$this->user,$this->choice['id']??0]));
    }

    public static function decide(Connection $db,int $user,int $node,bool $join,string $token,string $op): array
    {
        (new Locks($db))->row('world_registry',['id'=>1]);
        $aid=self::open($db,$user,$node,false);
        if (!$aid || $aid->participating()===$join || !hash_equals($aid->token(),$token)
            || ($join && (!NpcCanteen::catalog($db,$node) || !$aid->market()))) {
            throw new GameError('AID_CHANGED','Обновите условия взаимопомощи в столовой.',409);
        }
        $db->createCommand()->insert(self::CHOICE,['world_id'=>$aid->world,'city_id'=>$aid->city,
            'user_id'=>$user,'enabled'=>(int)$join,'operation'=>$op,'created_at'=>time(),
            'after_transfer'=>(int)(new Query())->from('economy_transfer')->max('id',$db)])->execute();
        return ['pantry_action'=>$join?'aid_join':'aid_leave','token'=>$token]+WorldChanges::affected([$node]);
    }

    public function market(): bool
    {
        $market=NpcMarket::at($this->city,true)->andWhere(['m.city_id'=>$this->city])->one($this->db);
        return $market && NodeAvailability::activePath($this->db,(int)$market['node_id']);
    }

    public function account(bool $lock=false): ?array
    {
        $accounts=(new EconomyHierarchy($this->db))->accounts($this->city);
        $row=$accounts[self::ROLE]??null;
        if (!$lock) return $row;
        if (!$row) {
            if (empty($accounts['budget']['subject_id'])) throw new \LogicException('District budget missing.');
            $this->db->createCommand()->insert('economy_account',['subject_id'=>$accounts['budget']['subject_id'],
                'role'=>self::ROLE,'currency'=>'Cr','amount'=>'0.0000','reserved'=>'0.0000'])->execute();
            $row=['id'=>(int)$this->db->getLastInsertID()];
        }
        return (new Locks($this->db))->row('economy_account',['id'=>$row['id'],'role'=>self::ROLE,'currency'=>'Cr']);
    }

    /** Only called immediately following the domain's own INSERT in its transaction. */
    public static function collect(Connection $db,int $transfer,int $user): void
    {
        $aid=self::open($db,$user);
        if (!$aid || $transfer<=(int)$aid->choice['after_transfer']) return;
        $t=(new Query())->from('economy_transfer')->where(['id'=>$transfer,'destination_user_id'=>$user])->one($db);
        if (!$t || (int)$t['source_user_id']===$user || !DistrictAidPolicy::earned($t['kind'],$t['line_code'])
            || !$aid->market()) return;
        (new Locks($db))->row('world_registry',['id'=>1]);
        if ((new Query())->from(self::JOURNAL)->where(['basis_id'=>$transfer])->exists($db)) return;
        $wallet=new CreditLedger($db);
        $person=$wallet->lock('persone',['user_id'=>$user]);
        $balance=Money::parse((string)($aid->account()['amount']??'0'));
        $amount=DistrictAidPolicy::fee($aid->residents(),$balance,Money::parse((string)$t['amount']),
            Money::parse((string)$person['credit']),true);
        if ($amount->isZero()) return;
        $account=$aid->account(true);
        if (!$account || $balance->compare(Money::parse((string)$account['amount']))!==0) throw new \RuntimeException('District account changed.');
        $label='Взаимопомощь района · 0,25% с поступления';
        $personal=$wallet->changeExact($user,'-'.$amount->decimal(),'aid_fee',$label);
        $next=$balance->add($amount)->decimal();
        if ($db->createCommand()->update('economy_account',['amount'=>$next,'revision'=>new Expression('[[revision]]+1')],
            ['id'=>$account['id'],'revision'=>$account['revision'],'role'=>self::ROLE])->execute()!==1) throw new \RuntimeException('Fund changed.');
        $db->createCommand()->insert('economy_transfer',['operation_id'=>$t['operation_id'],'line_code'=>'aid-'.$transfer,
            'kind'=>'aid_fee','source_user_id'=>$user,'destination_account_id'=>$account['id'],'amount'=>$amount->decimal(),
            'source_after'=>$personal,'destination_after'=>$next,'purpose'=>$label,'created_at'=>time()])->execute();
        $aid->record('fee',$amount,(int)$db->getLastInsertID(),['basis_id'=>$transfer]);
    }

    public function record(string $kind,Money $amount,int $transfer,array $details): void
    {
        $this->db->createCommand()->insert(self::JOURNAL,['world_id'=>$this->world,'user_id'=>$this->user,
            'city_id'=>$this->city,'choice_id'=>$this->choice['id'],'transfer_id'=>$transfer,'kind'=>$kind,
            'amount'=>$amount->decimal(),'game_at'=>WorldTime::gameAt($this->db,time(),$this->world),'created_at'=>time()]+$details)->execute();
    }
}
