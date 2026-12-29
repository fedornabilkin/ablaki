<?php
use yii\db\Connection;

function refused(callable $fn,string $expected,string $label): void {
    try { $fn(); }
    catch (Throwable $e) {
        if (!str_contains($e->getMessage(),$expected)) throw $e;
        check(true,$label);
        return;
    }
    throw new RuntimeException('Expected refusal: '.$label);
}

function writer(string $role='probe'): Closure {
    $hold=$role==='hold';
    $p=proc_open([PHP_BINARY,__DIR__.'/run.php','worker',$role],
        [['pipe','r'],['pipe','w'],STDERR],$pipes);
    if (!$p) throw new RuntimeException('Cannot start writer');
    stream_set_timeout($pipes[1],10);
    if ($hold) check(trim((string)fgets($pipes[1]))==='admitted','existing Yii writer admitted');
    return static function () use ($pipes,$p,$hold) {
        if ($hold) fwrite($pipes[0],"finish\n");
        fclose($pipes[0]);
        $result=trim((string)fgets($pipes[1]));
        fclose($pipes[1]);
        if (proc_close($p)!==0) throw new RuntimeException('Writer failed');
        return $result;
    };
}

// Independent of YardState. Compare every public table with a separately restored dump.
function checksumTables(Connection $db,array $ignoreVersions=[]): array {
    $out=[];
    $tables=$db->createCommand("SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY tablename")->queryColumn();
    foreach ($tables as $t) {
        $table=$db->quoteTableName($t);
        $row='to_jsonb(t)';
        if (!empty($ignoreVersions[$t])) {
            $ids=implode(',',array_map('intval',array_keys($ignoreVersions[$t])));
            $cols=$t==='world_node'?"-'revision'-'updated_at'":"-'revision'";
            $row="(CASE WHEN t.id IN ($ids) THEN to_jsonb(t)$cols ELSE to_jsonb(t) END)";
        }
        $sql="SELECT encode(sha256(convert_to(coalesce(string_agg(v,'' ORDER BY v),''),'UTF8')),'hex')
            FROM (SELECT encode(sha256(convert_to(($row)::text,'UTF8')),'hex') v FROM $table t) q";
        $out[$t]=$db->createCommand($sql)->queryScalar();
    }
    return $out;
}

function totals(Connection $db): array {
    $sql="WITH RECURSIVE tree(id,lvl) AS (
        SELECT id,5 FROM world_node WHERE code LIKE 'yard-%' AND plot_kind='campsite'
        UNION ALL SELECT n.id,t.lvl+1 FROM world_node n INNER JOIN tree t ON t.id=n.parent_id
    ) SELECT lvl,count(*) FILTER (WHERE state='open') AS owned,
        count(*) FILTER (WHERE state='discovered') AS surveyed,count(*) FILTER (WHERE price>0) AS paid
        FROM world_map_cell c JOIN tree t ON t.id=c.parent_id GROUP BY lvl ORDER BY lvl";
    return array_map('intval',array_merge(...$db->createCommand($sql)->queryAll(PDO::FETCH_NUM)));
}

function journal(array $image): array {
    $dir=dirname(__DIR__,3).'/receipts-'.bin2hex(random_bytes(6));
    if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create private journal');
    $j=new YardJournal($dir);
    return [$j,$j->save('before',$image),$dir];
}

