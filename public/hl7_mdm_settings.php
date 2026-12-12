<?php
/** @author Alex Moir */
declare(strict_types=1);
require_once __DIR__ . '/_bootstrap.php';

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Modules\Institutional\Core\Service\AclGuard;
use OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository\SettingsRepository;

AclGuard::requireAdmin();
$facilityId=(int)$_oei_facilityId;
$repo=new SettingsRepository();
$session=SessionWrapperFactory::getInstance()->getActiveSession();
$csrf=CsrfUtils::collectCsrfToken(session:$session);
$s=$repo->all($facilityId);
$error='';
$fields=[
    'transport'=>'Transport','mllp_host'=>'MLLP host','mllp_port'=>'MLLP port',
    'http_url'=>'HTTP endpoint URL','sending_app'=>'Sending application (MSH-3)',
    'sending_facility'=>'Sending facility (MSH-4)','receiving_app'=>'Receiving application (MSH-5)',
    'receiving_facility'=>'Receiving facility (MSH-6)','processing_id'=>'Processing ID',
    'ack_accepted_codes'=>'Accepted MLLP acknowledgment codes','mllp_connect_timeout'=>'Connect timeout (seconds)',
    'mllp_ack_timeout'=>'ACK timeout (seconds)','max_attempts'=>'Maximum attempts',
    'retry_interval_seconds'=>'Retry interval (seconds)','start_date'=>'Document export start date',
    'format'=>'Document format','availability'=>'Document availability (TXA-19)',
    'note_types'=>'Allowed native note-type IDs (comma separated)'
];
$checks=['enabled'=>'Enable MDM outbound','edits'=>'Send eligible edits of unavailable documents (T08)',
    'ack_validate_control_id'=>'Require matching MLLP acknowledgment control ID'];
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form']??'', $session)) {
        http_response_code(403); exit('CSRF validation failed');
    }
    $values=[];
    foreach ($fields as $key=>$label) {
        if (isset($_POST[$key]) && is_string($_POST[$key])) {
            $values['hl7_mdm_'.$key]=trim($_POST[$key]);
        }
    }
    foreach ($checks as $key=>$label) { $values['hl7_mdm_'.$key]=isset($_POST[$key])?'1':'0'; }
    if (isset($_POST['clear_bearer'])) { $values['hl7_mdm_http_bearer']=''; }
    elseif (!empty($_POST['bearer']) && is_string($_POST['bearer'])) {
        $values['hl7_mdm_http_bearer']=trim($_POST['bearer']);
    }
    // These two keys are shared with ADT, not independent namespaces.
    foreach (['hl7_assigning_authority','hl7_assigning_authority_oid'] as $key) {
        if (isset($_POST[$key]) && is_string($_POST[$key])) {
            $values[$key]=trim($_POST[$key]);
        }
    }
    $candidate=array_replace($s,$values);
    $types=\OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Mdm\Service\MdmDiscoveryService::allowlist($candidate['hl7_mdm_note_types']);
    $nativeTypes=[];
    $r=sqlStatement("SELECT option_id,title FROM list_options WHERE list_id='Clinical_Note_Type' AND activity=1 ORDER BY seq");
    while ($row=sqlFetchArray($r)) { $nativeTypes[$row['option_id']]=$row['title']; }
    $date=$candidate['hl7_mdm_start_date'];
    $validDate=$date!=='' && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)
        && date('Y-m-d',strtotime($date)?:0)===$date;
    if (!in_array($candidate['hl7_mdm_transport'],['MLLP','HTTP'],true)
        || !in_array($candidate['hl7_mdm_processing_id'],['T','P'],true)
        || !in_array($candidate['hl7_mdm_ack_accepted_codes'],['AA','CA','AA,CA'],true)) {
        $error=xl('Invalid transport, processing ID or acknowledgment policy.');
    } elseif (($date!=='' && !$validDate) || ($candidate['hl7_mdm_enabled']==='1' && !$validDate)) {
        $error=xl('Specify a valid document export start date before enabling MDM.');
    } elseif ($candidate['hl7_mdm_enabled']==='1' && $candidate['hl7_mdm_transport']==='HTTP' &&
        (!filter_var($candidate['hl7_mdm_http_url'],FILTER_VALIDATE_URL) ||
         !in_array(strtolower((string)parse_url($candidate['hl7_mdm_http_url'],PHP_URL_SCHEME)),['http','https'],true))) {
        $error=xl('Enter a valid HTTP or HTTPS endpoint.');
    } elseif ($candidate['hl7_mdm_enabled']==='1' && $candidate['hl7_mdm_transport']==='MLLP' &&
        $candidate['hl7_mdm_mllp_host']==='') {
        $error=xl('Enter an MLLP host.');
    }
    foreach (['mllp_port'=>65535,'mllp_connect_timeout'=>120,'mllp_ack_timeout'=>300,'max_attempts'=>100,'retry_interval_seconds'=>86400] as $key=>$max) {
        $value=$candidate['hl7_mdm_'.$key];
        if (!ctype_digit($value) || (int)$value<1 || (int)$value>$max) {
            $error=xl('Invalid port, timeout or retry setting.');
        }
    }
    if (!in_array($candidate['hl7_mdm_format'],\OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Mdm\Builder\MdmMessageBuilder::FORMATS,true)
        || !in_array($candidate['hl7_mdm_availability'],['AV','UN'],true)
        || array_diff($types,array_keys($nativeTypes))
        || ($candidate['hl7_mdm_enabled']==='1' && !$types)) {
        $error=xl('Select a valid format, availability and explicit allowlist of active native note types.');
    }
    if (!\OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\AdtSourceIdentity::validOid($candidate['hl7_assigning_authority_oid'])) {
        $error=xl('Invalid shared assigning authority OID.');
    }
    if ($candidate['hl7_mdm_enabled']==='1' && !sqlQuery(
        "SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='oei_hl7_mdm_outbound_log'"
    )) {
        $error=xl('Apply the MDM schema migration before enabling the interface.');
    }
    if ($error==='') {
        $repo->setMany($facilityId,$values,(int)$_oei_userId?:null);
        header('Location: hl7_mdm_settings.php?facility_id='.$facilityId.'&saved=1');
        exit;
    }
    $s=$candidate;
}
$href=institutional_bootstrap5_href($manifest);
function mdm_attr(string $value): string { return htmlspecialchars($value,ENT_QUOTES,'UTF-8'); }
$options=['transport'=>['MLLP','HTTP'],'processing_id'=>['T','P'],'ack_accepted_codes'=>['AA','CA','AA,CA'],
    'format'=>['TX','FT','MULTI','ED','HTML'],'availability'=>['AV','UN']];
