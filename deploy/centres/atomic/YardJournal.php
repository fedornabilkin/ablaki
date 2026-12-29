<?php
/** Each attempt gets its own private directory. Neither receipts nor backups belong in CI logs. */
final class YardJournal
{
    public function __construct(private string $dir) {
        if (!is_dir($dir) || is_link($dir) || (fileperms($dir)&077)!==0) throw new RuntimeException('Unsafe journal');
    }
    public static function seal(array $data): string {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    }
    public function save(string $name,array $data): string {
        if (!in_array($name,['before','forward','inverse'],true)) throw new LogicException('Invalid receipt name');
        $path=$this->dir.'/'.$name.'.json';
        $out=fopen($path,'x');
        try {
            $s=json_encode($data,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
            if (!chmod($path,0600) || fwrite($out,$s)!==strlen($s) || !fsync($out)) throw new RuntimeException('Receipt not durable');
        } finally { fclose($out); }
        $directory=fopen($this->dir,'r');
        try { if (!fsync($directory)) throw new RuntimeException('Directory sync failed'); }
        finally { fclose($directory); }
        $seal=self::seal($data);
        $this->load($name,$seal);
        return $seal;
    }
    public function load(string $name,string $seal): array {
        if (!in_array($name,['before','forward','inverse'],true)) throw new LogicException('Invalid receipt name');
        $path=$this->dir.'/'.$name.'.json';
        if (is_link($path) || !is_file($path) || (fileperms($path)&077)!==0) throw new RuntimeException('Missing private receipt');
        $data=json_decode(file_get_contents($path),true,128,JSON_THROW_ON_ERROR);
        if (!hash_equals($seal,self::seal($data))) throw new RuntimeException('Receipt mismatch');
        return $data;
    }
}
