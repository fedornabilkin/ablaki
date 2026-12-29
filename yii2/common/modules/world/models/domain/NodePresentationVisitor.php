<?php
namespace common\modules\world\models\domain;

use common\modules\world\domain\NodeProfile;

/** Normalizes the batch-loaded DTO without per-kind UI branches or private-data expansion. */
final class NodePresentationVisitor implements WorldVisitor
{
    private $policy;
    private $user;
    private $presentation;
    public function __construct(NodePolicy $policy, int $user, array $presentation) { $this->policy = $policy; $this->user = $user; $this->presentation = $presentation; }
    public function visit(WorldComponent $component): array
    {
        $row = $component->record(); $dto = $this->presentation;
        $profile = NodeProfile::fromRow($row);
        $dto['can_contain_nodes'] = $profile->canContainNodes;
        $dto['has_finances'] = $profile->finance->hasBudget();
        $effective = array_merge($row, (array)$dto['details']);
        $dto['actions'] = $this->policy->actions($effective + ['depth' => 0], $this->user, $profile);
        $dto['extensions'] = $this->policy->extensions($effective);
        return $dto;
    }
}
