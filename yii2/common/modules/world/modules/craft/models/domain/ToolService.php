<?php
namespace common\modules\world\modules\craft\models\domain;

use common\modules\world\models\Node;
use common\modules\world\models\domain\{MarketSettlement, NodeAvailability, NpcInfrastructure, WorldChanges, WorldFlags, WorldPresence};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\{CanonicalJson, CommandBus, GameError};
use yii\db\{Connection, Query};

/** A workshop sells labour only. Materials and the equipment instance belong to the customer. */
final class ToolService
{
    public function __construct(private Connection $db, private WorldFlags $flags) {}

    private function provider(int $user, int $id): array
    {
        $this->flags->requireFlags(['world_read','storage_v2']);
        $node = Node::readable($id, $user);
        $npc = new NpcInfrastructure($this->db);
        if (!$npc->publicWorkshop($id) || !NodeAvailability::activePath($this->db, $id)
            || !$node->owner_user_id || (int)$node->owner_user_id === $user
            || !($policy = $npc->policy((int)$node->root_id))) {
            throw new GameError('SERVICE_CLOSED','Нужна действующая кузница или мастерская бота.',409);
        }
        return [$node, Money::parse($policy['reward_cr'])];
    }

    private function tools(int $user): Query
    {
        return (new Query())->select(['e.*','d.name','d.code','i.storage_id','i.slot','storage_revision'=>'s.revision',
            'recipe'=>'r.id','r.output_quantity','r.station_id'])
            ->from(['e'=>'craft_equipment_instance'])->innerJoin(['i'=>'craft_inventory'],'i.id=e.inventory_id AND i.item_id=e.item_id')
            ->innerJoin(['s'=>'craft_storage'],'s.id=i.storage_id AND i.slot<=s.capacity')
            ->innerJoin(['d'=>'craft_item'],'d.id=e.item_id')
            ->innerJoin(['r'=>'craft_recipe'],'r.code=d.code AND r.item_id=d.id')
            ->where(['s.identity_key'=>'backpack:user:'.$user,'s.owner_user_id'=>$user,'s.status'=>'active',
                'i.user_id'=>$user,'d.kind'=>'tool','d.active'=>1,'r.active'=>1,'e.status'=>'active'])
            ->andWhere('e.durability < e.max_durability')->orderBy('e.id');
    }

    public function listing(int $user, int $node): array
    {
        $this->provider($user,$node);
        $tools = $this->tools($user)->all($this->db);
        $items = [];
        foreach ($tools as $unit) {
            $items[] = ['id'=>(int)$unit['id'],'name'=>$unit['name'],'current'=>(int)$unit['durability'],
                'maximum'=>(int)$unit['max_durability'],'slot'=>(int)$unit['slot']];
        }
        return ['items'=>$items,'node_id'=>$node];
    }

    public static function portion(int $quantity, int $damage, int $max, int $yield): int
    {
        $denominator = 2 * $max * $yield;
        return intdiv($quantity * $damage + $denominator - 1, $denominator);
    }

