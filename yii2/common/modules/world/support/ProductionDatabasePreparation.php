<?php
namespace common\modules\world\support;

use common\modules\world\modules\economy\models\domain\WalletCompatibility;
use common\modules\world\modules\economy\models\domain\WalletRollout;
use yii\db\Connection;
use yii\db\Query;

/** Explicit operator workflow, called only after all monetary writers have drained. */
final class ProductionDatabasePreparation
{
    public function __construct(private Connection $db) {}

    public function prepareWallet(callable $progress): array
    {
        $rollout = new WalletRollout($this->db);
        $status = $rollout->status();
        if (!$status['rollout'] || $status['rollout']['phase'] === 'cancelled') $status = $rollout->begin('half-up-4');
        if (($status['rollout']['precision_policy'] ?? '') !== 'half-up-4') throw new \RuntimeException('Unexpected saved precision policy.');
        $lastReport = 0;
        while ($status['rollout']['phase'] === 'frozen') {
            $status = $rollout->snapshot(2000);
            if (time() - $lastReport >= 15) {
                $progress('snapshot', ['rows' => array_sum(array_column($status['columns'], 'row_count'))]);
                $lastReport = time();
            }
        }
        if (in_array($status['rollout']['phase'], ['snapshotted', 'converting'], true)) {
            $progress('decimal-conversion', []);
            $status = $rollout->convert();
        }
        if ($status['rollout']['phase'] === 'converted') {
            $progress('verifying-amounts', []);
            $status = $rollout->verify();
        }
        if ($status['rollout']['phase'] === 'verified') {
            $progress('activating-wallet', []);
            $status = $rollout->activate();
        }
        if ($status['rollout']['phase'] !== 'active' || !$status['wallet_ready']) throw new \RuntimeException('Wallet activation is incomplete.');
        (new WalletCompatibility($this->db))->requireCompatible();
        $rounded = 0;
        $query = (new Query())->select('raw_amount')->from('economy_wallet_snapshot')
            ->where(['run_id' => $status['rollout']['run_id'], 'column_key' => 'persone.credit']);
        foreach ($query->each(500, $this->db) as $row) {
            if (!preg_match('/^(-?)([0-9]+)(?:\.([0-9]*))?(?:[eE]([+-]?[0-9]{1,3}))?$/D', $row['raw_amount'], $parts)) throw new \RuntimeException('Invalid verified snapshot.');
            $digits = $parts[2] . ($parts[3] ?? '');
            $trailingZeros = strlen($digits) - strlen(rtrim($digits, '0'));
            if (trim($digits, '0') !== '' && strlen($parts[3] ?? '') - (int)($parts[4] ?? 0) - $trailingZeros > 4) $rounded++;
        }
        return ['phase' => 'active', 'personal_rounded' => $rounded, 'columns' => $status['columns']];
    }

}
