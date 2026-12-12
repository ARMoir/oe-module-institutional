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
echo "PASS: ORU identifiers, preliminary/partial/final/corrected status, native order/report identity and result validation\n";