    private function prepare(int $user, array $payload): array
    {
        $node = $payload['node_id']; $id = $payload['instance_id'];
        [$shop,$rate] = $this->provider($user,$node);
        $unit = $this->tools($user)->andWhere(['e.id'=>$id])->one($this->db);
        if (!$unit) throw new GameError('TOOL_CHANGED','Выберите повреждённый инструмент в своём рюкзаке.');
        $reservations = new ProductionReservations($this->db);
        $reservations->assertEquipment([$id]);
        $store = new CraftStorage($this->db);
        $store->workspaceNodeId = $node;
        $station = (new Query())->from('craft_station')->where(['active'=>1])
            ->andWhere($unit['station_id'] ? ['id'=>$unit['station_id']] : ['code'=>'classic-bench'])->one($this->db);
        $machine = $station && $station['item_id'] ? NpcStations::candidates($store,$user,(int)$station['item_id'],null,1)[0] ?? null : null;
        if (!$machine) throw new GameError('STATION_REQUIRED', 'Нужна станция «'.($station['name'] ?? 'Верстак').'». Проверьте другую мастерскую или занятость станции.');
        $rows = (new Query())->select(['d.*','p.item_quantity'])->from(['p'=>'craft_recipe_item'])
            ->innerJoin(['d'=>'craft_item'],'d.id=p.item_id')->where(['p.recipe_id'=>$unit['recipe']])->orderBy('d.id')->all($this->db);
        if (!$rows) throw new GameError('NO_RECIPE','Рецепт ремонта недоступен.');
        $wear = new EquipmentExposure($this->db);
        $current = $wear->projected($unit);
        $max = (int)$unit['max_durability']; $damage = $max - (int)$current['durability'];
        $cost = $rate->ratioCeil($damage,$max);
        if ($cost->isZero() || $cost->isNegative()) throw new GameError('NO_RATE','Ставка мастерской недоступна.');
        $materials = [];
        foreach ($rows as $row) {
            if (!$row['active'] || $row['kind'] !== 'material') throw new GameError('NO_RECIPE','Рецепт ремонта недоступен.');
            $materials[] = ['id'=>(int)$row['id'],'name'=>$row['name'],
                'quantity'=>self::portion((int)$row['item_quantity'],$damage,$max,(int)$unit['output_quantity'])];
        }
        $terms = ['node_id'=>$node,'instance_id'=>$id,'name'=>$unit['name'],'current'=>$max-$damage,
            'maximum'=>$max,'cost_cr'=>$cost->decimal(),'materials'=>$materials,'station'=>$station['name']];
        $revisions = ['node:'.$node=>(int)$shop->revision,'storage:'.$unit['storage_id']=>(int)$unit['storage_revision'],
            'instance:'.$id=>(int)$unit['revision'],'catalog'=>(int)(new Query())->select('revision')->from('craft_meta')->where(['id'=>1])->scalar($this->db)];
        return compact('terms','revisions','store','machine','shop','damage','rows','wear','unit','cost');
    }

    public function quote(int $user, array $payload): array
    {
        return (new CommandBus($this->db,$this->flags))->preview($user,'world.tool.repair',$payload,function () use ($user,$payload) {
            $p = $this->prepare($user,$payload);
            return ['terms'=>$p['terms'],'revisions'=>$p['revisions']];
        });
    }

    public function execute(int $user, array $payload, string $key, string $quote, array $versions): array
    {
        $bus = new CommandBus($this->db,$this->flags);
        return $bus->execute($user,$key,'world.tool.repair',$payload,$quote,$versions,function ($input,$accepted,$operation) use ($user,$bus) {
            $p = $this->prepare($user,$input);
            if (CanonicalJson::encode($accepted) !== CanonicalJson::encode($p['terms'])) {
                throw new GameError('REPAIR_CHANGED','Условия изменились. Проверьте новый расчёт.');
            }
            (new WorldPresence($this->db))->requireAt($user,$input['node_id']);
            $wallet = (new Query())->select('credit')->from('persone')->where(['user_id'=>$user])->scalar($this->db);
            if ($wallet === false || Money::parse((string)$wallet)->compare($p['cost']) < 0) {
                throw new GameError('INSUFFICIENT_FUNDS','Недостаточно средств на личном балансе.');
            }
            $p['store']->operationId = $operation;
            $bag = new CanonicalInventory($p['store']);
            foreach ($p['rows'] as $i=>$row) {
                try { $bag->change($user,$row,-$accepted['materials'][$i]['quantity']); }
                catch (\yii\web\ConflictHttpException $error) {
                    throw new GameError('REPAIR_MATERIALS','Проверьте свободные материалы в рюкзаке. Нужен предмет «'.$row['name'].'».');
                }
            }
            $p['wear']->use($p['machine']['instance_id'],1,1,true);
            $p['wear']->restore($input['instance_id'],$p['damage'],time());
            (new MarketSettlement($this->db))->pay($user,(int)$p['shop']->owner_user_id,$p['cost'],$operation,'tool-repair','Ремонт инструмента','tool_repair');
            $bus->emit($operation,$user,'tool.repaired',['instance_id'=>$input['instance_id']]);
            return WorldChanges::affected([$input['node_id']],[(int)$p['unit']['storage_id']]) + ['restored'=>$accepted['maximum'],'restored_instance_id'=>$input['instance_id']];
        });
    }
}
