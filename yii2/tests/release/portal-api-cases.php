<?php

require_once __DIR__ . '/api-response-contracts.php';
$db->createCommand('CREATE TABLE IF NOT EXISTS comission (id INTEGER PRIMARY KEY, type TEXT, amount NUMERIC, created_at INTEGER)')->execute();
runApiResponseContracts('portal', 'local-test-token');
