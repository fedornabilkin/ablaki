<?php
use common\services\user\FinancialMaintenance as Maintenance;

/** The existing release shell owns the only exclusive flock for the whole pause. */
final class WriterGate
{
    private string $dir;
    private string $nonce;
    public function __construct(private string $sha) {
        $this->dir=Maintenance::directory();
        $this->nonce=(string)getenv('YARD_WINDOW');
        $this->requireExclusive();
    }
    public function requireExclusive(): void {
        $lock=$this->dir.'/writers.lock';
        $pause=$this->dir.'/paused';
        $pending=$this->dir.'/world-release.pending';
        clearstatcache();
        if (!preg_match('/^[a-f0-9]{40}$/D',$this->sha) || !preg_match('/^[a-f0-9]{32}$/D',$this->nonce)
            || is_link($this->dir) || is_link($lock) || is_link($pause) || is_link($pending)
            || !Maintenance::paused() || trim(file_get_contents($pending))!==$this->sha
            || trim(file_get_contents($pause))!==$this->nonce) throw new RuntimeException('Unexpected pause');
        $probe=fopen($lock,'r');
        try {
            if (!$probe || flock($probe,LOCK_SH|LOCK_NB,$blocked) || !$blocked)
                throw new RuntimeException('External lease missing');
        } finally { if ($probe) fclose($probe); }
    }
    public function window(): string {
        $this->requireExclusive();
        return hash('sha256',$this->nonce);
    }
}
