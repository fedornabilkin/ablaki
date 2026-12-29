<?php
// The same campsite can be read by its member and by a visitor without changing its owner.
final class WorldFixtureIdentity extends CraftIdentity
{
    public function __construct(private readonly int $id) {}
    public static function findIdentityByAccessToken($token, $type = null)
    {
        return match ($token) {
            'craft-test' => new self(9001),
            'second-member' => new self(9002),
            'fresh-member' => new self(9004),
            'pilot-a' => new self(9005),
            'pilot-b' => new self(9007),
            'new-settler' => new self(9015),
            default => null,
        };
    }
    public function getId(): int { return $this->id; }
}
