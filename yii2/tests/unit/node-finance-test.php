<?php
use common\modules\world\domain\{FinanceBinding, NodeProfile};
use common\modules\world\models\domain\{CommonNodePolicy, NodeFacilitiesDecorator, NodePresentationVisitor, WorldAccessPolicy, WorldComposite};
use common\modules\world\modules\economy\models\domain\BudgetAccess;

$world = dirname(__DIR__, 2) . '/common/modules/world/';
require $world . 'domain/FinanceBinding.php';
require $world . 'domain/NodeProfile.php';
require $world . 'modules/economy/models/domain/BudgetAccess.php';
foreach (['WorldAccessPolicy', 'WorldVisitor', 'WorldComponent', 'WorldComposite', 'NodePolicy', 'CommonNodePolicy',
          'NodePolicyDecorator', 'NodeFacilitiesDecorator', 'NodePresentationVisitor'] as $name) {
    require $world . "models/domain/$name.php";
}
function checkFinance(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException("Finance decision mismatch: $case");
}
$policy = new NodeFacilitiesDecorator(new CommonNodePolicy());
$base = ['owner_user_id' => 1, 'condition' => 50, 'max_condition' => 100, 'depth' => 5];
foreach (['PLOT', 'ROOM', 'BUILDING', 'CHEST', 'PLACE', 'storage'] as $kind) {
    $own = in_array($kind, ['PLOT', 'ROOM', 'BUILDING'], true);
    foreach (['active', 'constructing'] as $status) {
        $row = $base + ['status' => $status, 'node_type' => $kind === 'storage' ? 'BUILDING' : $kind,
            'settings_json' => $kind === 'storage' ? '{"storage_capacity":5,"finance":"own"}' : '{}'];
        foreach ([[1, false], [2, false], [3, true]] as [$actor, $admin]) {
            $access = new WorldAccessPolicy($actor, $admin);
            $dto = (new WorldComposite($row))->accept(new NodePresentationVisitor($policy, $actor, [
                'status' => $status, 'details' => [], 'owned_by_me' => $access->ownedByUser($row),
            ]));
            $actions = array_column($dto['actions'], 'allowed', 'code');
            $case = "$kind / $status / $actor";
            checkFinance($dto['has_finances'] === $own && $dto['can_contain_nodes'] === $own, $case);
            checkFinance($actions['finance'] === ($own && $actor === 1), $case);
            checkFinance(BudgetAccess::canView($dto) === $actions['finance'], $case);
            checkFinance(BudgetAccess::canInvest($dto, true, static fn() => true) === ($own && $status === 'active'), $case);
            if (!$own || $status !== 'active') {
                checkFinance(!BudgetAccess::canInvest($dto, true, static fn() => throw new LogicException("unneeded flags read")), $case);
            }
            checkFinance(!BudgetAccess::canInvest($dto, false, static fn() => throw new LogicException("unneeded wallet read")), $case);
            checkFinance(!BudgetAccess::canInvest($dto, true, static fn() => false), $case);
        }
    }
}
// Prove independence without changing any published template or persisted settings.
foreach ([true, false] as $children) {
    foreach (FinanceBinding::cases() as $mode) {
        $profile = new NodeProfile($children, $mode);
        $actions = array_column($policy->actions($base + ['status'=>'active'], 1, $profile), 'allowed', 'code');
        checkFinance($actions['build'] === $children && $actions['finance'] === ($mode === FinanceBinding::Own), $mode->name);
    }
}
checkFinance(FinanceBinding::legacy('BUILDING', false) === FinanceBinding::Own, 'legacy house');
checkFinance(FinanceBinding::legacy('BUILDING', true) === FinanceBinding::Ancestor, 'legacy warehouse');
checkFinance(FinanceBinding::legacy('BUILDING', false, true) === FinanceBinding::None, 'legacy portable shelter');
foreach (['ROOM', 'BED'] as $type) {
    checkFinance(FinanceBinding::legacy($type, false) === FinanceBinding::Ancestor, $type);
}
