<?php
use yii\db\Connection;
use yii\db\Query;

/** Keep only the reversible fields in the private receipt. No account data or inventory contents. */
final class YardState
{
    private const MUTABLE=[
        'world_node'=>['position_x','position_y','footprint_json','revision','updated_at'],
        'craft_inventory'=>['slot','revision'],
        'craft_storage'=>['revision'],
    ];
    private const FIXED=[
        'world_node_closure','world_premises_purchase','world_presence','world_membership','world_slot',
        'world_slot_entitlement','world_build','world_build_work','world_source_work','world_crop_cycle',
        'world_bed_active_cycle','world_shelter_deployment','world_lodging_interval','world_furnishing_rule',
        'craft_container','craft_equipment_instance','craft_equipment_exposure','craft_equipment_wear_history',
        'craft_wear_assignment','craft_item','craft_station','equipment_reservation','equipment_reservation_guard',
        'inventory_movement','inventory_reservation','economy_account','economy_transfer','economy_budget_reservation',
        'credit_transfer_history','history_balance','game_command','world_audit',
    ];

    public function __construct(private Connection $db) {}

    public function lock(): void {
        $tables=array_merge(array_keys(self::MUTABLE),self::FIXED,['world_map_cell','persone','user']);
        sort($tables);
        $tables=array_map($this->db->quoteTableName(...),$tables);
        $this->db->createCommand('LOCK TABLE '.implode(',',$tables).' IN SHARE ROW EXCLUSIVE MODE NOWAIT')->execute();
    }

    /** Catch trigger side effects as well as direct DML, before the outer COMMIT. */
    public function assertWriteScope(): void {
        $this->db->createCommand('SET CONSTRAINTS ALL IMMEDIATE')->execute();
        $sql="SELECT current_setting('track_counts')='on' AND NOT EXISTS (
            SELECT 1 FROM pg_stat_xact_user_tables
            WHERE (schemaname<>'public' OR relname NOT IN
                ('world_node','world_map_cell','craft_inventory','craft_storage'))
              AND (n_tup_ins<>0 OR n_tup_upd<>0 OR n_tup_del<>0))";
        if (!$this->db->createCommand($sql)->queryScalar()) throw new RuntimeException('Unexpected transaction writes');
    }

    private function digest(string $table,string $where='',array $params=[]): string {
        // The large legacy ledger is locked against concurrent DML during the transfer.
        // Check the indexed bounds and file identity across readers. Every ledger write
        // in our transaction, including in-place changes, is forbidden by assertWriteScope.
        if ($table==='history_balance') {
            $bounds=$this->db->createCommand("SELECT min(id),max(id),pg_relation_filenode('history_balance'::regclass)
                FROM history_balance")->queryOne();
            return hash('sha256',serialize($bounds));
        }
        // Hash each row in the database. Stream a sorted multiset of fixed-length digests.
        $sql='SELECT sha256(convert_to(row_to_json(t)::text,\'UTF8\')) AS v FROM '.$table.' t '.$where.' ORDER BY v';
        $h=hash_init('sha256');
        foreach ($this->db->createCommand("SELECT encode(v,'hex') AS rowhash FROM ($sql) q",$params)->query() as $row)
            hash_update($h,$row['rowhash']);
        return hash_final($h);
    }

    public function capture(array $changes): array {
        $ids=array_fill_keys(array_keys(self::MUTABLE),[]);
        $maps=[];
        foreach ($changes as $p) {
            $maps[]=$p['parent'];
            array_push($ids['world_node'],$p['parent'],$p['camp']);
            if ($p['kind']==='node') $ids['world_node'][]=$p['node'];
            else {
                $ids['craft_inventory'][]=$p['inventory'];
                $ids['craft_storage'][]=$p['store'];
            }
        }
        $out=[];
        foreach ($ids as $table=>$list) {
            $out[$table]=[];
            foreach ((new Query())->from($table)->where(['id'=>$list])->orderBy('id')->all($this->db) as $row) {
                $part=array_intersect_key($row,array_flip(self::MUTABLE[$table]));
                $part['fixed']=hash('sha256',serialize(array_diff_key($row,$part)));
                $out[$table][$row['id']]=$part;
            }
            $out['guard'][$table]=$this->except($table,'id',$list);
        }
        $out['cells']=(new Query())->from('world_map_cell')->where(['parent_id'=>$maps])->orderBy('id')->indexBy('id')->all($this->db);
        $out['guard']['world_map_cell']=$this->except('world_map_cell','parent_id',$maps);
        foreach (self::FIXED as $table) $out['guard'][$table]=$this->digest($table);
        $out['guard']['wallet']=$this->digest('(SELECT id,user_id,credit,balance FROM persone)');
        return $out;
    }

    private function except(string $table,string $field,array $list): string {
        $values=implode(',',array_map('intval',array_unique($list)));
        return $this->digest($table,$values===''?'':"WHERE $field NOT IN ($values)");
    }
}
