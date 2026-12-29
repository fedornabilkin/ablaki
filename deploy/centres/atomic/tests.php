<?php
use common\services\user\FinancialMaintenance as Maintenance;
require __DIR__.'/checks.php';

$sites=scopeIds($db);
$batch=new YardBatch($db,$sites);
$standby=database(true);
$check=database();
$original=checksumTables($standby);
check(count($original)>100 && $original===checksumTables($check),count($original).' tables match the separate pg_restore database');
$initial=[5,61,12,40,6,133,26,5,7,450,0,0];
$changed=[5,61,12,40,6,151,23,5,7,450,0,0];
check(totals($check)===$initial,'initial L5-L7 rights and 45 paid cells');
$plan=$batch->preview();
$counts=['maps'=>41,'clear'=>23,'node'=>14,'slot'=>4,'new'=>15,'surveyed'=>3];
check(count($sites)===5 && $plan['counts']===$counts && count(array_unique(array_column($plan['plans'],'camp')))===3,
    '5 camps, 3 affected, 41 maps, 23 clear, 14 nodes, 4 items, 15 new cells and 3 surveyed');
$metadata=array_intersect_key($plan['before'],array_flip(['world_node','craft_inventory','craft_storage']));
$business=checksumTables($standby,$metadata);
foreach ($plan['plans'] as $p) {
    if (abs($p['x'])+abs($p['y'])!==1 || count($p['grants'])!==1) throw new RuntimeException('Unexpected distance');
}
$last=end($plan['plans']);
$first=reset($plan['plans']);
check($first['kind']==='node' && $last['kind']==='slot','all 18 targets one orthogonal step away');
[$j,$seal,$path]=journal($plan);
$gate=new WriterGate();
refused(fn()=>$batch->apply($gate,$j,$seal),'Write barrier not held','application refuses to write without an exclusive pause');
if (!is_dir($dir)) mkdir($dir,0700,true);
if (!is_file($dir.'/writers.lock')) fclose(fopen($dir.'/writers.lock','x'));
$http=new LoopbackProbe();
check($http->test('POST',200),'HTTP writer admitted before pause');
$finish=writer('hold');
$start=hrtime(true);
$gate->pause();
refused(fn()=>(new WriterGate())->pause(),'already in progress','second operator refused');
check(!$gate->drain(80) && Maintenance::paused(),'drain timeout keeps admission closed');
check(writer()()==='refused','new scheduled writer rejected while admitted writer is running');
check($finish()==='committed' && $gate->drain(1500),'admitted transaction finished before exclusive lease');
check(writer()()==='refused' && totals($check)===$initial,'writes blocked, independent SQL reads available');

check($http->test('POST',503) && $http->test('GET',200),'web hook rejects POST with 503 and Retry-After, admits allowlisted GET');
$tx=$check->beginTransaction();
try {
    $check->createCommand('UPDATE craft_inventory SET slot=slot WHERE id=:id',[':id'=>$last['inventory']])->execute();
    refused(fn()=>$batch->apply($gate,$j,$seal),'55P03','uncooperative writer forces immediate lock refusal');
} finally { $tx->rollBack(); }
$tx=$check->beginTransaction();
try {
    $check->createCommand('SELECT id FROM world_node WHERE id=:id FOR UPDATE',[':id'=>$first['node']])->queryScalar();
    refused(fn()=>$batch->apply($gate,$j,$seal),'55P03','held row forces bounded lock timeout');
} finally { $tx->rollBack(); }
refused(fn()=>$batch->apply($gate,$j,str_repeat('0',64)),'Receipt mismatch','wrong approval refused');
$other=$plan;
$other['plans'][0]['x']+=1;
[$stale,$staleSeal]=journal($other);
refused(fn()=>$batch->apply($gate,$stale,$staleSeal),'Stale preview','stale plan refused after recomputation');
fault($db,'craft_inventory',$last['inventory'],'NEW.slot<>13',
    fn()=>$batch->apply($gate,$j,$seal));
check(!file_exists($path.'/forward.json') && $original===checksumTables($check),'last item failure rolls back nodes, slots, revisions and grants');
[$attempt,$approved,$folder]=journal($plan);
$faultDb=database();
$fail=new YardBatch($faultDb,$sites);
fault($db,'craft_inventory',$last['inventory'],'NEW.slot<>13',
    fn()=>$fail->apply($gate,$attempt,$approved),true);
$faultDb->close();
$observer=new YardBatch($check,$sites);
check($observer->resolve($attempt,$approved,hash_file('sha256',$folder.'/forward.json'))==='before'
    && $original===checksumTables($check),'deferred COMMIT failure: receipt alone never proves success');
