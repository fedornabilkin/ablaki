<?php
namespace common\modules\world\models\domain;

use common\modules\world\domain\FinanceBinding;
use common\modules\world\models\NodeTemplate;
use common\modules\world\support\GameError;
use yii\db\Connection;
use yii\db\Expression;
use yii\db\Query;

/** Bounded queries; privacy filtering precedes counts, limits and aggregates. */
class WorldQuery
{
    private $db;
    private $policy;
    public function __construct(Connection $db, WorldAccessPolicy $policy) { $this->db = $db; $this->policy = $policy; }
    private function visible(): Query { return $this->policy->filter((new Query())->from(['n' => 'world_node'])); }
    public function node(int $id): array
    {
        return $this->present([$this->record($id)])[0];
    }
    /** Lightweight access check for domain services; avoids presentation and subtree aggregates. */
    public function record(int $id): array
    {
        $row = $this->visible()->andWhere(['n.id' => $id])->one($this->db);
        if (!$row) throw new GameError('NODE_NOT_FOUND', 'Объект не найден.', 404);
        (new Casino($this->db))->requireNodeEntry($this->policy->userId(), $row['code']);
        return $row;
    }
    public function children(int $id, array $filter = []): array
    {
        $this->record($id);
        $page = $this->positive($filter['page'] ?? 1, 1000000); $size = $this->positive($filter['per-page'] ?? 20, 100);
        $q = $filter['q'] ?? ''; $type = $filter['type'] ?? '';
        if (!is_string($q) || mb_strlen($q, 'UTF-8') > 100 || !is_string($type) || ($type !== '' && !in_array($type, array_merge(WorldTree::TYPES, ['CHEST', 'PLACE']), true))) throw new GameError('INVALID_FILTER', 'Некорректный фильтр.', 422);
        $query = $this->visible()->andWhere(['n.parent_id' => $id]);
        if ($q !== '') $query->andWhere(['like', 'n.name', trim($q)]);
        if ($type !== '') $query->andWhere(['n.node_type' => $type]);
        if (isset($filter['bbox'])) {
            if (!is_string($filter['bbox']) || !preg_match('/^-?\d+,-?\d+,-?\d+,-?\d+$/D', $filter['bbox'])) throw new GameError('INVALID_VIEWPORT', 'Некорректная область карты.', 422);
            $bbox = array_map('intval', explode(',', $filter['bbox']));
            if ($bbox[0] > $bbox[2] || $bbox[1] > $bbox[3] || max(array_map('abs', $bbox)) > 1000000) throw new GameError('INVALID_VIEWPORT', 'Некорректная область карты.', 422);
            $query->andWhere(['between', 'n.position_x', $bbox[0], $bbox[2]])->andWhere(['between', 'n.position_y', $bbox[1], $bbox[3]]);
        }
        $total = (int)(clone $query)->count('*', $this->db);
        $rows = $query->orderBy(['n.position' => SORT_ASC, 'n.id' => SORT_ASC])->offset(($page - 1) * $size)->limit($size)->all($this->db);
        return ['items' => $this->present($rows), '_meta' => ['totalCount' => $total, 'pageCount' => (int)ceil($total / $size), 'currentPage' => $page, 'perPage' => $size]];
    }
    private function mapDetails(array $node, array $path, array $record): array
    {
        $id = $node['id'];
        $user = $this->policy->userId();
        $survey = $node['owned_by_me'] && $user ? CampSurvey::forNode($this->db, $record) : null;
        $fields = ['x', 'y', 'state', 'created_at'];
        if ($survey) $fields[] = 'survey_json';
        $cells = (new Query())->select($fields)->from('world_map_cell')->where(['parent_id' => $id])
            ->orderBy(['x' => SORT_ASC, 'y' => SORT_ASC])->all($this->db);
        $exploration = (new MapExploration($this->db))->state([
            'id' => $id, 'node_type' => $node['type'], 'owner_user_id' => $node['owned_by_me'] ? $user : null,
            'status' => $node['status'],
        ], $user);
        $terrain = WorldTerrain::focus($path);
        $land = [];
        if ($terrain !== null) {
            $edges = [];
            foreach ($cells as $cell) {
                $x = (int)$cell['x']; $y = (int)$cell['y'];
                if (max(abs($x), abs($y)) === 2) $edges[] = [$x, $y, (int)$cell['created_at']];
            }
            $land = ['terrain' => ['version' => 1, 'tiles' => $terrain, 'survey' => $edges]];
        }
        $pricing = WorldMapCells::pricing($this->db, $id);
        if ($survey && $exploration['allowed']) {
            $cells = $survey->withInheritedCells($cells);
            $exploration['survey'] = $survey->projection($cells, $pricing);
        }
        if ($exploration['allowed'] && $node['owned_by_me'] && $user) {
            // Reuse the single-cell quote rules. No quote, price calculation or wallet query per tile.
            $rings = [1 => true, 2 => true];
            foreach ($cells as $cell) {
                if ($cell['state'] === 'discovered') $rings[max(1, abs($cell['x']), abs($cell['y']))] = true;
            }
            foreach ($rings as $ring => $_) {
                $pricing['single_prices'][] = ['ring' => $ring, 'price' =>
                    WorldMapCells::purchasePricing($pricing, [['x' => $ring, 'y' => 0]])['total']];
            }
        }
        $equipment = (new PlacementProvisioner($this->db))->equipmentCells($id, $user);
        $parent = $path[count($path)-2] ?? null;
        if ($parent && ($parent['plot_kind'] ?? null) === 'campsite') {
            $land['centre_node_id'] = (new TerritoryCentre($this->db))->binding($record, $parent, $cells, $equipment);
        }
        $attention = (new MapAttention($this->db))->read($id, $user, time());
        if ($attention) $land['attention'] = $attention;
        return $land + [
            'equipment_cells' => $equipment,
            'cells' => array_map(NodeCardView::cell(...), $cells),
            'can_expand' => $exploration['allowed'], 'exploration' => $exploration,
            'pricing' => $pricing,
        ];
    }
    public function statistics(int $id): array
    {
        $this->record($id);
        $rows = $this->visible()->innerJoin(['path' => 'world_node_closure'], '[[path.descendant_id]]=[[n.id]]')->andWhere(['path.ancestor_id' => $id])
            ->select(['type' => 'n.node_type', 'count' => new \yii\db\Expression('COUNT(*)')])->groupBy('n.node_type')->all($this->db);
        return array_map(static function (array $row): array { return ['type' => $row['type'], 'count' => (int)$row['count']]; }, $rows);
    }
    /** One page read hydrates each distinct node once; no cache survives this call. */
    public function snapshot(int $id, bool $pathOnly = false): array
    {
        $node = $this->record($id);
        $breadcrumbs = $this->visible()->innerJoin(['path' => 'world_node_closure'], '[[path.ancestor_id]]=[[n.id]]')
            ->andWhere(['path.descendant_id' => $id])->orderBy(['path.distance' => SORT_DESC])->all($this->db);
        $children = $pathOnly ? [] : $this->visible()->andWhere(['n.parent_id' => $id])->orderBy(['n.id' => SORT_ASC])->all($this->db);
        $siblings = [];
        if ($node['parent_id']) $this->record((int)$node['parent_id']);
        if (!$pathOnly && $node['parent_id']) {
            $query = $this->visible()->andWhere(['n.parent_id' => $node['parent_id']]);
            $siblings = $query->orderBy(['n.position' => SORT_ASC, 'n.id' => SORT_ASC])->limit(20)->all($this->db);
        }
        // Keep the focus first among its siblings and hydrate each visible card just once.
        $rows = array_column(array_merge($breadcrumbs, $siblings, $children, [$node]), null, 'id');
        $cards = array_column($this->present(array_values($rows)), null, 'id');
        $root = (int)($breadcrumbs[0]['id'] ?? $id);
        $visitor = $pathOnly ? new WorldSnapshotVisitor(null, []) : new WorldSnapshotVisitor($id, $this->mapDetails($cards[$id], $breadcrumbs, $node));
        return WorldComposite::tree($cards, $root)->accept($visitor);
    }

