<?php

declare(strict_types=1);

use yii\db\Connection;

/** One database-bound operation, shared by the PG16 fixture and the release CLI. */
final class EconomySchemaStep
{
    private const REPORT = '0928ebb539795e48e7b6dd6ba2861674a5f6ebbc657f3f2cf433596641e9edb3';
    private const FILES = [
        'm270101_160000_canteen_lots' => '485ca08011263f59b324545a1c8a39b19493be2daac725c7c0e0f08e4ddf6459',
        'm270101_170000_canteen_trip' => '2742b70bc47e09052cdad756f648abfc3ab2df8838ed3904eb810b48d9c3ac4d',
        'm270101_180000_paid_root_units' => 'ecf5b284434b46e0fbe6c5ae76aa72240f21f66c335de266a1f5a14a1fa1e077',
        'm270101_190000_dry_pantry' => 'df5e8382139bad415ca4ff943b76672fd949d2361df641aa28c7280d43de1a1b',
        'm270101_200000_canteen_reserve' => '20766484c4042f52337ef9cc3f87e551798399da2d752f2ab82b2675349ad7fd',
        'm270101_210000_drying_cargo' => '36f3af5aa3503f61930e2f27e113e93f9d2534f3c8c2f93f21cf3acf7ba44ec7',
        'm270102_010000_district_freight' => 'f621cbb52475274764520fb53b69a0cafce56f56e2132954ccfc99abf2063a68',
        'm270102_020000_district_aid' => '3ef0268b75dca7ddbfacf8eb962740eb5b91caa0649beff111caaca9dff882b4',
        'm270102_030000_estate_receipts' => '983e6a79541149257a523b537642e5976d3505f345903b4370273dd18901096d',
    ];

    private string $check;

    public function __construct(private Connection $db, private Closure $checkTarget)
    {
        // Pin the standalone B4 report. Only the single catalog query belongs inside a DDL transaction.
        $report = file_get_contents(dirname(__DIR__, 2) . '/docs/reports/2027-01-02-economy-schema.sql');
        if (hash('sha256', $report) !== self::REPORT
            || !preg_match('/^(WITH wanted\\([^;]+);\\s+ROLLBACK;\\s*\\z/m', $report, $match)) {
            throw new RuntimeException('Unexpected catalog report');
        }
        $this->check = $match[1];
    }

    private function prefix(): int
    {
        $rows = $this->db->createCommand($this->check)->queryAll();
        $versions = array_keys(self::FILES);
        $count = 0;
        if (count($rows) !== count($versions)) {
            throw new RuntimeException('Incomplete catalog');
        }
        foreach ($rows as $index => $row) {
            if ((int)$row['n'] !== $index + 1 || $row['version'] !== $versions[$index]
                || $row['catalog_only'] === 'STOP' || !in_array($row['result'], ['applied', 'pending'], true)) {
                throw new RuntimeException('Catalog mismatch');
            }
            if ($row['result'] === 'applied') {
                if ($count !== $index) {
                    throw new RuntimeException('Non-contiguous ledger');
                }
                ++$count;
            }
        }
        return $count;
    }

    /** External catalog inspection, never nested in the DDL transaction. */
    public function inspect(): int
    {
        if ($this->db->getTransaction() || ($this->checkTarget)($this->db) !== true) {
            throw new RuntimeException('Unexpected target');
        }
        $tx = $this->db->beginTransaction();
        try {
            $this->db->createCommand('SET TRANSACTION READ ONLY')->execute();
            $this->db->createCommand("SET LOCAL lock_timeout='1s'")->execute();
            $this->db->createCommand("SET LOCAL statement_timeout='8s'")->execute();
            return $this->prefix();
        } finally {
            $tx->rollBack();
        }
    }

    /** True for a committed step, false for verified replay of that same step. */
    public function run(int $step): bool
    {
        $db = $this->db;
        if ($step < 1 || $step > count(self::FILES) || $db->getTransaction()
            || $db->driverName !== 'pgsql' || ($this->checkTarget)($db) !== true) {
            throw new RuntimeException('Invalid target or stage');
        }
        $version = array_keys(self::FILES)[$step - 1];
        $file = dirname(__DIR__, 2) . "/yii2/console/world-migrations/$version.php";
        if (hash_file('sha256', $file) !== self::FILES[$version]) {
            throw new RuntimeException('Unverified migration');
        }
        require_once $file;
        $tx = $db->beginTransaction();
        try {
            $db->createCommand("SET LOCAL lock_timeout='1s'")->execute();
            $db->createCommand("SET LOCAL statement_timeout='8s'")->execute();
            if (!$db->createCommand('SELECT pg_try_advisory_xact_lock(7260927, 120402)')->queryScalar()) {
                throw new RuntimeException('Migrator busy');
            }
            $db->createCommand('LOCK TABLE migration IN SHARE ROW EXCLUSIVE MODE')->execute();
            $before = $this->prefix();
            if ($before === $step) {
                $tx->commit();
                return false;
            }
            if ($before !== $step - 1) {
                throw new RuntimeException('Unexpected stage');
            }
            $migration = new $version(['db' => $db, 'compact' => true]);
            if ($migration->safeUp() === false || $db->createCommand()->insert('migration', [
                'version' => $version, 'apply_time' => time(),
            ])->execute() !== 1 || $this->prefix() !== $step) {
                throw new RuntimeException('Failed to verify stage');
            }
            $tx->commit();
            return true;
        } finally {
            if ($tx->isActive) {
                $tx->rollBack();
            }
            $db->schema->refresh();
        }
    }
}
