<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\models\domain\{BudgetDisbursement,BudgetSpending,EconomyHierarchy,TreasuryLedger};
use common\modules\world\modules\economy\value\Money;
use yii\db\{Connection,Query};

/** One kitchen, one open commitment. The journal is not a second spendable wallet. */
final class CanteenFund
{
    public const ENTRY='world_reserve_entry';
    public const PAIR='world_reserve_pair';
    private int $account;
    private array $scope;
    private Money $cash;
    private Money $advance;
    private int $roots;
    private int $hold;
    private int $revision;

    public static function open(Connection $db,array $place): ?self
    {
        if (!$db->getTableSchema(self::ENTRY) || !$db->getTableSchema(self::PAIR)) return null;
        $node=(int)$place['id'];
        $hierarchy=new EconomyHierarchy($db);
        if ($hierarchy->financialNode($node)!==$node) return null;
        return new self($db,$place,(int)$hierarchy->accounts($node)['budget']['id']);
    }

    private function __construct(private Connection $db,private array $place,int $account)
    {
        $this->account=$account;
        $this->scope=['world_id'=>$place['root_id'],'node_id'=>$place['id']];
        $row=(new Query())->from(self::ENTRY)->where($this->scope)->orderBy('id DESC')->one($db);
        $this->cash=Money::parse((string)($row['liquid']??'0'));
        $this->advance=Money::parse((string)($row['advance']??'0'));
        $this->roots=(int)($row['roots']??0);
        $this->hold=(int)($row['commitment']??0);
        $this->revision=(int)($row['id']??0);
        if ($row && (int)$row['account_id']!==$account) throw new \RuntimeException('Reserve account changed.');
        if ($this->hold) {
            $hold=(new BudgetSpending($db))->commitment($this->hold);
            if ((int)$hold['account_id']!==$account || Money::parse((string)$hold['remaining_amount'])->compare($this->cash)!==0) {
                throw new \RuntimeException('Reserve commitment mismatch.');
            }
        } elseif (!$this->cash->isZero()) throw new \RuntimeException('Missing reserve commitment.');
    }

    public function plan(int $residents): CanteenReservePlan
    {
        return CanteenReservePlan::snapshot($residents,$this->roots,$this->cash,$this->advance);
    }

    public function pairs(): Query
    {
        return (new Query())->from(self::PAIR)->where($this->scope+['state'=>'stock'])
            ->orderBy(['expires_at'=>SORT_ASC,'id'=>SORT_ASC]);
    }

    public function summary(): array
    {
        return ['liquid'=>$this->cash->decimal(),'advance'=>$this->advance->decimal(),
            'roots'=>$this->roots,'revision'=>$this->revision];
    }

    private function record(string $kind,string $op,?int $transfer,Money $amount): void
    {
        $this->db->createCommand()->insert(self::ENTRY,$this->scope+[
            'operation'=>$op,'kind'=>$kind,'transfer_id'=>$transfer,'account_id'=>$this->account,
            'amount'=>$amount->decimal(),'liquid'=>$this->cash->decimal(),'commitment'=>$this->hold?:null,
            'advance'=>$this->advance->decimal(),'roots'=>$this->roots,'created_at'=>time()])->execute();
        $this->revision=(int)$this->db->getLastInsertID();
    }

    private function increase(Money $amount): void
    {
        if ($amount->isZero()) return;
        $spend=new BudgetSpending($this->db);
        if ($this->hold) $spend->release($this->hold);
        $this->cash=$this->cash->add($amount);
        $this->hold=$spend->reserve($this->account,$this->cash,'Общественный запас',$this->operation());
    }

    private function operation(): string
    {
        return CharacterAutomation::operation($this->db,(int)$this->place['owner_user_id'],
            (int)$this->place['id'],'world.reserve.account');
    }

    /** Called only while settling an original serving, after the freight hold. No history scan. */
    public function fund(int $transfer,string $op): void
    {
        $db=$this->db;
        if ((new Query())->from(self::ENTRY)->where(['transfer_id'=>$transfer])->exists($db)) return;
        $this->expire(true);
        $review=(new CanteenReserveSource($db))->review($transfer,$op,$this->cash,$this->advance,$this->roots);
        if (!$review) return;
        $amount=Money::parse($review['upper_bound']);
        // Deposits remain returnable. Never label personal contributions as net proceeds.
        $lots=(new Query())->from('economy_funding_lot')->where(['budget_account_id'=>$this->account])
            ->andWhere(['>','remaining_amount',0])->sum('remaining_amount',$db);
        $earned=Money::parse($review['available'])->subtract(Money::parse((string)($lots?:'0')));
        if ($earned->isNegative()) $earned=Money::parse('0');
        if ($earned->compare($amount)<0) $amount=$earned;
        $this->increase($amount);
        // Record a zero decision as well. Later deposits cannot revive an old receipt.
        $this->record('fund',$op,$transfer,$amount);
    }

    /** Reads project expiry, writes persist the same loss before any later purchase or service. */
    public function expire(bool $write=false): void
    {
        if (!$this->roots) return;
        foreach ($this->pairs()->andWhere(['<=','expires_at',time()])->all($this->db) as $pair) {
            $price=$this->plan(0)->serving();
            $this->advance=$this->advance->subtract($price);
            $this->roots-=2;
            if ($write) {
                $op=$this->operation();
                $this->close($pair,$op,'expired');
                $this->record('loss',$op,null,$price);
            }
        }
    }

    private function close(array $pair,string $op,string $state): void
    {
        if ($this->db->createCommand()->update(self::PAIR,['state'=>$state,'closed_op'=>$op,'slot'=>null],
            $this->scope+['id'=>$pair['id'],'state'=>'stock'])->execute()!==1) throw new \RuntimeException('Stock changed.');
    }

    public function accept(int $user,string $op,Money $amount,int $expires,int $slots): void
    {
        $slot=1;
        foreach ($this->pairs()->select('slot')->orderBy('slot ASC')->column($this->db) as $occupied) {
            if ((int)$occupied!==$slot) break;
            $slot++;
        }
        if ($slot>$slots || !$this->hold) throw new \RuntimeException('No funded reserve slot.');
        $transfer=(new BudgetDisbursement($this->db))->reserveCrop($this->account,$this->hold,$user,$amount,$op);
        $this->cash=$this->cash->subtract($amount);
        if ($this->cash->isZero()) $this->hold=0;
        $this->advance=$this->advance->add($amount);
        $this->roots+=2;
        $this->db->createCommand()->insert(self::PAIR,$this->scope+[
            'order_op'=>$op,'slot'=>$slot,'expires_at'=>$expires,'state'=>'stock'])->execute();
        $this->record('delivery',$op,$transfer,$amount);
    }

    public function serve(int $user,string $op,array $pair): void
    {
        $price=$this->plan(0)->serving();
        $this->close($pair,$op,'eaten');
        $transfer=(new TreasuryLedger($this->db))->receivePersonalPayment($user,(int)$this->place['id'],
            $price,$op,'Порция из общественного запаса','reserve_return');
        $this->advance=$this->advance->subtract($price);
        $this->roots-=2;
        $this->increase($price);
        $this->record('return',$op,$transfer,$price);
    }
}
