<?php
declare(strict_types=1);

require __DIR__ . '/copy.php';
$source = new PDO(getenv('COPY_FROM_DSN'), 'root', getenv('COPY_FROM_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true,
    PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
]);
$target = new PDO(getenv('COPY_TO_DSN'), getenv('COPY_TO_USER'), getenv('COPY_TO_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db = $target->query('SELECT current_database()')->fetchColumn();
if (!preg_match('/^cutover_(ci|check_[0-9a-f]+)$/D', $db) || $source->query('SELECT DATABASE()')->fetchColumn() !== 'cutover_ci') {
    throw new RuntimeException('Dedicated fixture databases are required.');
}
function check(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}
$source->exec('CREATE TABLE parent (id int NOT NULL AUTO_INCREMENT PRIMARY KEY, payload blob, note text, ready tinyint(1) DEFAULT 1,
    amount decimal(32,8) NOT NULL, UNIQUE KEY parent_amount (amount)) ENGINE=InnoDB');
$source->exec('CREATE TABLE child (id int PRIMARY KEY, parent_id int, CONSTRAINT child_parent FOREIGN KEY (parent_id) REFERENCES parent(id) ON DELETE CASCADE) ENGINE=InnoDB');
$source->exec("SET SESSION sql_mode='NO_ENGINE_SUBSTITUTION'");
$source->exec("CREATE TABLE legacy (id int PRIMARY KEY, created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00') ENGINE=MyISAM");
$source->exec('CREATE TABLE world_node (id int PRIMARY KEY, node_type varchar(32))');
$source->exec("CREATE VIEW world_bed AS SELECT id AS node_id FROM world_node WHERE node_type='BED'");
$source->exec("INSERT INTO world_node VALUES (7,'BED'),(8,'PLOT')");
$payload = "\0\xff\\\r\n";
$note = "Кириллица\t\n\\N\\";
$source->prepare('INSERT INTO parent VALUES (5,?,?,1,?)')->execute([$payload, $note, '98765432109876543210.12345678']);
$source->exec('ALTER TABLE parent AUTO_INCREMENT=98');
$source->exec('INSERT INTO child VALUES(1,5)');
$source->exec('INSERT INTO legacy(id) VALUES(1)');
$source->exec('CREATE VIEW unsupported_copy_fixture AS SELECT id FROM legacy');
try {
    copyMariaOnce($source, $target, 'cutover_ci', $db, str_repeat('a', 40));
    throw new LogicException('Expected an unsupported view to fail.');
} catch (RuntimeException $e) {
    check(str_contains($e->getMessage(), 'Unsupported source view'), 'Unexpected failure: ' . $e->getMessage());
}
check($target->query("SELECT to_regclass('public.parent')")->fetchColumn() === null, 'Failed import left target objects.');
$source->exec('DROP VIEW unsupported_copy_fixture');
copyMariaOnce($source, $target, 'cutover_ci', $db, str_repeat('a', 40));
$r = $target->query("SELECT id, encode(payload,'hex') AS payload, note, amount, ready FROM parent")->fetch(PDO::FETCH_ASSOC);
check($r['payload'] === bin2hex($payload) && $r['note'] === $note && $r['amount'] === '98765432109876543210.12345678' && $r['ready'] === true, 'Row content changed.');
check((int)$target->query('SELECT node_id FROM world_bed')->fetchColumn() === 7, 'Compatibility view mismatch.');
check((int)$target->query("INSERT INTO parent(amount) VALUES(1) RETURNING id")->fetchColumn() === 98, 'Lost auto-increment high-water mark.');
check($target->query('SELECT created_at FROM legacy')->fetchColumn() === '-infinity', 'Zero date was lost.');
$source->exec('INSERT INTO legacy(id) VALUES (2)');
copyMariaOnce($source, $target, 'cutover_ci', $db, str_repeat('b', 40));
check((int)$target->query('SELECT COUNT(*) FROM legacy')->fetchColumn() === 1 && (int)$target->query('SELECT COUNT(*) FROM parent')->fetchColumn() === 2, 'Import was replayed.');
$target->exec('DELETE FROM parent WHERE id=5');
check((int)$target->query('SELECT COUNT(*) FROM child')->fetchColumn() === 0, 'Foreign key not enforced.');
echo "Cutover fixture passed, including rollback and replay.\n";
