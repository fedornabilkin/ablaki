<?php
use common\modules\world\models\domain\{TerritoryPrice,SurveyLine};

$root = dirname(__DIR__,2).'/common/modules/world/';
require $root.'modules/economy/value/Money.php';
require $root.'models/domain/SurveyLine.php';
require $root.'models/domain/TerritoryPrice.php';

foreach ([[1,0],[0,1],[-1,0],[0,-1]] as [$dx,$dy]) {
    foreach (['2.0000'=>'1.7600','12.0000'=>'10.5600','0.0100'=>null,'1.7700'=>null,'900000000000000.0000'=>null] as $base=>$expected) {
        $data = ['grid'=>str_replace('0','1',SurveyLine::entry($dx,$dy))];
        $initial = TerritoryPrice::split($base,$data,false);
        if ($expected && $expected!==$initial['remaining']) throw new RuntimeException('Incorrect gift');
        $paid = 0;
        foreach (array_reverse(array_keys(str_split($data['grid']),'1',true)) as $i) {
            $r = TerritoryPrice::split($base,$data,false);
            $cost = $r['parts'][$i];
            $data['transactions'][$i] = ['price'=>$cost];
            $data['settled'][$i] = true;
            $data['grid'][$i] = '2';
            $paid += (int)str_replace('.','',$cost);
        }
        if ($paid !== (int)str_replace('.','',$initial['remaining'])) throw new RuntimeException('Sum changed');
        if (TerritoryPrice::split($base,['grid'=>SurveyLine::KNOWN],true)['remaining'] !== '0.0000') throw new RuntimeException('Already paid');
    }
}
foreach (['-0.5000','900000000000000.0001'] as $bad) {
    try { TerritoryPrice::split($bad,['grid'=>SurveyLine::KNOWN],false); throw new LogicException('Invalid amount'); }
    catch (UnexpectedValueException|OverflowException) {}
}
