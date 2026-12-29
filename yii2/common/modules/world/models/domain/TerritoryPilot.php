<?php
namespace common\modules\world\models\domain;

use common\modules\world\models\{Build,Command,Node,NodeTemplate};
use common\modules\world\modules\economy\models\domain\EconomyHierarchy;
use common\modules\world\support\{GameError,Locks};
use yii\db\{Connection,Query};
use yii\web\HttpException;

/** Optional test worker only. No HTTP, extra queue, movement or implicit top-up. */
final class TerritoryPilot
{
    public function __construct(private Connection $db) {}

    public static function enabled(int $user, int $site): bool
    {
        return $user>0 && $site>0 && getenv('WORLD_TEST_MODE')==='1'
            && getenv('WORLD_TERRITORY_DEMO')===$user.':'.$site;
    }

    /** Called only after needs, paid work, repairs and normal production have yielded idle. */
    public function tick(int $user, int $site, WorldFlags $flags, int $now): ?string
    {
        $db = $this->db;
        if (!self::enabled($user,$site) || !$db->getTransaction()) return null;
        $where = ['user_id'=>$user];
        $locks = new Locks($db);
        $locks->owners([$user]);
        $node = Node::findOne($site);
        if (!$node || (int)$node->owner_user_id!==$user || $node->status!=='active' || $node->plot_kind!=='campsite'
            || (int)$node->map_width!==5 || (int)$node->map_height!==5 || (int)$node->map_origin_x!==-2 || (int)$node->map_origin_y!==-2
            || (new EconomyHierarchy($db))->financialNode($site)!==$site) return null;
        $current = (new WorldPresence($db))->current($user);
        if (!empty($current['journey']) || (int)$current['node_id']!==$site
            || (new Query())->from('world_build_work')->where($where+['ended_at'=>null])->exists($db)
            || (new Query())->from('world_source_work')->where($where)->andWhere(['not',['active_key'=>null]])->exists($db)
            || (new Query())->from('world_build')->where(['parent_id'=>$site])->andWhere(['not',['active_node_id'=>null]])->exists($db)) return null;
        $key = 'yard_demo_'.$site.'_'.intdiv($now,300);
        if ((new Query())->from('game_command')->where($where+['request_key'=>$key])->exists($db)) return null;
        $survey = CampSurvey::forNode($db,$node->getAttributes());
        if ($survey?->level!==5) return null;
        $access = (new MapExploration($db))->state($node->getAttributes(),$user);
        if (!$access['allowed']) return null;
        $template = NodeTemplate::findOne(['code'=>'forest-plot']);
        $built = !$template;
        $cells = $grids = $occupied = $blocked = [];
        foreach ((new Query())->from('world_node')->where(['parent_id'=>$site])->all($db) as $child) {
            if ($template && $child['template_id']==$template->id) $built=true;
            if ($child['status']==='archived') continue;
            foreach (WorldMapGeometry::cells($child['footprint_json'],$child['position_x'],$child['position_y']) as $p)
                $occupied[$p['x'].':'.$p['y']]=true;
        }
        foreach ((new PlacementProvisioner($db))->equipmentCells($site) as $p) $occupied[$p['x'].':'.$p['y']]=true;
        $rows=(new Query())->from('world_map_cell')->where(['parent_id'=>$site])->all($db);
        $projection=$survey->projection($rows);
        foreach ($rows as $p) $cells[$p['x'].':'.$p['y']]=$p['state'];
        foreach ($projection['maps'] as $p) $grids[$p['x'].':'.$p['y']]=$p['grid'];
        foreach ($projection['blocked'] as $p) $blocked[$p['x'].':'.$p['y']]=true;
        $step=TerritoryIntent::next($cells,$grids,$occupied,$blocked,$access['level'],$built);
        if (!$step) return null;
        try {
            return $db->transaction(function () use ($db,$flags,$step,$user,$site,$key,$template) {
                $action=$step['action'];
                if ($action==='place') {
                    $terms=EconomyConstruction::terms($template);
                    if (!$terms) return null;
                    $input=['parent_id'=>$site,'template_id'=>(int)$template->id,'labor_budget'=>'0','name'=>'',
                        'terms_digest'=>$terms['terms_digest'],'top_up'=>false]+$step['point'];
                    Command::run($user,$key,'world.build.create',$input,static fn($op)=>BuildReceipt::project(Build::begin($user,$input,$op)));
                } else {
                    $service=new WorldMapCells($db,$flags,new WorldAccessPolicy($user));
                    $input=$service->input($site,['cells'=>[$step['point']],'top_up'=>false,'path'=>$step['path'],'use_elixir'=>false]);
                    $quote=$service->preview($user,$input,$action);
                    $terms=$quote['terms'];
                    if (($terms['payer_node_id']??$site)!==$site || ($terms['personal_charge']??'0.0000')!=='0.0000') {
                        throw new GameError('DEMO_BUDGET','Нужен собственный бюджет стоянки.');
                    }
                    $service->execute($user,$key,$input,$quote['quote_id'],(array)$quote['expected_revisions'],$action);
                }
                return 'yard_'.$action;
            });
        } catch (GameError|HttpException $e) {
            // The savepoint also removes an unused quote. No alternative expense on failure.
            return 'yard_wait';
        }
    }
}