function fault(Connection $db,string $table,int $id,string $predicate,callable $fn,bool $deferred=false): void {
    if (!in_array($table,['craft_inventory','world_node'],true)) throw new RuntimeException('Unexpected table');
    $stage=$deferred?'commit':($table==='world_node'?'undo':'last_slot');
    $trigger=$deferred?'CONSTRAINT TRIGGER yard_fault AFTER':'TRIGGER yard_fault BEFORE';
    $delay=$deferred?'DEFERRABLE INITIALLY DEFERRED':'';
    $db->createCommand("CREATE FUNCTION pg_temp.yard_failure_$stage() RETURNS trigger LANGUAGE plpgsql AS
        $$ BEGIN RAISE EXCEPTION 'injected_$stage'; END $$")->execute();
    $db->createCommand("CREATE $trigger UPDATE ON $table $delay FOR EACH ROW
        WHEN (OLD.id=$id AND ($predicate)) EXECUTE FUNCTION pg_temp.yard_failure_$stage()")->execute();
    try { refused($fn,'injected_'.$stage,'injected failure at '.$stage); }
    finally { $db->createCommand("DROP TRIGGER yard_fault ON $table")->execute(); }
}

function verifyIndependent(Connection $db,array $plan): void {
    // Reconstruct from raw rows and IDs, independently of the selection/planning path.
    $stored=$plan['before'];
    $gifts=0;
    $observed=[];
    foreach ($plan['plans'] as $p) {
        $params=[':map'=>$p['parent'],':x'=>$p['x'],':y'=>$p['y']];
        $row=$db->createCommand("SELECT id,state,price,operation_id FROM world_map_cell
            WHERE parent_id=:map AND x=:x AND y=:y",$params)->queryOne();
        if (!$row || $row['state']!=='open' || (float)$row['price']!==0.0 ||
            ($row['operation_id']??null)!==($p['grants'][0]['previous']['operation_id']??null))
            throw new RuntimeException('Unexpected gift');
        $old=$p['grants'][0]['previous'];
        if (($old && $old['id']!==$row['id']) || (!$old && isset($stored['cells'][$row['id']])))
            throw new RuntimeException('Cell identity mismatch');
        ++$gifts;
        $params[':owner']=$p['owner'];
        if ($p['kind']==='node') {
            $id=$db->createCommand('SELECT id FROM world_node WHERE parent_id=:map AND position_x=:x AND position_y=:y
                AND owner_user_id=:owner AND status=\'active\'',$params)->queryScalar();
            if ($id!=$p['node']) throw new RuntimeException('Unexpected node');
        } else {
            $slot=$db->createCommand("SELECT i.slot FROM craft_inventory i JOIN craft_storage s ON s.id=i.storage_id
                WHERE s.node_id=:map AND s.owner_user_id=:owner AND i.user_id=:owner AND i.id=:item
                AND s.id=:store AND i.item_quantity=1",[':map'=>$p['parent'],':owner'=>$p['owner'],
                    ':item'=>$p['inventory'],':store'=>$p['store']])->queryScalar();
            if ($slot!=13+$p['x']+5*$p['y']) throw new RuntimeException('Unexpected slot');
        }
        $observed[$p['parent']]=true;
    }
    check(count($observed)===$gifts && $gifts===18,'18 verified destinations with same IDs, owner, storage, position and zero charge');
    $chest=$plan['plans'][14]['inventory'];
    check($db->createCommand("SELECT COUNT(*) FROM craft_container c
        JOIN craft_storage s ON s.container_inventory_id=c.id AND s.owner_user_id=c.user_id
        JOIN craft_inventory i ON i.storage_id=s.id AND i.container_id=c.id AND i.user_id=c.user_id
        WHERE c.id=:chest AND c.durability=67 AND i.item_quantity=1 AND i.item_id=1",[':chest'=>$chest])->queryScalar()==1,
        'chest inventory, durability, contents and ownership retained');
}

final class LoopbackProbe
{
    private $proc;
    private string $addr;
    private string $key;

    public function __construct() {
        $listener=stream_socket_server('tcp://127.0.0.1:0');
        $this->addr=stream_socket_get_name($listener,false);
        fclose($listener);
        $this->key=bin2hex(random_bytes(16));
        $this->proc=proc_open([PHP_BINARY,'-S',$this->addr,__DIR__.'/run.php'],
            [STDIN,['file','/dev/null','w'],['file','/dev/null','w']],$pipes,null,
            ['YARD_PROBE'=>$this->key]+getenv());
        if (!$this->proc) throw new RuntimeException('Cannot start loopback probe');
        for ($i=0;$i<80;$i++) {
            if (!proc_get_status($this->proc)['running']) throw new RuntimeException('Probe exited');
            if ($this->test('GET',200)) return;
            usleep(20000);
        }
        throw new RuntimeException('Loopback not ready');
    }

    public function test(string $method,int $status): bool {
        $ctx=stream_context_create(['http'=>['method'=>$method,'timeout'=>2,'ignore_errors'=>true,
            'header'=>'X-Yard-Probe: '.$this->key,'follow_location'=>0]]);
        $data=@file_get_contents('http://'.$this->addr.'/index.php?r=site/index',false,$ctx);
        if (!$data || !str_contains($http_response_header[0]??''," $status ")) return false;
        $output=json_decode($data,true);
        if ($status===503) return ($output['status']??0)===503 && in_array('Retry-After: 60',$http_response_header,true);
        return $output===($method==='GET'?['read'=>1]:['written'=>1]);
    }
    public function __destruct() {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc);
            proc_close($this->proc);
        }
    }
}
