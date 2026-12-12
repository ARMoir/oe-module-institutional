<?php
// Render ORU and MDM with the same routing/ACK controls as ADT, independently scoped.
use OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Service\Hl7InterfaceSettings;
foreach (['oru'=>'ORU','mdm'=>'MDM'] as $family=>$label):
    $prefix='hl7_'.$family.'_';
    $v=static fn(string $key): string => (string)($settings[$prefix.$key]??'');
    $checks=$family==='oru'?['preliminary'=>'Send preliminary and partial reports','final'=>'Send final reports','corrected'=>'Send explicitly corrected reports']:['edits'=>'Send eligible edits of unavailable documents (T08)'];
    $options=[
        'processing_id'=>['T'=>'T — Test','P'=>'P — Production'],
        'transport'=>['MLLP'=>'MLLP (TCP)','HTTP'=>'HTTP / HTTPS'],
        'ack_validate_control_id'=>['1'=>'Strict — require MSA-2 to match MSH-10','0'=>'Compatibility — ignore ACK control ID'],
        'ack_accepted_codes'=>['AA,CA'=>'AA and CA','AA'=>'AA only','CA'=>'CA only'],
        'format'=>['TX'=>'TX — plain text, ~ line breaks','FT'=>'FT — formatted text, HL7 line breaks','MULTI'=>'Multiple TX OBX segments','ED'=>'ED — Base64 plain text','HTML'=>'ED — Base64 sanitized HTML'],
        'availability'=>['AV'=>'AV — available for patient care','UN'=>'UN — unavailable for patient care'],
    ];
    $fields=[
        'processing_id'=>['Processing ID',4], 'transport'=>['Transport',4],
        'mllp_host'=>['MLLP Host',8], 'mllp_port'=>['MLLP Port',4],
        'ack_validate_control_id'=>['MLLP ACK control ID validation',12],
        'ack_accepted_codes'=>['Accepted MLLP ACK codes',4],
        'mllp_connect_timeout'=>['MLLP connection timeout (seconds)',4],
        'mllp_ack_timeout'=>['MLLP ACK timeout (seconds)',4],
        'max_attempts'=>['Maximum automatic delivery attempts',6],
        'retry_interval_seconds'=>['Retry interval (seconds)',6],
        'http_url'=>['HTTP Endpoint URL',12], 'http_bearer'=>['HTTP Bearer Token',6],
        'sending_app'=>['Sending Application (MSH-3)',6],
        'sending_facility'=>['Sending Facility (MSH-4)',6],
        'receiving_app'=>['Receiving Application (MSH-5)',6],
        'receiving_facility'=>['Receiving Facility (MSH-6)',6],
        'start_date'=>[$family==='oru'?'Report export start date':'Document export start date',6],
    ];
    if ($family==='mdm') {
        $fields+=['format'=>['Document format',6],'availability'=>['Document availability (TXA-19)',6],'note_types'=>['Allowed native note-type IDs (comma separated)',12]];
    }
    $limits=['mllp_port'=>65535,'mllp_connect_timeout'=>120,'mllp_ack_timeout'=>300,'max_attempts'=>100,'retry_interval_seconds'=>86400];
