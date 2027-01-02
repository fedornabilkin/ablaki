<?php
namespace common\modules\world\models\domain;

use common\modules\world\domain\ConstructionTime;
use common\modules\world\models\{Build,BuildMaterials,BuildRequirements,BuildStrength,Node,NodeTemplate,WorldTime};
use common\modules\world\modules\economy\models\domain\{BudgetSpending,EconomyHierarchy};
use common\modules\world\modules\economy\value\Money;
use common\modules\world\support\{CanonicalJson,GameError};
use yii\db\{Connection,Query};
use yii\helpers\Json;

/** Owner only. No transfer of a public parent and no background purchases. */
final class EstatePlan
{
    private Node $site;
    private int $world;
    private ?Build $build=null;
    private ?Node $house=null;
    private ?NodeTemplate $template=null;
    private array $rows=[];
    private array $terms=[];

    public function __construct(private Connection $db,private int $user,int $site)
    {
        $this->site=Node::readable($site,$user);
        $this->site->requireOwner($user);
        EconomyRuntime::requireAccess($db,$user);
        $this->world=(int)EconomyRuntime::world($db);
        if (!$this->world || (int)$this->site->root_id!==$this->world || $this->site->template->code!=='starter-site'
            || !NodeAvailability::activePath($db,$site)
            || !(new Query())->from('world_membership')->where(['world_id'=>$this->world,'user_id'=>$user,'starter_site_id'=>$site])->exists($db))
            throw new GameError('ESTATE_SITE','Откройте свою действующую стоянку.',409);
        if (!$db->getTableSchema(EstateSeries::TABLE))
            throw new GameError('ESTATE_CLOSED','Поэтапные работы пока недоступны.',409);
        $latest=(new Query())->from(EstateSeries::TABLE)->where(['world_id'=>$this->world,'site_id'=>$site])->orderBy('id DESC')->one($db);
        if ($latest) {
            $this->build=Build::requireOne((int)$latest['build_id']);
            if ((int)$latest['user_id']!==$user || (int)$this->build->owner_user_id!==$user
                || (int)$this->build->node_id!==(int)$latest['house_id'] || (int)$this->build->parent_id!==$site
                || $this->build->job_kind!==$latest['kind'].'_parts' || $this->build->status==='cancelled')
                throw new GameError('ESTATE_REVIEW','Нужна сверка прежнего проекта.',409);
            $this->house=$this->build->node;
            if ((int)$this->house->parent_id!==$site || (int)$this->house->owner_user_id!==$user
                || (int)$this->house->root_id!==$this->world || $this->house->template->code!=='house')
                throw new GameError('ESTATE_HOUSE','Дом или владелец изменились. Нужна сверка.',409);
            if ($this->build->status==='completed' && $latest['kind']==='house') $this->build=null;
            else $this->rows=EstateSeries::rows($this->build);
        }
    }

