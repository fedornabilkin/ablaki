<?php
namespace common\modules\world\models\domain;

use common\modules\world\domain\NodeProfile;

interface NodePolicy
{
    public function actions(array $node, int $user, ?NodeProfile $profile = null): array;
    public function permitsChild(array $parent): bool;
    public function extensions(array $node): array;
}