    /** Public visual categories only. A rename or a change of owner must not change the sprite. */
    public static function templateMapKinds(): array
    {
        $kinds = [
            'starter-site' => 'camp', 'estate' => 'estate', 'starter-shelter' => 'shelter',
            'garden' => 'garden', 'garden-bed' => 'bed', 'mine' => 'mine', 'forge' => 'forge',
            'house' => 'cabin', 'warehouse' => 'warehouse', 'storage-building' => 'warehouse',
            'drilling-rig' => 'drill', 'forest-plot' => 'forest', 'stone-plot' => 'stone',
            'clay-plot' => 'clay', 'sand-plot' => 'sand', 'meadow-plot' => 'meadow',
            'water-source' => 'water', 'campfire-place' => 'fire', 'cookfire' => 'fire',
            'trap' => 'trap', 'workshop-building' => 'workshop', 'small-greenhouse' => 'greenhouse',
            'field-kitchen' => 'kitchen', 'bedroom' => 'room', 'workroom' => 'workshop',
        ];
        for ($level = 2; $level <= 7; $level++) $kinds['mini-storage-level-' . $level] = 'mini-storage';
        return $kinds;
    }

    public function mapKinds(array $visibleRows): array
    {
        $kinds = self::templateMapKinds();
        return array_map(static fn(string $code): string => $kinds[$code], $this->templateCodes($visibleRows));
    }

