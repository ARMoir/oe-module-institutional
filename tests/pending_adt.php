<?php
/** @author Alex Moir */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit(1); }
require_once __DIR__.'/../src/Operations/Submodule/Hl7Adt/Service/PendingEventService.php';
require_once __DIR__.'/../src/Operations/Submodule/Hl7Adt/Builder/AdtMessageBuilder.php';
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\PendingEventService;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Builder\AdtMessageBuilder;
$admit=['disposition_code'=>'ADMIT'];
$discharge=['disposition_code'=>'DISCHARGE'];
$transfer=['transfer_type'=>'TRANSFER','status'=>'PENDING','receiving_name'=>'CI Facility'];
$events=static fn(array $rows):array=>array_column($rows,0);
$cases=[
 [$events(PendingEventService::dispositionEvents(null,$admit)),['A14']],
 [$events(PendingEventService::dispositionEvents($admit,$admit)),[]],
 [$events(PendingEventService::dispositionEvents($admit,$discharge)),['A27','A16']],
 [$events(PendingEventService::dispositionEvents($discharge,$admit)),['A25','A14']],
 [$events(PendingEventService::dispositionEvents($discharge,$discharge+['depart_datetime'=>'2026-01-01'])),[]],
 [$events(PendingEventService::transferEvents(null,$transfer)),['A15']],
 [$events(PendingEventService::transferEvents($transfer,array_replace($transfer,['status'=>'ACCEPTED']))),[]],
 [$events(PendingEventService::transferEvents($transfer,array_replace($transfer,['status'=>'CANCELLED']))),['A26']],
 [$events(PendingEventService::transferEvents($transfer,array_replace($transfer,['status'=>'COMPLETED']))),[]],
 [$events(PendingEventService::transferEvents($transfer,array_replace($transfer,['receiving_name'=>'Other']))),['A26','A15']],
 [$events(PendingEventService::transferEvents(null,array_replace($transfer,['receiving_name'=>'']))),[]],
];
foreach($cases as [$actual,$expected]) {
 if($actual!==$expected) throw new RuntimeException('Unexpected pending transition');
}
$builder=new AdtMessageBuilder(processingId:'T');
$episode=['id'=>1,'pid'=>2,'type'=>'ED','pending_facility'=>'CI Facility'];
$patient=['fname'=>'Synthetic','lname'=>'Test','street'=>'1 Test','city'=>'Test City','state'=>'MA','postal_code'=>'00000','country_code'=>'USA'];
foreach(['A14'=>'A05','A15'=>'A15','A16'=>'A16','A25'=>'A21','A26'=>'A21','A27'=>'A21'] as $event=>$structure){
 $msg=$builder->buildPending($event,$episode,$patient);
 $segments=explode("\r",$msg);
 $msh=explode('|',$segments[0]);
 $pid=explode('|',$segments[2]);
 $pv1=explode('|',$segments[3]);
 if($msh[8]!=="ADT^{$event}^ADT_{$structure}" || $pid[11]!=='1 Test^^Test City^MA^00000^USA' ||
    (in_array($event,['A15','A26'],true) && $pv1[42]!=='^^^CI Facility')){
  throw new RuntimeException('Unexpected HL7 field placement: '.$event);
 }
}
echo "PASS: pending event transitions, message structures and field positions\n";
