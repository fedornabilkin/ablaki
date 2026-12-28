<?php
namespace common\modules\world\models\domain;

use common\modules\world\modules\economy\models\domain\{BudgetFunding,EconomyHierarchy,WalletMaintenance,WalletSchema};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\Locks;
use yii\db\{Connection,Expression,Query};

/** One settlement of the existing test countries. No public action, user-selected amount or recurrent allowance. */
final class TestCountryCapital
{
    private const ACTION = 'world.test.country.capital.v1';
    private const COUNTRIES = ['severia', 'yuzhnorechye'];

    public function __construct(private readonly Connection $db) {}

    public function run(): array
    {
        $db = $this->db;
        return $db->transaction(function () use ($db) {
            $db->createCommand("SET LOCAL lock_timeout='8s'")->execute();
            $world = EconomyRuntime::world($db);
            $npc = new NpcInfrastructure($db);
            $bot = (int)($npc->policy($world)['bot_user_id'] ?? 0);
            if (!$bot) throw new \RuntimeException('Active NPC policy required.');
            $locks = new Locks($db);
            $locks->owners([$bot]);
            $registry = $locks->row('world_registry',['id'=>1]);
            if ((int)$registry['active_world_id'] !== $world || (int)$npc->policy($world)['bot_user_id'] !== $bot
                || !(new Query())->from('user')->where(['id'=>$bot,'username'=>'bot'])->exists($db)) {
                throw new \RuntimeException('Unexpected test world or NPC.');
            }
            $history = (new Query())->from('world_audit')->where(['node_id'=>$world,'action'=>self::ACTION]);
            if ($history->exists($db)) return ['changed'=>false,'debited_cr'=>'0.0000','issued_cr'=>'0.0000'];
            if (!(new Query())->from('world_audit')->where(['node_id'=>$world,'action'=>'world.test.geography.v1'])->exists($db)) {
                throw new \RuntimeException('Test countries not installed.');
            }
            WalletMaintenance::writable($db);
            WalletSchema::requireReady($db);
            $countries = (new Query())->select('id')->from('world_node')->where(['root_id'=>$world,'parent_id'=>$world,
                'status'=>'active','node_type'=>'COUNTRY','code'=>self::COUNTRIES,'owner_user_id'=>$bot])->column($db);
            if (count($countries)!==count(self::COUNTRIES)) throw new \RuntimeException('Country ownership changed.');
            $nodes = $locks->nodes($countries);
            $hierarchy = new EconomyHierarchy($db);
            $wallet = function () use ($db,$bot) {
                $value = (new Query())->select('credit')->from('persone')->where(['user_id'=>$bot])->scalar($db);
                return Money::parse((string)$value);
            };
            $before = $left = $wallet();
            if ($before->isNegative()) throw new \RuntimeException('Invalid NPC credit balance.');
            $basis = $this->basis($world);
            $op = bin2hex(random_bytes(16));
            $db->createCommand()->insert('game_operation', ['id'=>$op,'user_id'=>$bot,'type'=>self::ACTION,'created_at'=>time()]
                + EconomyRuntime::operationContext($db,['node_id'=>$world]))->execute();
            $issued = $increase = Money::parse('0');
            $rows = [];
            foreach ($nodes as $id=>$country) {
                $code = $country['code'];
                $target = Money::parse($basis['targets'][$code]);
                $account = $hierarchy->accounts($id)['budget'] ?? null;
                if (!$account || $hierarchy->recordedRule($id)['parent_node_id'] !== $world) throw new \RuntimeException('Invalid country account.');
                $account = $locks->row('economy_account',['id'=>$account['id']]);
                $accountId = (int)$account['id'];
                $current = $this->verified($account);
                $missing = $target->compare($current)>0 ? $target->subtract($current) : Money::parse('0');
                $debit = $left->compare($missing)<0 ? $left : $missing;
                $issue = $missing->subtract($debit);
                if (!$debit->isZero()) {
                    (new BudgetFunding($db))->contribute($bot,$id,$debit,'Стартовый взнос бота в бюджет страны',$op);
                    $left = $left->subtract($debit);
                }
                $after = $current->add($missing);
                if (!$issue->isZero()) {
                    $count = $db->createCommand()->update('economy_account', ['amount'=>$after->decimal(),'revision'=>new Expression('revision+1')],
                        ['id'=>$accountId,'amount'=>$current->add($debit)->decimal(),'reserved'=>$account['reserved']])->execute();
                    if ($count!==1) throw new \RuntimeException('Country balance changed.');
                    // External issue has no counterparty wallet, investor lot or parent receivable.
                    $db->createCommand()->insert('economy_transfer', [
                        'operation_id'=>$op,'line_code'=>'issue-'.$code,'kind'=>'test_country_issue',
                        'source_account_id'=>null,'source_user_id'=>null,'source_after'=>'0.0000',
                        'destination_account_id'=>$accountId,'amount'=>$issue->decimal(),'destination_after'=>$after->decimal(),
                        'purpose'=>'Дополнительный капитал страны на тестовом стенде','created_at'=>time(),
                    ])->execute();
                    $issued = $issued->add($issue);
                }
                $final = $hierarchy->accounts($id)['budget'];
                if ($this->verified($final)->compare($after)!==0 || $final['reserved']!==$account['reserved']) {
                    throw new \RuntimeException('Country budget or reserve mismatch.');
                }
                $increase = $increase->add($missing);
                $rows[$code] = ['before_cr'=>$current->decimal(),'target_cr'=>$target->decimal(),'debited_cr'=>$debit->decimal(),
                    'issued_cr'=>$issue->decimal(),'after_cr'=>$after->decimal()];
            }
            $spent = $before->subtract($wallet());
            if ($wallet()->compare($left)!==0 || $spent->add($issued)->compare($increase)!==0) throw new \RuntimeException('Unbalanced capital operation.');
            $receipt = ['countries'=>$rows,'debited_cr'=>$spent->decimal(),'issued_cr'=>$issued->decimal(),'credited_cr'=>$increase->decimal()];
            (new WorldTree($db))->audit($bot,self::ACTION,'Разовое пополнение стран на test по размеру поселений',
                ['basis'=>$basis,'wallet_cr'=>$before->decimal()],['id'=>$world,'summary'=>$receipt,'wallet_cr'=>$left->decimal()],$op);
            return ['changed'=>!$increase->isZero()]+$receipt;
        });
    }

