<?php

use common\modules\world\support\CanonicalJson;
use common\modules\world\support\GameError;

require dirname(__DIR__, 2) . '/common/modules/world/support/GameError.php';
require dirname(__DIR__, 2) . '/common/modules/world/support/CanonicalJson.php';

$payload = ['z' => [['y' => 2, 'x' => 1], '2'], 'a' => '/'];
$expected = '{"a":"/","z":[{"x":1,"y":2},"2"]}';
if (CanonicalJson::encode($payload) !== $expected) {
    throw new RuntimeException('Object key order must not affect a command fingerprint.');
}
foreach ([['a' => '/', 'z' => ['2', ['x' => 1, 'y' => 2]]], ['a' => '/', 'z' => [['x' => 1, 'y' => 2], 2]]] as $different) {
    if (CanonicalJson::encode($different) === $expected) {
        throw new RuntimeException('Array order and string versus numeric arguments must change the fingerprint.');
    }
}
foreach ([1.5, (object)['x' => 1]] as $invalid) {
    try {
        CanonicalJson::encode(['nested' => [$invalid]]);
        throw new RuntimeException('Unsupported nested value was accepted.');
    } catch (GameError $error) {
        if ($error->reason !== 'INVALID_PAYLOAD' || $error->status !== 422) throw $error;
    }
}
echo "PASS stable command fingerprints and typed payload validation\n";
