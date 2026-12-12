<?php
/** @author Alex Moir */
declare(strict_types=1);
require_once __DIR__ . '/../src/Operations/Submodule/Hl7Adt/Builder/AdtMessageBuilder.php';
require_once __DIR__ . '/../src/Operations/Submodule/Hl7Adt/Service/AdtSourceIdentity.php';

use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Builder\AdtMessageBuilder;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\AdtSourceIdentity;

function assertSameValue($expected, $actual): void {
    if ($expected !== $actual) {
        throw new RuntimeException(var_export([$expected, $actual], true));
    }
}
$facility = ['facility_code'=>'EME','name'=>'Example Hospital'];
assertSameValue('EME', AdtSourceIdentity::resolve([], $facility)['authority']);
assertSameValue('Example Hospital', AdtSourceIdentity::resolve([], ['name'=>'Example Hospital'])['sender']);
assertSameValue(true, AdtSourceIdentity::resolve([], [])['fallback']);
$identity = AdtSourceIdentity::resolve(['hl7_sending_facility'=>'ED1','hl7_assigning_authority'=>'EHR','hl7_assigning_authority_oid'=>'2.16.840.1.123'], $facility);
assertSameValue(['sender'=>'ED1','authority'=>'EHR','oid'=>'2.16.840.1.123','fallback'=>false], $identity);
assertSameValue(false, AdtSourceIdentity::validOid('2.016.840'));
assertSameValue(false, AdtSourceIdentity::validOid('1.40.1'));
$builder = new AdtMessageBuilder(sendingFacility:$identity['sender'], assigningAuthority:$identity['authority'], assigningAuthorityOid:$identity['oid']);
$episode = ['id'=>11,'pid'=>678,'eid'=>98765,'type'=>'ED','chief_complaint'=>'Test'];
$patient = ['pubpid'=>'00012345','fname'=>'Test','lname'=>'Patient'];
$location = ['unit_name'=>'ED','code'=>'ROOM01'];
foreach (['A01','A02','A03','A04','A08','A14','A15','A16','A25','A26','A27'] as $event) {
    $method = 'build' . $event;
    $message = method_exists($builder,$method)
        ? $builder->$method($episode,$patient,$location) : $builder->buildPending($event,$episode,$patient,$location);
    $segments = [];
    foreach (explode("\r",trim($message,"\r")) as $segment) {
        $fields = explode('|',$segment);
        $segments[$fields[0]] = $fields;
    }
    assertSameValue('ED1', $segments['MSH'][3]);
    assertSameValue('00012345^^^EHR&2.16.840.1.123&ISO^MR~678^^^EHR&2.16.840.1.123&ISO^PI', $segments['PID'][3]);
    assertSameValue('11^^^EHR&2.16.840.1.123&ISO^AN', $segments['PID'][18]);
    assertSameValue('98765^^^EHR&2.16.840.1.123&ISO^VN', $segments['PV1'][19]);
    assertSameValue('ED^ROOM01^^ED1', $segments['PV1'][3]);
    if (in_array($event,['A01','A04','A08'],true)) {
        assertSameValue('^Test', $segments['PV2'][3]);
        assertSameValue('', $segments['PV2'][5]);
        assertSameValue('', $segments['PV2'][6]);
    }
}
$missing = explode('|',explode("\r",$builder->buildA08($episode,['fname'=>'Test','lname'=>'Patient']))[2]);
assertSameValue('678^^^EHR&2.16.840.1.123&ISO^PI', $missing[3]);
$noAccount = $episode;
unset($noAccount['id']);
$noAccountPid = explode('|', explode("\r", $builder->buildA08($noAccount, $patient))[2]);
assertSameValue('', $noAccountPid[18]);
echo "PASS: native MRN, local patient and encounter identifiers, facility defaults, OID and A08 visit context\n";
