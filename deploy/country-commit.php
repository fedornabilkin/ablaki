<?php
// Appended to the pinned class and the same bootstrap used for the read-only projection.
if (PHP_SAPI!=='cli' || getenv('COUNTRY_OPERATION')!=='ablakia-one-100000-v1'
    || getenv('PG_DB_HOST')!=='ablaki-pg-production') throw new LogicException('country.environment');
$check = $db->createCommand("SELECT (current_database()='ablaki_production' AND current_setting('server_version_num')::int/10000=16
    AND NOT pg_is_in_recovery() AND current_setting('transaction_read_only')='off'
    AND EXISTS (SELECT 1 FROM ablaki_cutover.receipt WHERE id=1 AND completed IS NOT NULL))::int")->queryScalar();
if ((int)$check!==1) throw new LogicException('country.activation');
$transfer = new CountryTransfer($db);
$plan = $transfer->run();
if ($plan['countries']!==1 || $plan['regions']!==2 || $plan['objects']!==75 || $plan['pairs']!==2775
    || $plan['camps']!==5 || $plan['cells']!==703 || $plan['paid']!==45 || $plan['shifted']!==0
    || $plan['credited_cr']!=='100000.0000') throw new LogicException('country.baseline');
$applied = $plan['verified'] ? $plan : $transfer->run($plan['preview']);
// Fresh connection. A failed verification requires read-only review, not a blind retry.
$db->close();
$db->createCommand("SET default_transaction_read_only=on")->execute();
$receipt = $transfer->run();
if (!$applied['verified'] || !$receipt['verified'] || $receipt['changed']
    || array_diff_assoc($receipt,['changed'=>0]+$applied)) throw new LogicException('country.review');
$report = ['applied'=>$applied['changed'],'fresh_check'=>1];
foreach (['countries','regions','objects','pairs','camps','cells','paid','shifted'] as $name) $report[$name]=$receipt[$name];
foreach (['credited','debited','issued'] as $line) {
    $amount = $receipt[$line.'_cr'];
    if (!preg_match('/^[0-9]+[.][0-9]{4}$/D',$amount)) throw new LogicException('country.amount');
    $report[$line.'_units']=(int)str_replace('.','',$amount);
}
echo json_encode($report,JSON_THROW_ON_ERROR),"\n";
