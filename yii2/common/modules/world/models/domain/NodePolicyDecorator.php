<?php
namespace common\modules\world\models\domain;

use common\modules\world\domain\NodeProfile;

/** Delegate decisions that the current decorator does not change. */
abstract class NodePolicyDecorator implements NodePolicy
{
    protected $wrapped;
    public function __construct(NodePolicy $wrapped) { $this->wrapped = $wrapped; }
    public function actions(array $node, int $user, ?NodeProfile $profile = null): array { return $this->wrapped->actions($node, $user, $profile); }
    public function permitsChild(array $parent): bool { return $this->wrapped->permitsChild($parent); }
    public function extensions(array $node): array { return $this->wrapped->extensions($node); }
}
