<?php
namespace common\modules\world\apiControllers;

use common\modules\world\models\TemplateSearch;
use common\modules\world\models\Node;
use Yii;

class TemplateApiController extends CoreController
{
    public function actionIndex(): array
    {
        $parent = $this->id(Yii::$app->request->get('parent_id'));
        $node = Node::readable($parent, (int)Yii::$app->user->id);
        $provider = (new TemplateSearch())->search(Yii::$app->request->queryParams, $parent, Yii::$app->request->get('catalog') === '1');
        $allowed = (new \common\modules\world\models\domain\CommonNodePolicy())->permitsChild($node->getAttributes())
            ? array_map('intval', (new \yii\db\Query())->select('template_id')->from('world_template_parent')->where(['parent_template_id' => $node->template_id])->column()) : [];
        $templates = $provider->getModels(); $codes = [];
        foreach ($templates as $template) {
            $defaults = $template->defaults();
            $codes += $template->materials() + ($defaults['build_tools'] ?? []) + ($defaults['build_stations'] ?? []);
        }
        $names = \common\modules\world\modules\craft\models\CraftItem::find()->select(['name', 'code'])->where(['code' => array_keys($codes)])->indexBy('code')->asArray()->all();
        $economy = \common\modules\world\models\domain\EconomyRuntime::current(Node::getDb());
        $owned = (int)$node->owner_user_id === (int)Yii::$app->user->id && $node->status === 'active';
        $availability = $owned ? \common\modules\world\models\BuildRequirements::catalogAvailability((int)Yii::$app->user->id, $parent, $templates) : [];
        $items = []; $rate = \common\modules\world\models\WorldTime::rate((int)$node->root_id);
        $level = (int)$node->hierarchy_level + 1;
        foreach ($templates as $template) {
            $boosted = $template->code === 'starter-site' && \common\modules\world\models\domain\BuilderElixir::available(Node::getDb(), (int)Yii::$app->user->id);
            $worldSeconds = $template->worldWorkSeconds($level, $boosted);
            $defaults = $template->defaults(); $parts = [];
            foreach ($template->materials() + ($defaults['build_tools'] ?? []) + ($defaults['build_stations'] ?? []) as $code => $quantity) $parts[] = ($names[$code]['name'] ?? $code) . ': ' . $quantity;
            $item = $template->catalogAttributes() + ['economy' => \common\modules\world\models\domain\EconomyConstruction::catalogTerms($template, $economy),
                'description' => $defaults['description'] ?? '',
                'world_time_rate' => $rate, 'world_build_seconds' => $worldSeconds, 'builder_elixir_used' => $boosted, 'material_summary' => implode(', ', $parts)];
            $item['build_seconds'] = \common\modules\world\models\WorldTime::realSeconds($worldSeconds, $rate);
            $item['minimum_labor_budget'] = $template->minimumLaborBudget((int)$node->hierarchy_level + 1);
            $item += $owned ? $availability[(int)$template->id]
                : ['available' => false, 'unavailable_reason' => $node->status !== 'active' ? 'Сначала завершите строительство.' : 'Требуются права владельца.'];
            $item['compatible'] = in_array((int)$template->id, $allowed, true);
            if (!$item['compatible']) { $item['available'] = false; $item['unavailable_reason'] = 'Этот объект нельзя построить в выбранной ноде.'; }
            $items[] = $item;
        }
        return ['items' => $items, '_meta' => ['totalCount' => $provider->getTotalCount(), 'pageCount' => $provider->pagination->pageCount,
            'currentPage' => $provider->pagination->page + 1, 'perPage' => $provider->pagination->pageSize]];
    }
}
