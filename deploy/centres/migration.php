<?php
// The prior releases have newer migration names than the incoming activity table.
$tx=$db->beginTransaction();
try {
    $db->createCommand('CREATE SCHEMA yard_rehearsal')->execute();
    $db->createCommand("SET LOCAL search_path TO yard_rehearsal")->execute();
    $db->schema->defaultSchema='yard_rehearsal';
    $db->schema->refresh();
    $db->createCommand('CREATE TABLE migration(version varchar(180) PRIMARY KEY,apply_time integer)')->execute();
    $path=$root.'/console/world-migrations';
    $incoming='m261222_060000_world_player_days';
    $versions=array_map(static fn($v)=>basename($v,'.php'),glob($path.'/m*.php'));
    checkSlot(in_array('m261229_080000_camp_survey',$versions,true) && in_array($incoming,$versions,true),'both migration files');
    foreach ($versions as $v) if ($v!==$incoming) $db->createCommand()->insert('migration',['version'=>$v,'apply_time'=>time()])->execute();
    $runner=new class('rehearsal',$app,['db'=>$db,'migrationPath'=>$path,'migrationNamespaces'=>[],'interactive'=>false]) extends yii\console\controllers\MigrateController {
        public function pending():array {return $this->getNewMigrations();}
        public function runOne(string $v) {return $this->migrateUp($v);}
    };
    checkSlot($runner->pending()===[$incoming],'only the backdated migration is pending');
    checkSlot($runner->runOne($incoming)!==false && !$runner->pending(),'migrate once and repeat');
    $db->schema->refresh();
    $table=$db->schema->getTableSchema('world_player_day',true);
    checkSlot($table && count($table->columns)===6 && $table->primaryKey===['world_id','user_id','local_day','kind']
        && $db->createCommand('SELECT COUNT(*) FROM world_player_day')->queryScalar()==0,'empty table and expected key');
    $db->createCommand("INSERT INTO world_player_day VALUES (1,1,1,'visit',1,NULL),(1,1,1,'visit',1,NULL) ON CONFLICT DO NOTHING")->execute();
    checkSlot($db->createCommand('SELECT COUNT(*) FROM world_player_day')->queryScalar()==1,'duplicate visit does not add a row');
} finally {
    $tx->rollBack();
    $db->schema->defaultSchema='public';
    $db->schema->refresh();
}
checkSlot(!$db->createCommand("SELECT count(*) FROM pg_namespace WHERE nspname='yard_rehearsal'")->queryScalar(),'schema rolled back');