$nativeTypes=[];
$r=sqlStatement("SELECT option_id,title FROM list_options WHERE list_id='Clinical_Note_Type' AND activity=1 ORDER BY seq");
while ($row=sqlFetchArray($r)) { $nativeTypes[$row['option_id']]=$row['title']; }
$formatLabels=['TX'=>'TX — plain text, ~ line breaks','FT'=>'FT — formatted text, HL7 line breaks',
    'MULTI'=>'Multiple TX OBX segments','ED'=>'ED — Base64 plain text','HTML'=>'ED — Base64 sanitized HTML',
    'AV'=>'AV — available for patient care','UN'=>'UN — unavailable for patient care'];
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= xlt('HL7 MDM Settings') ?></title>
<?php if ($href): ?><link rel="stylesheet" href="<?= mdm_attr($href) ?>"><?php endif; ?>
<link rel="stylesheet" href="<?= mdm_attr(institutional_theme_css_href()) ?>"></head>
<body class="<?= ($_oei_theme??'light')==='dark'?'bg-dark text-light':'bg-light text-dark' ?>">
<div class="container py-3">
<div class="d-flex justify-content-between flex-wrap gap-2 mb-3">
<h1 class="h4"><?= xlt('HL7 MDM Settings') ?></h1>
<div><a class="btn btn-outline-secondary" href="settings.php?facility_id=<?= $facilityId ?>"><?= xlt('Institutional Settings') ?></a>
<a class="btn btn-outline-secondary" href="hl7_mdm_log.php?facility_id=<?= $facilityId ?>"><?= xlt('MDM Log') ?></a></div></div>
<?php if ($error!==''): ?><div class="alert alert-danger"><?= mdm_attr($error) ?></div><?php endif; ?>
<?php if (isset($_GET['saved'])): ?><div class="alert alert-success"><?= xlt('MDM settings saved.') ?></div><?php endif; ?>
<div class="alert alert-info"><?= xlt('The MDM interface is independent of ADT delivery. The identifier assigning authority fields below are shared with ADT. A start date is required to prevent unintended historical export. Verify receiver mappings before production use.') ?></div>
<form method="post" action="hl7_mdm_settings.php?facility_id=<?= $facilityId ?>">
<input type="hidden" name="csrf_token_form" value="<?= mdm_attr($csrf) ?>">
<div class="card mb-3"><div class="card-header"><?= xlt('Document eligibility and acknowledgment policy') ?></div><div class="card-body">
<?php foreach ($checks as $key=>$label): ?>
<div class="form-check mb-2"><input class="form-check-input" type="checkbox" name="<?= mdm_attr($key) ?>" id="<?= mdm_attr($key) ?>" <?= $s['hl7_mdm_'.$key]==='1'?'checked':'' ?>>
<label class="form-check-label" for="<?= mdm_attr($key) ?>"><?= text(xl($label)) ?></label></div>
<?php endforeach; ?>
<p class="text-muted small"><?= xlt('Only active authorized clinical notes from allowed note types are eligible. Authorization is not proof of signature. Behavioral health and explicitly sensitive encounters are excluded. T08 edits are permitted only for unavailable documents; changes to available documents require reconciliation.') ?></p>
</div></div>
<div class="card mb-3"><div class="card-header"><?= xlt('Independent MDM routing, content and retry configuration') ?></div><div class="card-body row g-3">
<?php foreach ($fields as $key=>$label): ?><div class="col-md-6">
<label class="form-label" for="<?= mdm_attr($key) ?>"><?= text(xl($label)) ?></label>
<?php if (isset($options[$key])): ?><select class="form-select" name="<?= mdm_attr($key) ?>" id="<?= mdm_attr($key) ?>">
<?php foreach ($options[$key] as $option): ?><option value="<?= mdm_attr($option) ?>" <?= $s['hl7_mdm_'.$key]===$option?'selected':'' ?>><?= mdm_attr($formatLabels[$option]??$option) ?></option><?php endforeach; ?></select>
<?php else: ?><input class="form-control" type="<?= $key==='start_date'?'date':'text' ?>" name="<?= mdm_attr($key) ?>" id="<?= mdm_attr($key) ?>" value="<?= mdm_attr($s['hl7_mdm_'.$key]) ?>"><?php endif; ?>
<?php if ($key==='note_types'): ?><div class="form-text"><?= xlt('Active native note types (use IDs):') ?>
<?php foreach ($nativeTypes as $id=>$name): ?><div><code><?= mdm_attr((string)$id) ?></code> — <?= mdm_attr((string)$name) ?></div><?php endforeach; ?>
</div><?php endif; ?>
</div><?php endforeach; ?>
<?php foreach (['hl7_assigning_authority'=>'Shared assigning authority','hl7_assigning_authority_oid'=>'Shared assigning authority OID'] as $key=>$label): ?>
<div class="col-md-6"><label class="form-label" for="<?= mdm_attr($key) ?>"><?= text(xl($label)) ?></label>
<input class="form-control" name="<?= mdm_attr($key) ?>" id="<?= mdm_attr($key) ?>" value="<?= mdm_attr($s[$key]) ?>" placeholder="<?= xla('Optional; use the same namespace as ADT') ?>"></div>
<?php endforeach; ?>
<div class="col-md-6"><label for="bearer" class="form-label"><?= xlt('HTTP bearer token (leave blank to retain)') ?></label>
<input class="form-control" type="password" id="bearer" name="bearer" autocomplete="new-password">
<label><input type="checkbox" name="clear_bearer"> <?= xlt('Clear stored token') ?></label></div>
</div></div>
<button class="btn btn-primary" type="submit"><?= xlt('Save MDM Settings') ?></button>
</form></div></body></html>