?>
<div class="col-12" id="hl7-<?= attr($family) ?>-settings">
    <div class="card shadow-sm mb-4" data-hl7-family="<?= attr($family) ?>">
        <div class="card-header d-flex align-items-center justify-content-between">
            <span class="fw-semibold"><?= text(xl('HL7 v2').' '.$label.' '.xl('Outbound')) ?></span>
            <span class="badge <?= $v('enabled')==='1'?'text-bg-success':'text-bg-secondary' ?>"><?= $v('enabled')==='1'?xlt('Enabled'):xlt('Disabled') ?></span>
        </div>
        <div class="card-body"><div class="row g-3">
            <input type="hidden" name="<?= attr($prefix.'present') ?>" value="1">
            <div class="col-12">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" id="<?= attr($prefix.'enabled') ?>" name="<?= attr($prefix.'enabled') ?>" value="1" <?= $v('enabled')==='1'?'checked':'' ?>>
                    <label class="form-check-label fw-semibold" for="<?= attr($prefix.'enabled') ?>"><?= text(xl('Enable HL7').' '.$label.' '.xl('outbound messaging')) ?></label>
                </div>
                <div class="form-text"><?= xlt('Independent interface; shares the patient and encounter assigning authority above. A start date is required before enabling.') ?></div>
                <?php foreach ($checks as $key=>$caption): ?>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="<?= attr($prefix.$key) ?>" name="<?= attr($prefix.$key) ?>" value="1" <?= $v($key)==='1'?'checked':'' ?>>
                    <label class="form-check-label" for="<?= attr($prefix.$key) ?>"><?= xlt($caption) ?></label>
                </div>
                <?php endforeach; ?>
                <div class="form-text"><?= $family==='oru'?xlt('Canceled, erroneous, deleted and ambiguous results require clinical reconciliation.'):xlt('Only authorized active notes of allowed types are eligible. Sensitive encounters are excluded. Authorization is not proof of signature; changes to available documents require reconciliation.') ?></div>
            </div>
            <?php foreach ($fields as $key=>[$caption,$width]):
                $id=$prefix.$key;
                $mode=in_array($key,['http_url','http_bearer'],true)?'HTTP':(in_array($key,['mllp_host','mllp_port'],true)?'MLLP':'');
                $inactive=$mode!=='' && $v('transport')!==$mode;
            ?>
            <div class="col-12 col-md-<?= (int)$width ?>" <?= $mode!==''?'data-hl7-transport="'.attr($mode).'"':'' ?> <?= $inactive?'hidden':'' ?>>
                <label class="form-label" for="<?= attr($id) ?>"><?= xlt($caption) ?></label>
                <?php if (isset($options[$key])): ?>
                    <select class="form-select" id="<?= attr($id) ?>" name="<?= attr($id) ?>" <?= $key==='transport'?'data-hl7-transport-select':'' ?>>
                        <?php foreach ($options[$key] as $value=>$name): ?>
                        <option value="<?= attr((string)$value) ?>" <?= $v($key)===(string)$value?'selected':'' ?>><?= xlt($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <input class="form-control <?= in_array($key,['mllp_host','mllp_port','http_url','http_bearer','sending_app','sending_facility','receiving_app','receiving_facility'],true)?'font-monospace':'' ?>" id="<?= attr($id) ?>" name="<?= attr($id) ?>"
                        type="<?= isset($limits[$key])?'number':($key==='start_date'?'date':($key==='http_url'?'url':($key==='http_bearer'?'password':'text'))) ?>"
                        value="<?= attr($key==='http_bearer'?'':$v($key)) ?>" <?= isset($limits[$key])?'min="1" max="'.(int)$limits[$key].'" required':'' ?> <?= $inactive?'disabled':'' ?> <?= $key==='http_bearer'?'autocomplete="new-password"':'' ?>>
                <?php endif; ?>
                <?php if ($key==='http_bearer'): ?>
                    <div class="form-text"><?= xlt('Leave blank to retain the stored token.') ?></div>
                    <label><input type="checkbox" name="<?= attr($prefix.'clear_bearer') ?>" <?= $inactive?'disabled':'' ?>> <?= xlt('Clear stored token') ?></label>
                <?php elseif ($key==='sending_facility'): ?>
                    <div class="form-text"><?= xlt('The shared sender identity is resolved from ADT settings and the native facility. Keep sender values consistent.') ?></div>
                <?php elseif ($key==='note_types'): ?>
                    <div class="form-text"><?= xlt('Active native note types (use IDs):') ?>
                    <?php foreach (Hl7InterfaceSettings::nativeTypes() as $nativeId=>$nativeTitle): ?>
                        <div><code><?= text((string)$nativeId) ?></code> — <?= text((string)$nativeTitle) ?></div>
                    <?php endforeach; ?></div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div></div>
    </div>
</div>
<?php endforeach; ?>
