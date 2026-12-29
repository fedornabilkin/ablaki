<?php
use common\services\user\FinancialMaintenance as Maintenance;

/** Use the application's own lease. Only the owner of the pause can lift it. */
final class WriterGate
{
    private $lease=null;
    private string $token;
    private string $dir;
    private bool $exclusive=false;

    public function __construct() {
        $this->dir=Maintenance::directory();
        $this->token=bin2hex(random_bytes(16));
    }

    public function pause(): void {
        if ($this->lease || is_link($this->dir) || is_link($this->dir.'/writers.lock')) throw new RuntimeException('Invalid lease');
        $this->lease=fopen($this->dir.'/writers.lock','r');
        $file=@fopen($this->dir.'/paused','x');
        if (!$file) throw new RuntimeException('Maintenance already in progress');
        if (fwrite($file,$this->token)!==strlen($this->token) || !fsync($file)) throw new RuntimeException('Pause failed');
        fclose($file);
    }

    public function drain(int $milliseconds): bool {
        $until=hrtime(true)+$milliseconds*1000000;
        do {
            if (flock($this->lease,LOCK_EX|LOCK_NB)) {
                $this->exclusive=true;
                $this->requireExclusive();
                return true;
            }
            usleep(10000);
        } while (hrtime(true)<$until);
        return false;
    }

    public function requireExclusive(): void {
        $path=$this->dir.'/writers.lock';
        clearstatcache();
        if (!$this->exclusive || !is_resource($this->lease) || is_link($path)
            || fileinode($path)!==fstat($this->lease)['ino'] || !Maintenance::paused()
            || is_link($this->dir.'/paused') || file_get_contents($this->dir.'/paused')!==$this->token)
            throw new RuntimeException('Write barrier not held');
    }

    public function window(): string {
        $this->requireExclusive();
        return hash('sha256',$this->token);
    }

    // Never implicitly open the gate after an exception or an uncertain COMMIT.
    public function resume(): void {
        $this->requireExclusive();
        if (!unlink($this->dir.'/paused')) throw new RuntimeException('Cannot lift pause');
        flock($this->lease,LOCK_UN);
        fclose($this->lease);
        $this->exclusive=false;
    }
}