    public function panel(?array $cell=null,?int $home=null): array
    {
        $db=$this->db; $site=(int)$this->site->id;
        $homes=Node::find()->alias('n')->innerJoin(['t'=>'world_template'],'n.template_id=t.id')
            ->where(['n.parent_id'=>$site,'n.root_id'=>$this->world,'n.owner_user_id'=>$this->user,
                'n.status'=>'active','t.code'=>'house'])->orderBy('n.id')->indexBy('id')->all();
        if (!$this->house && $homes) {
            if ($home && !isset($homes[$home])) throw new GameError('ESTATE_CHANGED','Выберите дом на этой стоянке.',409);
            $this->house=$home?$homes[$home]:reset($homes);
        }
        $build=$this->build;
        $kind=$build ? ($build->job_kind==='house_parts'?'house':'estate') : ($this->house?'estate':'house');
        $previous=$this->rows?end($this->rows):null;
        $done=$build && $build->status==='completed';
        $working=$previous && !$previous['finished_at'];
        $paused=$previous && (int)$previous['paused']===1;
        $now=(new WorldPresence($db))->current($this->user);
        $at=empty($now['journey']) && (int)($now['node_id']??0)===$site;
        if ($kind==='estate') {
            $this->house->requireOwner($this->user);
            if (!isset($homes[$this->house->id]) || !NodeAvailability::activePath($db,(int)$this->house->id))
                throw new GameError('ESTATE_HOUSE','Для развития нужен действующий дом.',409);
        } elseif (!$build) {
            if (Build::find()->alias('b')->innerJoin(['n'=>'world_node'],'b.node_id=n.id')
                ->innerJoin(['t'=>'world_template'],'n.template_id=t.id')
                ->where(['b.parent_id'=>$site,'b.status'=>'building','t.code'=>'house'])->exists($db))
                throw new GameError('ESTATE_OPEN','Завершите начатое строительство дома.',409);
            $cell??=(new WorldTree($db))->nextPosition($site);
            BuildSite::check($this->site,$cell);
        }
        if ($this->house) $cell=null;
        $this->template=$template=NodeTemplate::requireOne(['code'=>$kind]);
        $terms=EconomyConstruction::terms($template);
        $sealed=$done || $working || $paused;
        $snapshot=$previous?Json::decode($previous['estimate_json']):null;
        if (!$sealed && (!$terms || !$template->enabled || !$template->player_buildable ||
            !$template->permits($kind==='house'?$this->site:$this->site->parent)))
            throw new GameError('ESTATE_DISABLED','Проверьте доступность шаблона и сметы.',409);
        if (!$sealed && $kind==='estate' && Build::find()->where(['active_node_id'=>$this->house->id])->exists())
            throw new GameError('ESTATE_REPAIR','Сначала завершите ремонт дома.',409);
        $credit=$snapshot['credited']??($kind==='estate'?EstateCost::prior($this->house):['fee'=>'0.0000','goods'=>[],'verified'=>false]);
        $this->terms=$terms??[];
        $price=$sealed?$snapshot['full']['fee']:$terms['price_cr'];
        $materials=$sealed?$snapshot['full']['goods']:$template->materials();
        // Old projects keep their accepted schedule and receipts, even when paused.
        $yard=$kind==='estate' && (!$previous || !empty($snapshot['yard_schedule']));
        $cost=EstateCost::split($price,$materials,$credit,$this->rows,$yard);
        $next=$cost['parts'][0]??null;
        $templateChanged=$previous && !$sealed && $terms['terms_digest']!==$previous['terms_digest'];
        $budget=(new EconomyHierarchy($db))->accounts($site)['budget']??null;
        $available=$budget?(new BudgetSpending($db))->available((int)$budget['id']):Money::parse('0');
        $due=$next ? Money::parse($next['fee']):Money::parse('0');
        $extra=$due->compare($available)>0?$due->subtract($available)->decimal():'0.0000';
        $total=$build?(int)$build->required_seconds:WorldTime::realSeconds(ConstructionTime::seconds(
            BuildStrength::forTemplate($template)),WorldTime::rate($this->world));
        $blocked=getenv('WORLD_ESTATE_PAUSE')==='1' && !$build;
        $action=$done || $blocked?null:($paused?'resume':($working?'pause':'part'));
        $view=['kind'=>$kind,'site_id'=>$site,'house_id'=>(int)($this->house->id??0),
            'homes'=>array_values(array_map(static fn($n)=>['id'=>(int)$n->id,'label'=>(string)($n->label?:$n->name)],$homes)),
            'cell'=>$cell,'build_id'=>(int)($build->id??0),'done'=>$done,'paused'=>$paused,'at_site'=>$at,
            'working'=>$working,'action'=>$action,'count'=>count($this->rows),'changed'=>(bool)$templateChanged,
            'total_seconds'=>$total,'worked_seconds'=>(int)($build->worked_seconds??0),
            'work_to'=>(int)($previous['work_to']??0),'budget'=>$available->decimal(),'personal'=>$extra,
            'version'=>(int)($sealed?$previous['version']:$terms['profile_version']),
            'terms_digest'=>$sealed?$previous['terms_digest']:$terms['terms_digest'],
            'may_pause'=>!$done && $build && !$paused,
            'receipts'=>array_map(static fn($r)=>['number'=>(int)$r['number'],'fee'=>Money::parse((string)$r['price'])->decimal(),
                'goods'=>Json::decode($r['goods_json']),'finished'=>(bool)$r['finished_at']],$this->rows)]+$cost;
        if ($yard) {
            $view['yard_schedule']=true;
            $view['wall']=EstateImprovements::completed($this->rows[0]??null,15);
            $view['yard']=$view['wall'] && EstateImprovements::completed($this->rows[1]??null,2);
        }
        if ($done && getenv('WORLD_ESTATE_PAUSE')!=='1') {
            $view['improvements']=EstateImprovements::options($this->site);
        }
        $view['token']=hash('sha256',CanonicalJson::encode([$this->world,$this->user,$view,$build->revision??null]));
        return $view;
    }