    private function templateCodes(array $visibleRows): array
    {
        $templates = array_values(array_unique(array_filter(array_column($visibleRows, 'template_id'))));
        if (!$templates) return [];
        $kinds = self::templateMapKinds();
        $codes = (new Query())->select(['code', 'id'])->from('world_template')
            ->where(['id' => $templates, 'code' => array_keys($kinds)])->indexBy('id')->column($this->db);
        return $codes;
    }

    private function present(array $rows): array
    {
        if (!$rows) return [];
        $ids = array_column($rows, 'id');
        $templateCodes = $this->templateCodes($rows);
        $mapKinds = self::templateMapKinds();
        $owners = \common\services\user\PublicProfile::identities($this->db, array_column($rows, 'owner_user_id'));
        $lodging = null;
        if ($this->db->schema->getTableSchema('world_lodging_interval') && $this->db->schema->getTableSchema('world_housing_interval')) {
            $actor = (new Query())->select('id')->from('game_actor')->where(['user_id' => $this->policy->userId()])->scalar($this->db);
            if ($actor) $lodging = (new LodgingAssignments($this->db))->current((int)$actor);
        }
        $commonModel = isset($this->db->schema->getTableSchema('world_node')->columns['hierarchy_level']);
        $purchasedRooms = [];
        $roles = (new NpcInfrastructure($this->db))->managedRoles($rows, ['inn', 'workshop', 'source']);
        // Cheap filter only. The authoritative checks on the live counter still run below.
        $counters = [];
        $hasDepot = false;
        $byType = $plotTemplates = [];
        foreach ($rows as $row) {
            $byType[$row['node_type']][] = $row['id'];
            if ($row['node_type'] === 'PLOT' && !empty($row['template_id'])) $plotTemplates[$row['id']] = $row['template_id'];
            if ($row['node_type'] === 'BUILDING' && ($row['building_kind'] ?? null) === 'market') $counters[] = $row['id'];
            if ($row['code'] === 'npc-bot-warehouse') $hasDepot = true;
        }
        $trade = ($counters || $hasDepot) && $this->db->schema->getTableSchema('world_npc_market')
            && isset(EconomyRuntime::current($this->db)['profile']['market']);
        $marketNodes = $trade && $counters
            ? NpcMarket::locations(true)->select('n.id')->andWhere(['n.id' => $counters])->column($this->db) : [];
        if (!$commonModel && !empty($byType['ROOM']) && $this->db->schema->getTableSchema('world_premises_purchase')) {
            $purchasedRooms = (new Query())->select(['room_id' => 'p.room_id', 'building_name' => 'b.name'])->from(['p' => 'world_premises_purchase'])
                ->innerJoin(['b' => 'world_node'], '[[b.id]]=[[p.building_id]]')->where(['p.room_id' => $byType['ROOM']])->indexBy('room_id')->all($this->db);
        }
        $descendants = $this->visible()->innerJoin(['path' => 'world_node_closure'], '[[path.descendant_id]]=[[n.id]]')
            ->select(['ancestor_id' => 'path.ancestor_id', 'amount' => new \yii\db\Expression('COUNT(*)'), 'children' => new \yii\db\Expression('SUM(CASE WHEN [[path.distance]]=1 THEN 1 ELSE 0 END)')])
            ->andWhere(['path.ancestor_id' => $ids])->andWhere(['>', 'path.distance', 0])
            ->groupBy('path.ancestor_id')->indexBy('ancestor_id')->all($this->db);
        $populations = (new Query())->from(['path' => 'world_node_closure'])
            ->innerJoin(['n' => 'world_node'], '[[n.id]]=[[path.descendant_id]]')
            ->innerJoin(['settlement' => 'world_settlement'], '[[settlement.node_id]]=[[n.id]]')
            ->select(['ancestor_id' => 'path.ancestor_id', 'amount' => new \yii\db\Expression('SUM([[settlement.population]])')])
            ->where(['path.ancestor_id' => $ids])->andWhere(['<>', 'n.status', 'archived'])
            ->groupBy('path.ancestor_id')->indexBy('ancestor_id')->all($this->db);
        $details = [];
        if ($commonModel) {
            foreach ($rows as $row) $details[$row['id']] = NodeDetailsView::attributes($row);
        } else foreach ($byType as $type => $typeIds) {
            if (in_array($type, ['WORLD', 'CHEST', 'PLACE'], true)) continue;
            $details += (new Query())->from('world_' . strtolower($type))->where(['node_id' => $typeIds])->indexBy('node_id')->all($this->db);
        }
        // Player-built resource plots can have a null plot_kind and a custom name.
        if ($plotTemplates) {
            $resources = (new Query())->select(['code', 'id'])->from('world_template')
                ->where(['id' => array_unique(array_values($plotTemplates)), 'kind' => 'PLOT', 'code' => NodeTemplate::RESOURCE_PLOTS])
                ->indexBy('id')->column($this->db);
            foreach ($plotTemplates as $id => $template) {
                if (isset($resources[$template])) $details[$id]['resource_kind'] = $resources[$template];
            }
        }
        $shelters = [];
        if ($this->db->schema->getTableSchema('world_harvest_result')) {
            $harvests = (new Query())->select(['ancestor_id' => 'p.ancestor_id', 'quantity' => new \yii\db\Expression('SUM([[h.quantity]])')])->from(['h' => 'world_harvest_result'])
                ->innerJoin(['c' => 'world_crop_cycle'], '[[c.id]]=[[h.cycle_id]]')->innerJoin(['p' => 'world_node_closure'], '[[p.descendant_id]]=[[c.bed_id]]')
                ->where(['p.ancestor_id' => $ids])->groupBy('p.ancestor_id')->indexBy('ancestor_id')->all($this->db);
            foreach ($rows as $row) if ($row['node_type'] === 'BED' || ($details[$row['id']]['plot_kind'] ?? '') === 'garden') $details[$row['id']]['harvested_quantity'] = (int)($harvests[$row['id']]['quantity'] ?? 0);
        }
        if (!empty($byType['BUILDING']) && $this->db->schema->getTableSchema('world_shelter_deployment')) {
            $shelters = (new Query())->from('world_shelter_deployment')->where(['node_id' => $byType['BUILDING']])->indexBy('node_id')->all($this->db);
            $units = $shelters ? (new Query())->from('craft_equipment_instance')->where(['id' => array_column($shelters, 'instance_id')])->all($this->db) : [];
            $projected = [];
            foreach ((new \common\modules\world\modules\craft\models\domain\EquipmentExposure($this->db))->projectedBatch($units) as $unit) $projected[$unit['id']] = $unit;
            foreach ($shelters as $id => $shelter) {
                $unit = $projected[$shelter['instance_id']];
                $details[$id]['shelter_instance_id'] = (int)$unit['id']; $details[$id]['shelter_plot_id'] = (int)$shelter['plot_id'];
                $details[$id]['condition'] = (int)$unit['durability']; $details[$id]['max_condition'] = (int)$unit['max_durability'];
            }
        }
        $builds = $this->db->schema->getTableSchema('world_build') ? \common\modules\world\models\Build::find()->where(['node_id' => $ids, 'status' => 'building'])->indexBy('node_id')->all() : [];
        $lastBuilds = $this->db->schema->getTableSchema('world_build') ? (new Query())->select(['id', 'node_id'])->from('world_build')->where(['id' => (new Query())->select(new Expression('MAX([[id]])'))->from('world_build')->where(['node_id' => $ids])
            ->andWhere(['or', ['owner_user_id' => $this->policy->userId()], ['id' => (new Query())->select('build_id')->from('world_build_work')->where(['user_id' => $this->policy->userId()])]])->groupBy('node_id')])->indexBy('node_id')->all($this->db) : [];
        $liveWork = $liveSeconds = [];
        $now = time();
        if ($builds) foreach ((new Query())->from('world_build_work')->where(['build_id' => array_map(static function ($build) { return $build->id; }, $builds), 'ended_at' => null])->all($this->db) as $work) {
            $id = (int)$work['build_id'];
            $limit = \common\modules\world\models\BuildWork::HEARTBEAT_SECONDS;
            $until = min($now, (int)$work['last_seen_at']) + $limit;
            $liveWork[$id] = ($liveWork[$id] ?? 0) + max(0, min($now, $until) - (int)$work['accounted_at']);
            if ($until > $now) $liveSeconds[$id] = max($liveSeconds[$id] ?? 0, $until - $now);
        }
        $treasuries = (new \common\modules\world\modules\economy\models\domain\TreasuryAvailability($this->db))->forNodes($ids);
        $presence = new WorldPresence($this->db);
        $present = $presence->counts($ids, $this->policy);
        $location = $presence->current($this->policy->userId());
        $policy = new NodeFacilitiesDecorator(new CommonNodePolicy());
        $view = new NodeDetailsView($commonModel, $lodging['node_id'] ?? null, $builds, $liveWork, $lastBuilds, $liveSeconds);
        $result = [];
        foreach ($rows as $row) {
            $owned = $this->policy->owns($row);
            $settings = json_decode($row['settings_json'] ?? '{}', true);
            if (!is_array($settings)) $settings = [];
            $role = $roles[$row['id']] ?? null;
            $template = $templateCodes[$row['template_id'] ?? 0] ?? null;
            $detail = $view->forNode($row, $details[$row['id']] ?? [], $owned, $settings, $role === 'inn', $template);
            $kind = $mapKinds[$template] ?? null;
            if (isset($shelters[$row['id']]) || ($detail['building_kind'] ?? null) === 'shelter') $kind = 'shelter';
            if ($kind !== null) $detail['map_kind'] = $kind;
            $dto = [
                ...NodeCardView::identity($row, $purchasedRooms[$row['id']]['building_name'] ?? null),
                'status' => $row['status'], 'visibility' => $row['visibility'], 'revision' => (int)$row['revision'], 'portable' => (bool)$row['portable'],
                'map' => NodeCardView::bounds($row),
                ...NodeCardView::geometry($row),
                'child_count' => (int)($descendants[$row['id']]['children'] ?? 0),
                'treasury_enabled' => $treasuries[$row['id']] ?? false,
                'presence_count' => $present[$row['id']] ?? 0, 'is_here' => $location['node_id'] === (int)$row['id'],
                'descendant_count' => (int)($descendants[$row['id']]['amount'] ?? 0),
                'population_total' => (int)($populations[$row['id']]['amount'] ?? 0),
                'owned_by_me' => $this->policy->ownedByUser($row),
                'details' => (object)$detail, 'permissions' => ['manage' => $owned, 'administer' => $this->policy->isAdmin(), 'storage' => $this->policy->ownsItems($row)],
                'actions' => [['code' => 'open', 'allowed' => true, 'reasons' => []]]];
            if ($commonModel) {
                $dto = (new WorldComposite($row))->accept(new NodePresentationVisitor($policy, $this->policy->userId(), $dto));
            } else {
                $dto['has_finances'] = !empty($row['template_id']) || FinanceBinding::legacy(
                    $row['node_type'], ($detail['building_kind'] ?? '') === 'warehouse', isset($shelters[$row['id']])
                )->hasBudget();
            }
            if ($commonModel && $template === 'small-greenhouse') $dto['extensions'][] = 'farm_work';
            if ($row['code'] === Casino::CODE && ($settings['npc_role'] ?? null) === 'casino') $dto['extensions'][] = 'casino';
            if ($role === 'workshop') $dto['extensions'][] = 'public_workspace';
            if ($role === 'source') $dto['extensions'][] = 'public_work';
            if ($trade && $row['code'] === 'npc-bot-warehouse' && NpcMarket::depot($this->db, (int)$row['id'])) {
                $dto['extensions'][] = 'depot_trade';
            }
            if (in_array($row['id'], $marketNodes)) $dto['extensions'][] = 'market';
            $dto['owner'] = ['id' => $row['owner_user_id'] === null ? null : (int)$row['owner_user_id'], 'user' => $owners[(int)$row['owner_user_id']] ?? null, 'owned_by_me' => $dto['owned_by_me'], 'has_finances' => $dto['has_finances']];
            $result[] = $dto;
        }
        return $result;
    }
    private function positive($value, int $maximum): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]*$/D', (string)$value) || (float)$value > $maximum) throw new GameError('INVALID_PAGINATION', 'Некорректная страница.', 422);
        return (int)$value;
    }
}