    private function verified(array $account): Money
    {
        $id = (int)$account['id'];
        $sum = $this->db->createCommand('SELECT COALESCE(SUM((CASE WHEN destination_account_id=:id THEN amount ELSE 0 END)
           - (CASE WHEN source_account_id=:id THEN amount ELSE 0 END)),0) FROM economy_transfer
           WHERE destination_account_id=:id OR source_account_id=:id',[':id'=>$id])->queryScalar();
        $balance = Money::parse((string)$account['amount']);
        $reserved = Money::parse((string)$account['reserved']);
        if ($reserved->isNegative() || $reserved->compare($balance)>0 || Money::parse((string)$sum)->compare($balance)!==0) {
            throw new \RuntimeException('Country ledger mismatch.');
        }
        return $balance;
    }

    private function basis(int $world): array
    {
        // Match the read-only test snapshot. A different world or another investment
        // requires a fresh review rather than silently increasing the approved issue.
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT c.code AS country, n.code AS place, n.plot_limit, a.id AS account
            FROM world_node c JOIN world_node_closure h ON h.ancestor_id=c.id AND h.distance=2
            JOIN world_node n ON n.id=h.descendant_id AND n.node_type='SETTLEMENT' AND n.status='active'
            JOIN economy_subject s ON s.node_id=n.id
            JOIN economy_account a ON a.subject_id=s.id AND a.role='budget' AND a.currency='Cr'
            WHERE c.root_id=:world AND c.parent_id=:world AND c.node_type='COUNTRY' AND c.status='active'
            ORDER BY n.id FOR UPDATE OF n, a
            SQL, [':world'=>$world])->queryAll();
        $expected = ['north-city'=>'severia','north-village'=>'severia','south-city'=>'yuzhnorechye','south-village'=>'yuzhnorechye'];
        $sizes = array_fill_keys(self::COUNTRIES, 0);
        $reference = null;
        foreach ($rows as $row) {
            $code = $row['place'];
            if (($expected[$code] ?? null)!==$row['country'] || (int)$row['plot_limit']!==64) {
                throw new \RuntimeException('Settlement capacity changed.');
            }
            unset($expected[$code]);
            $sizes[$row['country']] += (int)$row['plot_limit'];
            $capital = Money::parse((string)((new Query())->from('economy_transfer')
                ->where(['destination_account_id'=>$row['account'],'kind'=>'personal_investment'])
                ->sum('amount',$this->db) ?? '0'));
            if ($code==='north-city') {
                $reference = $capital;
                $capacity = (int)$row['plot_limit'];
            } elseif (!$capital->isZero()) throw new \RuntimeException('Unexpected settlement contribution.');
        }
        if ($expected || !$reference || $reference->decimal()!=='560.0000') throw new \RuntimeException('Review city capital again.');
        $unit = $reference->divideExact($capacity);
        return ['reference_cr'=>$reference->decimal(),'reference_capacity'=>$capacity,'capacity'=>$sizes,'per_plot_cr'=>$unit->decimal(),
            'targets'=>array_map(static fn(int $size)=>$unit->multiply($size)->decimal(),$sizes)];
    }
}
