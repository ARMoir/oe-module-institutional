<?php
/** @author Alex Moir */
declare(strict_types=1);
require_once __DIR__.'/../src/Core/Service/FacilityRequestScope.php';
use OpenEMR\Modules\Institutional\Core\Service\FacilityRequestScope;
function check($expected,$actual): void { if ($expected!==$actual) { throw new RuntimeException(var_export([$expected,$actual],true)); } }
check(0,FacilityRequestScope::requested([],[]));
check(2,FacilityRequestScope::requested(['facility_id'=>'2'],[]));
check(2,FacilityRequestScope::requested([],['facility_id'=>'2']));
check(2,FacilityRequestScope::requested(['facility_id'=>'2'],['facility_id'=>'2']));
foreach ([['0','0'],['-1','-1'],['2','3'],['2abc','2abc'],['',''],[[],[]]] as [$a,$b]) {
    try { FacilityRequestScope::requested(['facility_id'=>$a],['facility_id'=>$b]); }
    catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('Invalid or conflicting facility accepted');
}
$row=['facility_id'=>2,'pid'=>4,'eid'=>8];
check(true,FacilityRequestScope::matches($row,2,4,8));
check(false,FacilityRequestScope::matches($row,1,4,8));
check(false,FacilityRequestScope::matches($row,2,5,8));
check(false,FacilityRequestScope::matches($row,2,4,9));
echo "PASS: explicit facility, conflicting/invalid request, episode patient/visit/facility match\n";
