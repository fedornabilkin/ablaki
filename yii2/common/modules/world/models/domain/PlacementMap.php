<?php
namespace common\modules\world\models\domain;

use common\modules\world\support\GameError;
use yii\db\{Connection, Query};

/** A single map read. A loose find has millimetre coordinates, not an installed slot. */
final class PlacementMap
{
    private array $objects = [];
    private array $equipment = [];
    private array $states = [];

    public function __construct(
        private readonly array $bounds, array $children, array $slots, array $cells,
        private readonly bool $reservedCentre
    ) {
        foreach ($children as $row) {
            foreach (WorldMapGeometry::cells($row['footprint_json'], (int)$row['position_x'], (int)$row['position_y']) as $p) {
                $this->objects[$p['x'] . ':' . $p['y']] = true;
            }
        }
        foreach ($slots as $slot) {
            $point = $this->coordinates((int)$slot);
            if ($point) $this->equipment[$point['x'] . ':' . $point['y']] = true;
        }
        foreach ($cells as $p) $this->states[$p['x'] . ':' . $p['y']] = $p['state'];
    }

    public static function load(Connection $db, array $node, ?int $except = null, bool $equipment = true,
        bool $states = true, bool $reserveCentre = true): self
    {
        $id = (int)$node['id'];
        $children = (new Query())->select(['position_x','position_y','footprint_json'])->from('world_node')
            ->where(['parent_id'=>$id])->andWhere(['<>','status','archived']);
        if ($except !== null) $children->andWhere(['<>','id',$except]);
        $slots = [];
        if ($equipment && isset($db->schema->getTableSchema('craft_storage')->columns['node_id'])) {
            $slots = (new Query())->select('i.slot')->from(['i'=>'craft_inventory'])
                ->innerJoin(['s'=>'craft_storage'], 's.id=i.storage_id')
                ->where(['s.node_id'=>$id,'s.kind'=>'placement','s.status'=>'active'])
                ->andWhere(['>', 'i.item_quantity', 0])->column($db);
        }
        $cells = $states ? (new Query())->select(['x','y','state'])->from('world_map_cell')->where(['parent_id'=>$id])->all($db) : [];
        return new self($node, $children->all($db), $slots, $cells, $reserveCentre && TerritoryCentre::reserved($db, $node, 0, 0));
    }

    public function coordinates(int $slot): ?array
    {
        $width = (int)$this->bounds['map_width'];
        if ($slot < 1 || $slot > $width * (int)$this->bounds['map_height']) return null;
        return ['x'=>(int)$this->bounds['map_origin_x'] + ($slot - 1) % $width,
            'y'=>(int)$this->bounds['map_origin_y'] + intdiv($slot - 1, $width)];
    }

    public function state(int $x, int $y): ?string { return $this->states["$x:$y"] ?? null; }

    public function occupied(int $x, int $y): bool
    {
        return ($this->reservedCentre && !$x && !$y) || isset($this->objects["$x:$y"]) || isset($this->equipment["$x:$y"]);
    }

    public function assertFree(int $x, int $y): void
    {
        WorldLayout::assertCell($this->bounds, $x, $y);
        if ($this->reservedCentre && !$x && !$y) throw new GameError('TERRITORY_CENTRE', 'Центр занимает сам объект. Выберите другую клетку двора.', 422);
        if (isset($this->objects["$x:$y"])) throw new GameError('MAP_CELL_OCCUPIED', 'В этих координатах уже расположен объект.', 422);
        if (isset($this->equipment["$x:$y"])) throw new GameError('MAP_CELL_OCCUPIED', 'Ячейка занята оборудованием.', 422);
    }

    public function assertFootprint(?string $polygon, int $x, int $y, bool $requireOpen = false): void
    {
        foreach (WorldMapGeometry::cells($polygon, $x, $y) as $p) {
            $this->assertFree($p['x'], $p['y']);
            if ($requireOpen && $this->state($p['x'], $p['y']) !== 'open') {
                throw new GameError('MAP_CELL_CLOSED', 'Сначала откройте все ячейки полигона.', 422);
            }
        }
    }

    public function assertBuildCell(int $x, int $y, bool $starter = false): void
    {
        $this->assertFree($x, $y);
        $state = $this->state($x, $y);
        if ($state !== 'open' && !($starter && $state === null)) {
            throw new GameError('MAP_CELL_CLOSED', 'Сначала исследуйте и откройте выбранную ячейку.', 422);
        }
    }
}
