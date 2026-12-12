<?php
/** @author Alex Moir */
declare(strict_types=1);
require_once __DIR__.'/../src/Operations/Submodule/Hl7Adt/Builder/AdtSupplementalSegments.php';
require_once __DIR__.'/../src/Operations/Submodule/Hl7Adt/Builder/AdtMessageBuilder.php';
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Builder\AdtMessageBuilder;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Builder\AdtSupplementalSegments;
function eq($a,$b): void { if ($a!==$b) { throw new RuntimeException(var_export([$a,$b],true)); } }
$dx=[['code_type'=>'ICD10','code'=>'E11.9','description'=>'Type 2 diabetes'],
    ['code_type'=>'ICD10','code'=>'E119'],['code_type'=>'CPT4','code'=>'99281'],
    ['code_type'=>'SNOMED','code'=>'44054006','description'=>'Diabetes']];
$contacts=[['last_name'=>'Synthetic','first_name'=>'Casey','phone'=>'555|0101','relationship_code'=>'FND','relationship_title'=>'Friend']];
$ins=[['company_id'=>'9','company_name'=>'Payer','type'=>'secondary','plan_name'=>'Plan','policy_number'=>'P~9',
    'effective_start'=>'2026-01-01','effective_end'=>'2026-12-31','subscriber_lname'=>'Synthetic',
    'subscriber_fname'=>'Casey','subscriber_DOB'=>'1990-01-01','group_number'=>'G9'],
    ['company_id'=>'10','company_name'=>'Other','type'=>'primary','plan_name'=>'']];
eq(2,count(AdtSupplementalSegments::diagnoses($dx)));
eq(1,count(AdtSupplementalSegments::insurance($ins,'EHR')));
$e=['id'=>12,'pid'=>34,'eid'=>56,'type'=>'ED','chief_complaint'=>'Test',
    'adt_supplemental'=>['diagnoses'=>$dx,'insurance'=>$ins,'contacts'=>$contacts]];
$p=['fname'=>'Synthetic','lname'=>'Patient','pubpid'=>'00034'];
$b=new AdtMessageBuilder(assigningAuthority:'EHR');
foreach (['A01','A03','A04','A08'] as $event) {
    $method='build'.$event;
    $segments=array_map(fn($s)=>explode('|',$s),explode("\r",trim($b->$method($e,$p),"\r")));
    $kinds=array_column($segments,0);
    eq(true,array_search('PID',$kinds)<array_search('NK1',$kinds) && array_search('NK1',$kinds)<array_search('PV1',$kinds)
        && array_search('PV1',$kinds)<array_search('DG1',$kinds) && array_search('DG1',$kinds)<array_search('IN1',$kinds));
    $d=$segments[array_search('DG1',$kinds)];eq('E11.9^Type 2 diabetes^I10',$d[3]);eq('U',$d[6]);
    $n=$segments[array_search('NK1',$kinds)];eq('Synthetic^Casey',$n[2]);eq('FND^Friend^HL70063',$n[3]);eq('555\\F\\0101^PRN^PH',$n[5]);
    $i=$segments[array_search('IN1',$kinds)];eq('^Plan',$i[2]);eq('9^^^EHR',$i[3]);eq('20260101',$i[12]);eq('20261231',$i[13]);eq('2',$i[22]);eq('',$i[23]);eq('P\\R\\9',$i[36]);
}
foreach (['A02','A14','A15','A16','A25','A26','A27'] as $event) {
    $m=$event==='A02'?$b->buildA02($e,$p):$b->buildPending($event,$e,$p);
    eq(false,preg_match('/\r(?:NK1|DG1|IN1)\|/',$m)===1);
}
eq(false,preg_match('/\r(?:NK1|DG1|IN1)\|/',implode("\r",$b->patientVisitSegments($e,$p)))===1);
echo "PASS: ADT-only optional DG1, NK1, IN1, segment order, identity, dates and escaped values\n";

foreach (['primary'=>1,'secondary'=>2,'tertiary'=>3] as $level=>$priority) {
    $row=array_replace($ins[0],['type'=>$level]);
    $i=explode('|',AdtSupplementalSegments::insurance([$row],'EHR')[0]);
    eq((string)$priority,$i[22]);eq('',$i[23]);
}

// Exercise the actual supplemental loader with controlled native-service failures.
require_once __DIR__.'/../src/Operations/Submodule/Hl7Adt/Service/AdtSupplementalDataService.php';
final class TestSupplementalQuery {
    public static array $native=['date'=>'2026-07-01','sensitivity'=>''];
    public static int $calls=0;
    public static bool $failDiagnoses=false;
    public static function querySingleRow($sql,$binds,$log) { self::$calls++; return self::$native; }
    public static function fetchRecordsNoLog($sql,$binds): array {
        if (str_contains($sql,'issue_encounter')) {
            if (self::$failDiagnoses) { throw new RuntimeException('synthetic query error'); }
            return [['diagnosis'=>'ICD10:E11.9','title'=>'Diabetes']];
        }
        return [];
    }
}
final class TestSupplementalInsurance {
    public function getEffectiveInsuranceRows($pid,$day): array { throw new RuntimeException('synthetic insurance error'); }
}
class_alias(TestSupplementalQuery::class,'OpenEMR\\Common\\Database\\QueryUtils');
class_alias(TestSupplementalInsurance::class,'OpenEMR\\Services\\InsuranceService');
$service=new \OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\AdtSupplementalDataService();
$episode=$e+['facility_id'=>1];
$patient=$p+['contact_relationship'=>'Synthetic Contact','phone_contact'=>'555-0101'];
$enabled=['hl7_include_diagnoses'=>'1','hl7_include_contacts'=>'1','hl7_include_insurance'=>'1'];
eq([],$service->load($episode,$patient,[]));eq(0,TestSupplementalQuery::$calls);
$data=$service->load($episode,$patient,$enabled);
eq(1,count($data['diagnoses']));eq(1,count($data['contacts']));eq(false,isset($data['insurance']));
TestSupplementalQuery::$failDiagnoses=true;
$data=$service->load($episode,$patient,$enabled);
eq(false,isset($data['diagnoses']));eq(1,count($data['contacts']));
TestSupplementalQuery::$native['sensitivity']='sensitive';
eq([],$service->load($episode,$patient,$enabled));
TestSupplementalQuery::$native['sensitivity']='';
eq([],$service->load(array_replace($episode,['type'=>'BH']),$patient,$enabled));
eq([],$service->load(array_replace($episode,['type'=>'bh']),$patient,$enabled));
TestSupplementalQuery::$native=['date'=>'2026-07-01'];
eq([],$service->load($episode,$patient,$enabled));
echo "PASS: supplemental failure isolation, opt-in gating and sensitive/BH exclusion\n";
