<?php
// The same campsite can be read by its member and by a visitor without changing its owner.
final class WorldFixtureIdentity extends CraftIdentity
{
    public function __construct(private readonly int $id) {}
    public static function findIdentityByAccessToken($token, $type = null)
    {
        return match ($token) {
            'craft-test' => new self(9001),
            'fresh-member' => new self(9004),
            'new-settler' => new self(9015),
            default => null,
        };
    }
    public function getId(): int { return $this->id; }
}
new yii\web\Application([
    'id' => 'api', 'basePath' => $yiiRoot . '/api', 'runtimePath' => $app->runtimePath,
    'vendorPath' => $yiiRoot . '/vendor', 'controllerNamespace' => 'api\\controllers',
    'bootstrap' => ['world'], 'container' => $apiConfig['container'],
    'modules' => [
        'user' => $apiConfig['modules']['user'] + ['class' => dektrium\user\Module::class],
        'world' => [
            'class' => common\modules\world\Module::class,
            'flags' => ['world_read' => true, 'world_write' => true, 'storage_v2' => true, 'economy_tick' => true],
        ],
    ],
    'components' => [
        'user' => ['class' => yii\web\User::class, 'identityClass' => WorldFixtureIdentity::class, 'enableSession' => false],
        'db' => $db, 'authManager' => $app->authManager,
        'request' => ['cookieValidationKey' => 'fixture', 'scriptFile' => __FILE__, 'scriptUrl' => '/index.php', 'hostInfo' => 'http://fixture.invalid'],
        'response' => ['class' => FixtureJsonResponse::class],
        'urlManager' => $apiConfig['components']['urlManager'],
        'cache' => ['class' => yii\caching\ArrayCache::class],
    ],
]);