    public function run(array $input,string $op): array
    {
        $db=$this->db; $user=$this->user; $site=(int)$this->site->id;
        if (!$db->getTransaction()) throw new \LogicException('Command transaction required');
        $state=$this->panel($input['cell'],$input['home']);
        $action=$input['action'];
        if ($action==='improve' && $state['done'] && hash_equals($state['token'],$input['token'])) {
            if (!$state['at_site']) throw new GameError('TRAVEL_REQUIRED','Сначала придите на стоянку.',409);
            (new WorldPresence($db))->requireAt($user,$site);
            foreach ($state['improvements']??[] as $option) {
                if ($input['choice']===$option['code']) return EstateImprovements::accept($this->site,$option,$op);
            }
        }
        if (!hash_equals($state['token'],$input['token']) ||
            ($state['action']!==$action && !($action==='pause' && $state['may_pause'])))
            throw new GameError('ESTATE_CHANGED','Условия изменились. Проверьте обновлённую смету.',409);
        if ($action!=='part') {
            EstateSeries::pause($this->build,$action==='pause',$op);
            return ['estate_action'=>$action,'changed_node_ids'=>[$site,$state['house_id']]];
        }
        if (!$state['at_site']) throw new GameError('TRAVEL_REQUIRED','Сначала придите на стоянку.',409);
        (new WorldPresence($db))->requireAt($user,$site);
        $part=$state['parts'][0]; $kind=$state['kind'];
        $build=$this->build;
        $input=['parent_id'=>$site,'template_id'=>(int)$this->template->id,'labor_budget'=>'0.0000',
            'top_up'=>false,'terms_digest'=>$state['terms_digest']]+($state['cell']??[]);
        if (!$build && $kind==='house') {
            $build=Build::begin($user,$input,$op,false,true);
        } else {
            if ($build) $build->assertOpen();
            if ($kind==='estate' || $build) {
                EconomyConstruction::check($this->template,$user,$input,false,$build && $kind==='house' ? (int)$build->node_id:null);
            }
            BuildRequirements::check($user,$site,$this->template);
            BuildMaterials::consume($user,$part['goods'],$op,$site);
            EconomyPayments::charge($db,$user,$site,Money::parse($part['fee']),false,$op,'Работы на участке · этап '.$part['number']);
            if (!$build) {
                $build=new Build();
                $build->setAttributes(['node_id'=>$this->house->id,'parent_id'=>$site,'owner_user_id'=>$user,
                    'job_kind'=>'estate_parts','active_node_id'=>$this->house->id,'required_seconds'=>$state['total_seconds'],
                    'labor_budget'=>'0.0000','worked_seconds'=>0,'materials_json'=>'{}','status'=>'building',
                    'revision'=>1,'created_at'=>time()],false);
            }
            if ($kind==='estate') $build->active_node_id=$build->node_id;
            $build->materials_json=Json::encode((object)EstateCost::add(Json::decode($build->materials_json),$part['goods']));
            $build->revision++;
            if (!$build->save(false)) throw new \RuntimeException('Cannot save construction work.');
        }
        if ((int)$build->required_seconds!==$state['total_seconds'] || !EstateCost::proof($site,$user,$op,$part['goods'],$part['fee']))
            throw new \RuntimeException('Construction cost mismatch.');
        $workTo=(int)ceil((int)$build->required_seconds*$part['number']/EstateCost::COUNT);
        $db->createCommand()->insert(EstateSeries::TABLE,[
            'world_id'=>$this->world,'site_id'=>$site,'house_id'=>$build->node_id,'kind'=>$kind,'user_id'=>$user,
            'build_id'=>$build->id,'version'=>$state['version'],'number'=>$part['number'],'operation'=>$op,
            'terms_digest'=>$state['terms_digest'],'price'=>$part['fee'],'goods_json'=>Json::encode((object)$part['goods']),
            'estimate_json'=>Json::encode(array_intersect_key($state,array_flip(['full','credited','left','parts','yard_schedule']))),
            'work_to'=>$workTo,'created_at'=>time(),'ready_at'=>time(),
        ])->execute();
        if ((int)$build->worked_seconds>=$workTo) $build->finish($op);
        return ['estate_action'=>'part','number'=>$part['number'],'price'=>$part['fee'],'build_id'=>(int)$build->id,
            'changed_node_ids'=>[$site,(int)$build->node_id]];
    }
}