$batch->apply($gate,$j,$seal); // Simulate a lost acknowledgement.
$forward=hash_file('sha256',$path.'/forward.json');
check($observer->resolve($j,$seal,$forward)==='applied','lost acknowledgement resolved on a different connection');
check(totals($check)===$changed,'L6 151 owned, 23 discovered, no changes to 45 paid cells or 450 L7 cells');
verifyIndependent($check,$plan);
$done=checksumTables($check);
$delta=array_keys(array_diff_assoc($done,$original));
check($delta===['craft_inventory','craft_storage','world_map_cell','world_node'],'only four approved tables changed');
$zero=$observer->preview();
check($zero['counts']===['maps'=>41,'clear'=>41,'node'=>0,'slot'=>0,'new'=>0,'surveyed'=>0],'41/41 bindings, zero pending');
refused(fn()=>$batch->apply($gate,$j,$seal),'Stale preview','old request cannot repeat a committed transfer');
[$again,$newSeal]=journal($zero);
check($batch->apply($gate,$again,$newSeal)===null && checksumTables($check)===$done,'repeat does not regrant, move or change revisions');
check(writer()()==='refused','admission stays closed between transfer and verification');

// Emulate an out-of-band change to the synthetic chest. Put back only this exact test value.
$chest=$plan['plans'][14]['inventory'];
$cas=static fn($from,$to)=>$check->createCommand()->update('craft_container',
    ['durability'=>$to],['id'=>$chest,'durability'=>$from])->execute();
check($cas(67,66)===1 && $observer->resolve($j,$seal,$forward)==='conflict','intervening chest change detected');
refused(fn()=>$batch->undo($gate,$j,$seal,$forward),'Intervening changes','conflicting inverse refused');
check($cas(66,67)===1 && checksumTables($check)===$done,'intervening change preserved, test override removed by CAS');
// A newly granted free cell is now associated with a different value. Never delete it on a stale inverse.
$quote=static fn($from,$to)=>$check->createCommand()->update('world_map_cell',['price'=>$to],
    ['parent_id'=>$last['parent'],'x'=>$last['x'],'y'=>$last['y'],'state'=>'open','price'=>$from])->execute();
check($quote('0.0000','0.0800')===1 && $observer->resolve($j,$seal,$forward)==='conflict','changed price on a granted cell detected');
refused(fn()=>$batch->undo($gate,$j,$seal,$forward),'Intervening changes','inverse denied after a change to granted rights');
check($quote('0.0800','0.0000')===1 && checksumTables($check)===$done,'price change preserved until removed explicitly by the fixture');
fault($db,'world_node',$first['node'],'NEW.position_x=0 AND NEW.position_y=0',
    fn()=>$batch->undo($gate,$j,$seal,$forward));
check($done===checksumTables($check) && Maintenance::paused(),'incomplete inverse entirely rolled back with gate closed');
$inverse=$batch->undo($gate,$j,$seal,$forward);
check($observer->resolve($j,$seal,$forward,$inverse)==='restored','inverse confirmed from independent connection');
refused(fn()=>$batch->undo($gate,$j,$seal,$forward),'Intervening changes','duplicate inverse refused');
check(totals($check)===$initial && checksumTables($check,$metadata)===$business,'all business rows match pg_restore, including nested contents, rights, payments and history');
check($observer->preview()['counts']===$counts,'original occupancy restored');
$gate->resume();
check(!Maintenance::paused() && writer()()==='committed' && $http->test('POST',200),'write admission reopened and new transaction committed');
printf("Rehearsal including fault injections %.3fs\n",(hrtime(true)-$start)/1e9);

// A separate, clean window on the restored business state. Previous approvals are invalid.
$clean=$batch->preview();
check($clean['counts']===$counts && $clean!==$plan,'current revisions require a new approval after inverse');
[$cleanJournal,$cleanSeal,$cleanPath]=journal($clean);
$pause=new WriterGate();
$pause->pause();
check($pause->drain(1500),'clean window drained');
refused(fn()=>$batch->undo($pause,$j,$seal,$forward),'Previous pause expired','prior window receipt cannot authorize a new inverse');
$tClean=hrtime(true);
$cleanForward=$batch->apply($pause,$cleanJournal,$cleanSeal);
$client=new YardBatch(database(),$sites);
check($client->resolve($cleanJournal,$cleanSeal,$cleanForward)==='applied' && totals($check)===$changed
    && $client->preview()['counts']===$zero['counts'],'clean transfer, 41 bindings, no pending moves or grants');
verifyIndependent($check,$clean);
$t1=hrtime(true);
$batch->undo($pause,$cleanJournal,$cleanSeal,$cleanForward);
$back=hash_file('sha256',$cleanPath.'/inverse.json');
check((new YardBatch(database(),$sites))->resolve($cleanJournal,$cleanSeal,$cleanForward,$back)==='restored'
    && totals($check)===$initial && checksumTables($check,$metadata)===$business,
    'clean inverse, all business rows match after simulated loss of its acknowledgement');
$pause->resume();
$t2=hrtime(true);
check(writer()()==='committed' && $http->test('POST',200),'console and HTTP reopened after final verification');
printf("Fixture only: verified transfer %.3fs, inverse to resume %.3fs\n",($t1-$tClean)/1e9,($t2-$t1)/1e9);
