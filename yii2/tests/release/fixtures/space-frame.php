<?php
/** Data for the isolated release-api.php CLI only. */
if (!isset($fixture,$db) || PHP_SAPI !== 'cli') exit(1);
switch ($argv[1]) {
    case 'space-before':
        $sql = [
            'ALTER TABLE world_template ADD COLUMN name TEXT',
            'CREATE TABLE world_map_cell (parent_id INTEGER,x INTEGER,y INTEGER,state TEXT)',
            'CREATE TABLE world_build (id INTEGER, node_id INTEGER, status TEXT)',
            'CREATE TABLE world_build_work (build_id INTEGER, ended_at INTEGER, last_seen_at INTEGER)',
            'CREATE TABLE craft_equipment_instance (id INTEGER PRIMARY KEY)',
        ];
        foreach ($sql as $q) $db->createCommand($q)->execute();
        foreach (['map_width INTEGER DEFAULT 5','map_height INTEGER DEFAULT 5','map_origin_x INTEGER DEFAULT -2',
            'map_origin_y INTEGER DEFAULT -2','settings_json TEXT','footprint_json TEXT','plot_kind TEXT','template_id INTEGER','label TEXT'] as $spec) {
            $db->createCommand('ALTER TABLE world_node ADD COLUMN '.$spec)->execute();
        }
        $db->createCommand()->insert('world_template',['id'=>10,'code'=>'mine','name'=>'Дом','kind'=>'BUILDING'])->execute();
        foreach ([[2,'COUNTRY',0,-1],[3,'REGION',1,0],[4,'SETTLEMENT',0,0],[5,'PLOT',0,-1],[6,'BUILDING',1,0]] as [$id,$kind,$x,$y]) {
            $db->createCommand()->insert('world_node', [
                'id'=>$id,'code'=>"space-$id",'slug'=>"space-$id",'name'=>"Место $id",'root_id'=>1,
                'node_type'=>$kind,'parent_id'=>$id-1,'depth'=>$id-1,'position_x'=>$x,'position_y'=>$y,
                'owner_user_id'=>1,'plot_kind'=>$id===5?'campsite':null,'settings_json'=>$id===6?'{"walk_entrances":[[1,0,"S",0,2]]}':null,
                'created_at'=>1,'updated_at'=>1,
            ])->execute();
            $db->createCommand()->insert('world_map_cell',['parent_id'=>$id-1,'x'=>$x,'y'=>$y,'state'=>'open'])->execute();
            for ($i=1;$i<=$id;++$i) {
                $db->createCommand()->insert('world_node_closure',['ancestor_id'=>$i,'descendant_id'=>$id,'distance'=>$id-$i])->execute();
            }
        }
        break;
    case 'space-budget':
        $db->createCommand()->insert('economy_subject',['id'=>2,'node_id'=>6,'created_at'=>1])->execute();
        $db->createCommand()->insert('economy_account',['id'=>3,'subject_id'=>2,'role'=>'budget','amount'=>'5432.1010','reserved'=>'43.2100'])->execute();
        break;
    case 'space-state':
        foreach (['world_node','world_node_closure','world_map_cell','economy_subject','economy_account','economy_transfer','world_build'] as $table) {
            $rows=$db->createCommand("SELECT * FROM $table ORDER BY 1,2")->queryAll();
            echo hash('sha256',json_encode($rows));
        }
        break;
    case 'space-private':
        $db->createCommand()->update('world_node',['visibility'=>'private'],['id'=>6])->execute();
        break;
    case 'space-legacy':
        $db->createCommand()->update('world_node',['map_width'=>20,'map_origin_x'=>-10],['id'=>3])->execute();
        break;
    case 'space-rollback':
        // On a disposable DB only. Production rollback keeps the additive view.
        $db->createCommand('DROP VIEW world_space_v1')->execute();
        break;
}
