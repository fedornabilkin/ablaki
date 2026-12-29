<?php
namespace common\modules\world\domain;

/** Trusted profiles for the template model. Neither field is inferred from the other. */
final readonly class NodeProfile
{
    public function __construct(public bool $canContainNodes, public FinanceBinding $finance) {}

    public static function fromRow(array $row): self
    {
        $settings = json_decode($row['settings_json'] ?? '{}', true);
        // Keep the existing defaults. User-edited settings cannot select an account.
        return match (true) {
            in_array($row['node_type'], ['CHEST', 'PLACE'], true),
            !empty($settings['storage_capacity']) => new self(canContainNodes: false, finance: FinanceBinding::Ancestor),
            default => new self(canContainNodes: true, finance: FinanceBinding::Own),
        };
    }

    public function permitsChild(array $parent): bool
    {
        return $this->canContainNodes && $parent['status'] === 'active' && (int)$parent['depth'] < 32;
    }
}
