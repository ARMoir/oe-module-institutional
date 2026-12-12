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

date_default_timezone_set('America/New_York');
function sqlQuery(string $sql,array $binds): ?array {
    if (str_contains($sql,'FROM list_options')) {
        return match(implode(':',$binds)) {
            'language:english'=>['title'=>'English','notes'=>'en'],
            'marital:married'=>['title'=>'Married','notes'=>'M'],
            'race:white'=>['title'=>'White','notes'=>'2106-3'],
            'ethnicity:not_hisp_or_latin'=>['title'=>'Not Hispanic or Latino','notes'=>'2186-5'],
            default=>null
        };
    }
    if (str_contains($sql,'FROM users')) { return ['fname'=>'Synthetic','lname'=>'Operator','npi'=>'1234567890']; }
    return null;
}
function parts(string $message): array {
    $result=[];
    foreach (explode("\r",trim($message,"\r")) as $line) {
        $f=explode('|',$line);$result[$f[0]]=$f;
    }
    return $result;
}
$p=array_replace($patient,['street'=>'1 Test','country_code'=>'CA','phone_home'=>'',
    'phone_cell'=>'+1 555 0101','phone_biz'=>'555-0202 ext 9','language'=>'english','status'=>'married',
    'race'=>'white','ethnicity'=>'not_hisp_or_latin','ss'=>'111-22-3333','title'=>'Dr']);
$ep=array_replace($episode,['start_datetime'=>'2026-07-01 09:00:00','event_datetime'=>'2026-07-01 11:15:00',
    'planned_datetime'=>'2026-07-01 14:00:00','event_operator_id'=>7,
    'previous_location'=>['unit_name'=>'ED','current_code'=>'OLD'],
    'native_provider_id'=>8]);
$r=parts($builder->buildA02($ep,$p,$location));
assertSameValue('UNICODE UTF-8',$r['MSH'][17]);
assertSameValue('20260701111500-0400',$r['EVN'][6]);
assertSameValue('20260701140000-0400',$r['EVN'][3]);
assertSameValue('7',explode('^',$r['EVN'][5])[0]);
assertSameValue('PRN',explode('^',$r['EVN'][5])[12]);
assertSameValue('ED^OLD^^ED1',$r['PV1'][6]);
assertSameValue('ED^ROOM01^^ED1',$r['PV1'][3]);
assertSameValue('20260701090000-0400',$r['PV1'][44]);
assertSameValue('CAN',explode('^',$r['PID'][11])[5]);
assertSameValue('+1 555 0101^ORN^CP',$r['PID'][13]);
assertSameValue('555-0202 ext 9^WPN^PH',$r['PID'][14]);
assertSameValue('en^English^ISO639',$r['PID'][15]);
assertSameValue('M^Married^HL70002',$r['PID'][16]);
assertSameValue('',$r['PID'][19]);
assertSameValue('',$r['PID'][10]);
assertSameValue('',$r['PID'][22]);
assertSameValue('1234567890',explode('^',$r['PV1'][7])[0]);
assertSameValue('NPI',explode('^',$r['PV1'][7])[12]);
$opt=new AdtMessageBuilder(includeSsn:true,includeRaceEthnicity:true);
$r=parts($opt->buildA04($ep,$p));
assertSameValue('111223333',$r['PID'][19]);
assertSameValue('2106-3^White^CDCREC',$r['PID'][10]);
assertSameValue('2186-5^Not Hispanic or Latino^CDCREC',$r['PID'][22]);
assertSameValue('',parts($opt->buildA04($ep,array_replace($p,['ss'=>'3333'])))['PID'][19]);
foreach (['ADMIT'=>'09','SNF'=>'03','DISCHARGE_HOME'=>'01','AMA'=>'07','EXPIRE'=>'20','TRANSFER'=>'','DISCHARGE'=>'','LWBS'=>'','UNKNOWN'=>''] as $disposition=>$expected) {
    $r=parts($builder->buildA03(array_replace($ep,['disposition'=>$disposition,'end_datetime'=>'2026-07-01 13:00:00']),$p));
    assertSameValue($expected,$r['PV1'][36]);
}
assertSameValue('U',parts($builder->buildA08(array_replace($ep,['type'=>'AL']),$p))['PV1'][2]);
assertSameValue('O',parts($builder->buildA01(array_replace($ep,['type'=>'OBS']),$p))['PV1'][2]);
$missingCountry=parts($builder->buildA08($ep,array_replace($p,['country_code'=>''])));
assertSameValue('',explode('^',$missingCountry['PID'][11])[5]??'');
echo "PASS: timezone, event operator, prior location, contacts, consent-controlled demographics, disposition and class\n";

$originalZone=date_default_timezone_get();
try {
    foreach ([
        ['UTC','2026-03-08 01:59:59','20260308015959+0000'],
        ['America/New_York','2026-01-15 10:00:00','20260115100000-0500'],
        ['America/New_York','2026-03-08 01:59:59','20260308015959-0500'],
        ['America/New_York','2026-03-08 03:00:00','20260308030000-0400'],
        ['America/New_York','2026-11-01 00:59:59','20261101005959-0400'],
        ['America/New_York','2026-11-01 02:00:00','20261101020000-0500'],
        ['UTC','2026-11-01T01:30:00-04:00','20261101013000-0400'],
        ['UTC','2026-11-01T01:30:00-05:00','20261101013000-0500'],
    ] as [$zone,$stamp,$expected]) {
        date_default_timezone_set($zone);
        $r=parts($builder->buildA03(array_replace($episode,[
            'start_datetime'=>$stamp,'event_datetime'=>$stamp,'end_datetime'=>$stamp
        ]),$patient));
        assertSameValue($expected,$r['EVN'][6]);
        assertSameValue($expected,$r['PV1'][44]);
        assertSameValue($expected,$r['PV1'][45]);
    }
} finally { date_default_timezone_set($originalZone); }
echo "PASS: UTC, Eastern winter/summer, DST boundaries and explicit repeated-hour offsets\n";
