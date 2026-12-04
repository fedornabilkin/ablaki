<?php

require_once __DIR__ . '/api-dispatch.php';

/** Only the fields listed in a response contract are required. Additional fields are compatible. */
function apiJsonType($value): string
{
    return match (gettype($value)) {
        'NULL' => 'null', 'object' => 'object', 'array' => 'list', 'double' => 'number',
        default => gettype($value),
    };
}

function checkApiJsonSchema($value, string $schema, string $label): void
{
    [$type, $fields] = array_pad(explode(' ', $schema, 2), 2, '');
    $checkType = static function ($value, $expected, $key) use ($label) {
        $actual = apiJsonType($value);
        if ($expected !== $actual && !($expected === 'number' && $actual === 'integer')) {
            throw new RuntimeException("$label $key: expected $expected, got $actual");
        }
    };
    $checkType($value, $type, 'response');
    if ($fields === '') return;
    foreach (explode(' ', $fields) as $field) {
        [$name, $fieldType] = explode(':', $field, 2);
        if (!property_exists($value, $name)) throw new RuntimeException("$label: missing $name");
        $checkType($value->$name, $fieldType, $name);
    }
}

/** Run each published operation against the owning suite's disposable application fixture. */
function runApiResponseContracts(string $suite, string $memberToken): void
{
    $operations = [];
    foreach (file(__DIR__ . '/fixtures/api-operations.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line[0] === '#') continue;
        [$methods, $path, $action, , $access] = explode("\t", $line);
        if (str_ends_with($action, '/options')) continue;
        $matches = $suite === 'world' ? str_starts_with($action, 'world/')
            : str_starts_with($action, 'v1/') && !str_starts_with($action, 'v1/craft/');
        if (!$matches) continue;
        foreach (explode(',', $methods) as $method) $operations["$method $path"] = $access;
    }

    $count = 0;
    foreach (file(__DIR__ . '/fixtures/api-response-cases.tsv', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if ($line[0] === '#') continue;
        [$group, $method, $pattern, $expected, $schema, $errorCode] = explode("\t", $line);
        if ($group !== $suite) continue;
        $key = "$method $pattern";
        if (!isset($operations[$key]) || (int)$expected >= 500) throw new RuntimeException("Invalid contract: $key");
        $token = $operations[$key] === 'bearer' ? $memberToken : null;
        $path = preg_replace(['~<id:[^>]+>~', '~<login:[^>]+>~'], ['1', 'Donor'], $pattern);
        // World financial reads manage their own snapshot. Roll back each mutating case.
        $transaction = $suite === 'world' && $method === 'GET' ? null : Yii::$app->db->beginTransaction();
        try {
            [$status, , $json] = fixtureApiRequest($method, $path, $token, $suite === 'portal' ? ['envelope' => '1'] : []);
            if ($status !== (int)$expected) throw new RuntimeException("$key: expected $expected, got $status");
            if ($method !== 'HEAD') checkApiJsonSchema($json, $schema, $key);
            if ($suite === 'portal' && str_contains($schema, '_links:object _meta:object')) {
                checkApiJsonSchema($json->_meta, 'object totalCount:integer pageCount:integer currentPage:integer perPage:integer', "$key pagination");
                checkApiJsonSchema($json->_links, 'object self:object', "$key links");
                checkApiJsonSchema($json->_links->self, 'object href:string', "$key self link");
            }
            if ($errorCode !== '-' && ($json->code ?? null) !== $errorCode) {
                throw new RuntimeException("$key: expected application error $errorCode");
            }
        } finally {
            $transaction?->rollBack();
        }
        unset($operations[$key]);
        $count++;
    }
    if ($operations) throw new RuntimeException('Missing response contracts: ' . implode(', ', array_keys($operations)));
    echo "$count $suite API response contracts passed.\n";
}
