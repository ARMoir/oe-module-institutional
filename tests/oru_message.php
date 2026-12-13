<?php
/** @author Alex Moir */
declare(strict_types=1);
require_once __DIR__.'/../src/Operations/Submodule/Hl7Adt/Builder/AdtMessageBuilder.php';
require_once __DIR__.'/../src/Operations/Submodule/Hl7Oru/Builder/OruMessageBuilder.php';

use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Oru\Builder\OruMessageBuilder;

function same($expected,$actual): void {
    if ($expected!==$actual) { throw new RuntimeException(var_export([$expected,$actual],true)); }
}
$s=['hl7_oru_sending_app'=>'OE','hl7_oru_receiving_app'=>'LAB','hl7_oru_receiving_facility'=>'RCV','hl7_oru_processing_id'=>'T'];
$b=new OruMessageBuilder($s,['sender'=>'ED','authority'=>'EHR','oid'=>'']);
$episode=['id'=>20,'pid'=>10,'eid'=>30,'type'=>'ED'];
$patient=['pubpid'=>'00010','fname'=>'Synthetic','lname'=>'Test'];
$row=['report_id'=>7,'order_id'=>1,'order_seq'=>1,'report_status'=>'prelim','procedure_code'=>'PANEL','procedure_name'=>'Panel',
      'result_id'=>17,'result_data_type'=>'N','result_code'=>'NA','result_text'=>'Sodium','result_loinc'=>'2951-2',
      'result'=>'140','units'=>'mmol/L','range'=>'135-145','abnormal'=>'no','result_status'=>'prelim','document_id'=>0,'comments'=>'a|b^c'];
foreach (['prelim'=>'P','final'=>'F','correct'=>'C'] as $status=>$expected) {
    $r=array_replace($row,['report_status'=>$status,'result_status'=>$status]);
    $message=$b->build($episode,$patient,[$r]);
    $parts=[];
    foreach (explode("\r",trim($message,"\r")) as $segment) {
        $f=explode('|',$segment);$parts[$f[0]]=$f;
    }
    same('ORU^R01^ORU_R01',$parts['MSH'][8]);
    same('00010^^^EHR^MR~10^^^EHR^PI',$parts['PID'][3]);
    same('20^^^EHR^AN',$parts['PID'][18]);
    same('30^^^EHR^VN',$parts['PV1'][19]);
    same('OE-ORD-1-1^EHR',$parts['OBR'][2]);
    same('OE-RPT-7^EHR',$parts['OBR'][3]);
    same('LAB',$parts['OBR'][24]);
    same(false,isset($parts['SPM']));
    same($expected,$parts['OBR'][25]);
    same('NM',$parts['OBX'][2]);
    same('NA^Sodium^99OE^2951-2^Sodium^LN',$parts['OBX'][3]);
    same('17',$parts['OBX'][4]);same('140',$parts['OBX'][5]);same($expected,$parts['OBX'][11]);
    same('a\\F\\b\\S\\c',$parts['NTE'][3]);
}
$partialRows=[$row,array_replace($row,['result_id'=>18,'result_status'=>'final'])];
same('A',OruMessageBuilder::status($partialRows));
$partialMessage=$b->build($episode,$patient,$partialRows);
foreach (explode("\r",$partialMessage) as $segment) {
    if (str_starts_with($segment,'OBR|')) {
        $fields=explode('|',$segment);
        same('LAB',$fields[24]);
        same('A',$fields[25]);
    }
}
foreach ([['result_status'=>'cancel'],['result_status'=>'error'],['report_status'=>'final'],['result'=>'bad'],['document_id'=>1]] as $changes) {
    try { $b->build($episode,$patient,[array_replace($row,$changes)]); }
    catch (DomainException) { continue; }
    throw new RuntimeException('Unsupported result was not rejected');
}
$specimen=['procedure_specimen_id'=>31,'procedure_order_id'=>1,'procedure_order_seq'=>1,
    'specimen_type_code'=>'119364003','specimen_type'=>'Serum specimen','type_binding'=>'SNOMED-CT:119364003',
    'collection_method_code'=>'28520004','collection_method'=>'Venipuncture','method_binding'=>'SNOMED-CT:28520004',
    'specimen_location_code'=>'368208006','specimen_location'=>'Left arm','site_binding'=>'SNOMED-CT:368208006',
    'volume_value'=>'2.500','volume_unit'=>'mL','comments'=>'clear|sample',
    'collected_date'=>'2026-12-12 15:00:00','condition_code'=>'HEM','specimen_condition'=>'Hemolyzed',
    'condition_binding'=>'HL7V20493:HEM'];
function segmentsOf(string $message,string $name): array {
    return array_values(array_map(static fn($s)=>explode('|',$s),
        array_filter(explode("\r",$message),static fn($s)=>str_starts_with($s,$name.'|'))));
}
foreach (['prelim','final','correct'] as $status) {
    $r=array_replace($row,['report_status'=>$status,'result_status'=>$status]);
    $message=$b->build($episode,$patient,[$r],null,[$specimen]);
    [$spm]=segmentsOf($message,'SPM');
    same('1',$spm[1]); same('OE-SPM-31&EHR',$spm[2]); same('119364003^Serum specimen^SCT',$spm[4]);
    same('28520004^Venipuncture^SCT',$spm[7]); same('368208006^Left arm^SCT',$spm[8]);
    same('2.500^mL&mL&UCUM',$spm[12]); same('clear\F\sample',$spm[14]);
    same('20261212150000',$spm[17]); same('HEM^Hemolyzed^HL70493',$spm[24]);
    same('17',segmentsOf($message,'OBX')[0][4]);
    same(true,strpos($message,"\rOBX|")<strpos($message,"\rSPM|"));
}
$second=array_replace($specimen,['procedure_specimen_id'=>32,'specimen_type_code'=>'local','type_binding'=>'',
    'specimen_type'=>'Local type','collection_date_low'=>'2026-12-12 14:00:00','collection_date_high'=>'2026-12-12 15:00:00']);
$multiple=$b->build($episode,$patient,[$row],null,[$specimen,$second]);
$spms=segmentsOf($multiple,'SPM');
same(2,count($spms)); same(1,count(segmentsOf($multiple,'OBX')));
same('2',$spms[1][1]); same('OE-SPM-32&EHR',$spms[1][2]); same('local^Local type^99OE',$spms[1][4]);
same('20261212140000^20261212150000',$spms[1][17]);
$oidBuilder=new OruMessageBuilder($s,['sender'=>'ED','authority'=>'EHR','oid'=>'1.2.3']);
same('OE-SPM-31&EHR&1.2.3&ISO',segmentsOf($oidBuilder->build($episode,$patient,[$row],null,[$specimen]),'SPM')[0][2]);
$textOnly=array_replace($specimen,['specimen_type_code'=>'','type_binding'=>'','specimen_type'=>'Observed material']);
same('^^^^^^^^Observed material',segmentsOf($b->build($episode,$patient,[$row],null,[$textOnly]),'SPM')[0][4]);
foreach ([[$specimen,$specimen],[array_replace($specimen,['procedure_order_seq'=>2])],
    [array_replace($specimen,['specimen_type_code'=>'','specimen_type'=>'','type_binding'=>''])],
    [array_replace($specimen,['collection_date_high'=>'2026-12-12 15:00:00'])]] as $bad) {
    try { $b->build($episode,$patient,[$row],null,$bad); }
    catch (DomainException) { continue; }
    throw new RuntimeException('Invalid specimen was not rejected');
}
echo "PASS: ORU identifiers, preliminary/partial/final/corrected status, native order/report identity, specimen and result validation\n";
