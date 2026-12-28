<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Node,NodeFactory,NodeTemplate};
use common\modules\world\modules\economy\models\domain\{BudgetFunding,EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\Locks;
use yii\db\{Connection,Expression,Query};

/** One authorised conversion of the established test world. Not a seeder or a read-time fix. */
final class TestWorldGeography
{
    private const ACTION = 'world.test.geography.v1';
    private const LINKS = ['north'=>['severia','Северия'], 'south'=>['yuzhnorechye','Южноречье']];
    public function __construct(private readonly Connection $db) {}

    public function run(): array
    {
        $db = $this->db;
        return $db->transaction(function () use ($db) {
            $db->createCommand("SET LOCAL lock_timeout='8s'")->execute();
            $world = EconomyRuntime::world($db);
            $npc = new NpcInfrastructure($db);
            $policy = $npc->policy($world);
            $bot = (int)($policy['bot_user_id'] ?? 0);
            if (!$bot) throw new \RuntimeException('No active NPC policy.');
            $locks = new Locks($db);
            $locks->owners([$bot]);
            $registry = $locks->row('world_registry', ['id'=>1]);
            if ((int)$registry['active_world_id'] !== $world || (int)$npc->policy($world)['bot_user_id'] !== $bot
                || !(new Query())->from('user')->where(['id'=>$bot,'username'=>'bot'])->exists($db)) {
                throw new \RuntimeException('Test world or bot has changed.');
            }
            $done = (new Query())->select('after_json')->from('world_audit')->where(['action'=>self::ACTION,'node_id'=>$world])->scalar($db);
            if ($done) {
                $prior = json_decode($done,true,512,JSON_THROW_ON_ERROR)['summary'];
                return ['changed'=>false,'debited_cr'=>'0.0000','original_debit_cr'=>$prior['debited_cr']] + $prior;
            }
            $db->createCommand('LOCK TABLE world_node, world_node_closure, world_map_cell, world_presence,
                craft_storage, craft_inventory IN SHARE ROW EXCLUSIVE MODE')->execute();

            $root = Node::requireOne($world);
            if ($root->code !== 'ablaki' || $root->node_type !== 'WORLD' || $root->status !== 'active') throw new \RuntimeException('Unexpected world.');
            $op = bin2hex(random_bytes(16));
            $db->createCommand()->insert('game_operation', ['id'=>$op,'user_id'=>$bot,'type'=>self::ACTION,'created_at'=>time()]
                + EconomyRuntime::operationContext($db,['node_id'=>$world]))->execute();
            $summary = $this->normalize($world,$bot,$op);
            $countries = $this->countries($root,$bot,$op);
            $summary += $this->fund($countries,$policy,$op);
            $summary['countries'] = count($countries);
            // Keep the arrival scheduler and timestamps intact. Endpoints now refer to
            // the new map. A traveller keeps the recorded departure point.
            $walk = new WorldWalk($db);
            if ((new WorldPresence($db))->timed()) {
                $targets = (new Query())->select('node_id')->distinct()->from('world_presence')->where(['walk_world_id'=>$world])->column($db);
                foreach ($targets as $id) {
                    $point = $walk->anchor((int)$id);
                    $db->createCommand()->update('world_presence', ['walk_to_x_mm'=>$point['x_mm'],'walk_to_y_mm'=>$point['y_mm']],
                        ['walk_world_id'=>$world,'node_id'=>$id])->execute();
                }
            }
            $db->createCommand()->update('world_registry',['content_revision'=>new Expression('content_revision+1')],['id'=>1])->execute();
            (new WorldTree($db))->audit($bot,self::ACTION,'Однократный перенос тестовой карты и стран',[],['id'=>$world,'summary'=>$summary],$op);
            return ['changed'=>true]+$summary;
        });
    }

    private function normalize(int $world,int $bot,string $op): array
    {
        $db = $this->db;
        $totals = ['maps'=>0,'moved'=>0,'collisions'=>0,'overflow'=>0];
        $rows = (new Query())->from('world_node')->where(['root_id'=>$world])->andWhere(['<>','status','archived'])->orderBy('id')->all($db);
        $children = $tiles = $slots = [];
        foreach ($rows as $node) $children[$node['parent_id']][] = $node;
        $ids = array_column($rows,'id');
        foreach ((new Query())->from('world_map_cell')->where(['parent_id'=>$ids])->orderBy('id')->all($db) as $cell) $tiles[$cell['parent_id']][] = $cell;
        $items = (new Query())->select(['s.node_id','i.slot'])->from(['s'=>'craft_storage'])->innerJoin(['i'=>'craft_inventory'],'s.id=i.storage_id')
            ->where(['s.node_id'=>$ids,'s.kind'=>'placement','s.status'=>'active'])->andWhere(['>','i.item_quantity',0])->orderBy('i.id')->all($db);
        foreach ($items as $item) $slots[$item['node_id']][] = (int)$item['slot'];
        foreach ($rows as $node) {
            $id = (int)$node['id'];
            $old = array_intersect_key($node, LegacyFiveGrid::BOUNDS);
            $parts = $children[$id] ?? []; $cells = $tiles[$id] ?? [];
            $plan = LegacyFiveGrid::plan($node,$parts,$cells,$slots[$id] ?? []);
            if (!$plan) {
                // Refuse to discard paid land, connected polygons or inventory.
                $totals['overflow']++;
                (new WorldTree($db))->audit($bot,'world.map.overflow','Требуется ручная проверка вместимости 5×5',$old,['id'=>$id]+$old,$op);
                continue;
            }
            if ($old == LegacyFiveGrid::BOUNDS && !$plan['moves'] && !$plan['tiles']) continue;
            $totals['maps']++; $totals['moved'] += count($plan['moves']); $totals['collisions'] += $plan['collisions'];
            $touch = ['revision'=>new Expression('revision+1'),'updated_at'=>time()];
            $db->createCommand()->update('world_node',LegacyFiveGrid::BOUNDS+$touch,['id'=>$id])->execute();
            foreach ($plan['moves'] as $child=>$move) $db->createCommand()->update('world_node',$move+$touch,['id'=>$child])->execute();
            // Park only the moving rows outside both grids to allow coordinate swaps.
            $park = max(3, ...array_merge([3],array_column($cells,'x')));
            foreach ($plan['tiles'] as $cell=>$point) $db->createCommand()->update('world_map_cell',['x'=>++$park],['id'=>$cell])->execute();
            foreach ($plan['tiles'] as $cell=>$point) $db->createCommand()->update('world_map_cell',$point+['updated_at'=>time()],['id'=>$cell])->execute();
            foreach ($plan['unmarked'] as $key) {
                [$x,$y] = array_map('intval',explode(':',$key));
                $this->openCell($id,$x,$y,$op);
            }
            $before = ['bounds'=>$old, 'children'=>array_map(static fn($v)=>array_intersect_key($v,array_flip(['id','position_x','position_y','footprint_json'])), $parts),
                'cells'=>array_map(static fn($v)=>array_intersect_key($v,array_flip(['id','x','y'])), $cells)];
            (new WorldTree($db))->audit($bot,'world.map.five','Временная нормализация test до 5×5',$before,['id'=>$id,'bounds'=>LegacyFiveGrid::BOUNDS,'plan'=>$plan],$op);
        }
        return $totals;
    }

    private function openCell(int $parent,int $x,int $y,string $op): void
    {
        $where = ['parent_id'=>$parent,'x'=>$x,'y'=>$y];
        if (!(new Query())->from('world_map_cell')->where($where)->exists($this->db)) {
            $this->db->createCommand()->insert('world_map_cell',$where+['state'=>'open','price'=>'0.0000','created_at'=>time(),'updated_at'=>time(),'operation_id'=>$op])->execute();
        }
    }

    private function countries(Node $root,int $bot,string $op): array
    {
        $db = $this->db;
        $template = NodeTemplate::findOne(['code'=>'country']);
        if (!$template) {
            $db->createCommand()->insert('world_template',['code'=>'country','kind'=>'COUNTRY','name'=>'Страна','hierarchy_level'=>2,
                'enabled'=>1,'player_buildable'=>0,'materials_json'=>'{}','defaults_json'=>'{}','build_seconds'=>1])->execute();
            $template = NodeTemplate::requireOne(['code'=>'country']);
        }
        if ($template->kind !== 'COUNTRY' || $template->player_buildable) throw new \RuntimeException('Unexpected country template.');
        $this->allow((int)$template->id,(int)$root->template_id);
        $result = [];
        foreach (self::LINKS as $regionCode=>[$code,$name]) {
            $region = Node::requireOne(['code'=>$regionCode,'node_type'=>'REGION','root_id'=>$root->id,'status'=>'active']);
            if ((int)$region->parent_id !== (int)$root->id || $region->footprint_json || Node::findOne(['code'=>$code])) {
                throw new \RuntimeException('Review existing country or region before reparenting.');
            }
            $this->allow((int)$region->template_id,(int)$template->id);
            $country = NodeFactory::create($template,$root,$bot,$name,$code);
            $id = (int)$country->id; $result[] = $id;
            $branch = (new Query())->select(['descendant_id','distance'])->from('world_node_closure')->where(['ancestor_id'=>$region->id])->all($db);
            if (!$branch || max(array_column($branch,'distance'))>30) throw new \RuntimeException('Unexpected region depth.');
            $ids = array_column($branch,'descendant_id');
            $db->createCommand()->update('world_node',['parent_id'=>$id],['id'=>$region->id])->execute();
            $db->createCommand()->update('world_node',['depth'=>new Expression('depth+1'),'revision'=>new Expression('revision+1'),'updated_at'=>time()],['id'=>$ids])->execute();
            $changed = $db->createCommand()->update('world_node_closure',['distance'=>new Expression('distance+1')],['ancestor_id'=>$root->id,'descendant_id'=>$ids])->execute();
            if ($changed !== count($ids)) throw new \RuntimeException('Broken root closure.');
            $db->createCommand()->batchInsert('world_node_closure',['ancestor_id','descendant_id','distance'],
                array_map(static fn($r)=>[$id,$r['descendant_id'],1+(int)$r['distance']],$branch))->execute();
            $x = (int)$region->position_x; $y = (int)$region->position_y;
            WorldLayout::assertCell($country->getAttributes(),$x,$y);
            $this->openCell($id,$x,$y,$op);
            $this->linkBudget((int)$root->id,$id,(int)$region->id,$op);
            (new WorldTree($db))->audit($bot,'world.country.attach','Включение региона в страну',
                ['parent_id'=>$root->id],['id'=>(int)$region->id,'parent_id'=>$id],$op);
        }
        $db->createCommand()->update('world_node',['revision'=>new Expression('revision+1'),'updated_at'=>time()],['id'=>$root->id])->execute();
        return $result;
    }

    private function allow(int $child,int $parent): void
    {
        $pair = ['template_id'=>$child,'parent_template_id'=>$parent];
        if (!(new Query())->from('world_template_parent')->where($pair)->exists($this->db)) {
            $this->db->createCommand()->insert('world_template_parent',$pair)->execute();
        }
    }

    private function linkBudget(int $world,int $country,int $region,string $op): void
    {
        $db = $this->db; $hierarchy = new EconomyHierarchy($db);
        $hierarchy->provision($country,$op);
        $hierarchy->provision($region,$op);
        $old = $hierarchy->recordedRule($region);
        if ($old['parent_node_id'] === $country) return;
        if ($old['parent_node_id'] !== $world) throw new \RuntimeException('Custom regional budget parent requires review.');
        $parent = (new Query())->select('id')->from('economy_subject')->where(['node_id'=>$country])->scalar($db);
        $history = (new Query())->from('economy_parent_history')->where(['id'=>$old['history_id']])->one($db);
        $now = time();
        if ($db->createCommand()->update('economy_parent_history',['effective_to'=>$now],['id'=>$history['id'],'effective_to'=>null])->execute() !== 1) {
            throw new \RuntimeException('Concurrent budget change.');
        }
        // Do not retarget any already recorded obligations, tax fractions or payments.
        unset($history['id']);
        $history['parent_subject_id'] = $parent;
        $history['revision']++; $history['effective_from'] = $now;
        $history['operation_id'] = $op; $history['reason'] = 'Географический родитель региона';
        $db->createCommand()->insert('economy_parent_history',$history)->execute();
        $new = (int)$db->getLastInsertID();
        if ($old['loss_policy']) {
            $db->createCommand()->insert('economy_collection_policy',['history_id'=>$new]+$old['loss_policy'])->execute();
            $db->createCommand()->insert('economy_tax_checkpoint',['history_id'=>$new,'fraction'=>0])->execute();
        }
        $count = $db->createCommand()->update('economy_parent_rule',['revision'=>$history['revision'],'history_id'=>$new],
            ['subject_id'=>$history['subject_id'],'history_id'=>$old['history_id'],'revision'=>$old['revision']])->execute();
        if ($count !== 1 || $hierarchy->recordedRule($region)['parent_node_id'] !== $country) throw new \RuntimeException('Budget link failed.');
    }

    private function fund(array $ids,array $policy,string $op): array
    {
        $bot = (int)$policy['bot_user_id'];
        $wallet = fn()=>Money::parse((string)((new Query())->select('credit')->from('persone')->where(['user_id'=>$bot])->scalar($this->db) ?: '0'));
        $before = $wallet();
        $amount = Money::parse((string)$policy['target_budget_cr']);
        $total = $amount->multiply(count($ids));
        $spent = Money::parse('0');
        $hierarchy = new EconomyHierarchy($this->db);
        // Equal endowments or none. Never retry a declined debit on a later release.
        if (!$amount->isNegative() && !$amount->isZero() && $before->compare($total)>=0) {
            foreach ($ids as $id) {
                (new BudgetFunding($this->db))->contribute($bot,$id,$amount,'Первоначальный бюджет страны',$op);
                if (Money::parse((string)$hierarchy->accounts($id)['budget']['amount'])->compare($amount)!==0) throw new \RuntimeException('Country receipt mismatch.');
                $spent = $spent->add($amount);
            }
        }
        if ($before->subtract($wallet())->compare($spent)!==0) throw new \RuntimeException('Country debit mismatch.');
        return ['target_each_cr'=>$amount->decimal(),'required_cr'=>$total->decimal(),'debited_cr'=>$spent->decimal()];
    }
}
