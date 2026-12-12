<?php
/** @author Alex Moir */
declare(strict_types=1);
require_once __DIR__.'/../src/Operations/Submodule/Hl7Adt/Builder/AdtMessageBuilder.php';
require_once __DIR__.'/../src/Operations/Submodule/Hl7Mdm/Builder/MdmMessageBuilder.php';
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Mdm\Builder\MdmMessageBuilder;

function eq($a,$b): void { if ($a!==$b) { throw new RuntimeException(var_export([$a,$b],true)); } }
$s=['hl7_mdm_sending_app'=>'OE','hl7_mdm_receiving_app'=>'EHR','hl7_mdm_receiving_facility'=>'RCV',
    'hl7_mdm_processing_id'=>'T','hl7_mdm_availability'=>'AV','hl7_mdm_format'=>'TX'];
$identity=['sender'=>'ED','authority'=>'EHR','oid'=>''];
$episode=['id'=>20,'pid'=>10,'eid'=>30,'type'=>'ED'];
$patient=['pubpid'=>'00010','fname'=>'Synthetic','lname'=>'Test'];
$note=['id'=>1234,'authorized'=>1,'activity'=>1,'clinical_notes_type'=>'progress_note','note_title'=>'Progress Note',
    'note_mapping'=>'LOINC:11506-3','note_codes'=>'','description'=>"ASSESSMENT\r\nA~B|C^D& E\\F\r\n\r\nPLAN",
    'date'=>'2026-12-12','last_updated'=>'2026-12-12 10:11:12','author_id'=>8,'author_lname'=>'Smith','author_fname'=>'Ann'];
foreach (MdmMessageBuilder::FORMATS as $format) {
    $b=new MdmMessageBuilder(array_replace($s,['hl7_mdm_format'=>$format]),$identity);
    $message=$b->build($episode,$patient,$note);
    $parts=[];$obx=[];
    foreach (explode("\r",trim($message,"\r")) as $line) {
        $f=explode('|',$line);$parts[$f[0]]=$f;
        if ($f[0]==='OBX') { $obx[]=$f; }
    }
    eq('MDM^T02^MDM_T02',$parts['MSH'][8]);eq('T02',$parts['EVN'][1]);
    eq('00010^^^EHR^MR~10^^^EHR^PI',$parts['PID'][3]);eq('20^^^EHR^AN',$parts['PID'][18]);eq('30^^^EHR^VN',$parts['PV1'][19]);
    eq('progress_note',$parts['TXA'][2]);eq('TEXT',$parts['TXA'][3]);eq('OE-NOTE-1234^EHR',$parts['TXA'][12]);eq('DO',$parts['TXA'][17]);eq('AV',$parts['TXA'][19]);
    eq('11506-3^Progress Note^LN',$obx[0][3]);eq('F',$obx[0][11]);
    $escaped='A\\R\\B\\F\\C\\S\\D\\T\\ E\\E\\F';
    if ($format==='TX') { eq('TX',$obx[0][2]);eq("ASSESSMENT~".$escaped."~~PLAN",$obx[0][5]); }
    if ($format==='FT') { eq('FT',$obx[0][2]);eq("ASSESSMENT\\.br\\".$escaped."\\.br\\\\.br\\PLAN",$obx[0][5]); }
    if ($format==='MULTI') { eq(4,count($obx));eq($escaped,$obx[1][5]);eq('',$obx[2][5]); }
    if ($format==='ED') { eq('ED',$obx[0][2]);eq(str_replace("\r\n","\n",$note['description']),base64_decode(explode('^',$obx[0][5])[4])); }
    if ($format==='HTML') { eq('ED',$obx[0][2]);eq(true,str_contains(base64_decode(explode('^',$obx[0][5])[4]),'<br>')); }
}
[$plain,$html]=MdmMessageBuilder::content('<h2>Assessment</h2><p>Stable &amp; alert</p><ul><li>Follow up</li><li>Rest</li></ul>');
eq("Assessment\n\nStable & alert\n\n- Follow up\n- Rest",$plain);
eq(true,str_contains($html,'<li>Rest</li>'));
$b=new MdmMessageBuilder($s,$identity);
foreach ([['authorized'=>0],['activity'=>0],['description'=>''],['description'=>'<img src="x">']] as $changes) {
    try { $b->build($episode,$patient,array_replace($note,$changes)); }
    catch (DomainException) { continue; }
    throw new RuntimeException('Ineligible note was accepted');
}
try { $b->build($episode,$patient,$note,'T08'); throw new RuntimeException('Available document accepted as T08'); }
catch (DomainException) {}
$un=new MdmMessageBuilder(array_replace($s,['hl7_mdm_availability'=>'UN']),$identity);
eq(true,str_contains($un->build($episode,$patient,$note,'T08'),'MDM^T08^MDM_T02'));
echo "PASS: MDM text repetitions, FT, multiple OBX, ED, HTML, identity, authorization and lifecycle\n";
