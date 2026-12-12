<?php

/**
 * public/hl7_oru_log.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Alex Moir
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

require_once __DIR__ . '/_bootstrap.php';

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Modules\Institutional\Core\Service\AclGuard;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Oru\Repository\OruOutboundLogRepository;
use OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository\SettingsRepository;

AclGuard::requireAdmin();

// ORU has independent settings and is not gated by the ADT feature.

$facilityId = (int)$_oei_facilityId;
if (!sqlQuery("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='oei_hl7_oru_outbound_log'")) {
    http_response_code(503);
    exit(xlt('Apply the ORU schema migration before viewing the ORU log.'));
}
$logRepo    = new OruOutboundLogRepository();
$settings   = new SettingsRepository();

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$csrf = CsrfUtils::collectCsrfToken(session:$session);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
        http_response_code(403);
        exit('CSRF validation failed');
    }
    if (($_POST['action'] ?? '') === 'retry') {
        $queued = $logRepo->requeue($facilityId, (int)($_POST['log_id'] ?? 0));
        header('Location: hl7_oru_log.php?facility_id=' . $facilityId . '&retry_result=' . ($queued ? 'queued' : 'unchanged'));
        exit;
    }
}

// Raw message view (AJAX / modal)
if (isset($_GET['raw']) && is_numeric($_GET['raw'])) {
    AclGuard::requireAdmin();
    $detail = $logRepo->getDetail((int)$_GET['raw']);
    if (!$detail || (int)$detail['facility_id'] !== $facilityId) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: text/plain; charset=utf-8');
    // Replace HL7 CR segments with visible line breaks for readability
    echo str_replace("\r", "\n", (string)($detail['message_body'] ?? ''));
    exit;
}

$rows    = $logRepo->listRecent($facilityId, 200);
$summary = $logRepo->summary24h($facilityId);
$queueCounts = $logRepo->queueCounts($facilityId);
$_hlPids = array_values(array_unique(array_filter(array_map(fn($r)=>(int)($r['pid']??0), $rows??[]))));
$_hlPatientNames = oei_patient_names($_hlPids);
$href    = institutional_bootstrap5_href($manifest);

// Settings summary for header
$hlEnabled   = $settings->get($facilityId, 'hl7_oru_enabled')  === '1';
$hlTransport = $settings->get($facilityId, 'hl7_oru_transport') ?: 'MLLP';
$hlEndpoint  = $hlTransport === 'HTTP'
    ? $settings->get($facilityId, 'hl7_oru_http_url')
    : ($settings->get($facilityId, 'hl7_oru_mllp_host') . ':' . ($settings->get($facilityId, 'hl7_oru_mllp_port') ?: '2576'));
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title><?= xlt('HL7 ORU Outbound Log') ?></title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <?php if ($href): ?><link href="<?= htmlspecialchars($href) ?>" rel="stylesheet"><?php endif; ?>
  <style>
    .badge-sent  { background:#198754; color:#fff; }
    .badge-error { background:#dc3545; color:#fff; }
    .badge-nack  { background:#fd7e14; color:#fff; }
    pre { background:#1e1e2e; color:#cdd6f4; font-size:.78rem; border-radius:6px; padding:1rem; overflow-x:auto; white-space:pre-wrap; }
  </style>
  <link rel="stylesheet" href="<?= institutional_theme_css_href() ?>">
</head>
<?php $__bgClass = ($_oei_theme ?? 'light') === 'dark' ? 'bg-dark text-light' : 'bg-light text-dark'; ?>
<body class="<?= $__bgClass ?>">
<div class="container-fluid py-3">

  <div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
    <h1 class="h4 mb-0"><?= xlt('HL7 ORU Outbound Log') ?></h1>
    <div class="d-flex gap-2">
      <a class="btn btn-sm btn-outline-secondary"
         href="hl7_oru_settings.php?facility_id=<?= urlencode((string)$facilityId) ?>"><?= xlt('Settings') ?></a>
      <a class="btn btn-sm btn-outline-secondary"
         href="ed_board.php?facility_id=<?= urlencode((string)$facilityId) ?>"><?= xlt('ED Board') ?></a>
    </div>
  </div>

  <?php if (isset($_GET['retry_result'])): ?>
    <div class="alert alert-info"><?= ($_GET['retry_result'] === 'queued') ? xlt('Message queued for background delivery.') : xlt('Message not eligible for retry.') ?></div>
  <?php endif; ?>
  <!-- Status bar -->
  <div class="row g-2 mb-3">
    <div class="col-auto">
      <div class="card px-3 py-2 text-center <?= $hlEnabled ? 'border-success' : 'border-secondary' ?>">
        <div class="fw-bold <?= $hlEnabled ? 'text-success' : 'text-secondary' ?>">
          <?= $hlEnabled ? '● ENABLED' : '○ DISABLED' ?>
        </div>
        <div class="small text-muted"><?= htmlspecialchars($hlTransport) ?></div>
      </div>
    </div>
    <div class="col-auto">
      <div class="card px-3 py-2">
        <div class="small text-muted"><?= xlt('Endpoint') ?></div>
        <div class="fw-semibold small"><?= htmlspecialchars($hlEndpoint ?: '—') ?></div>
      </div>
    </div>
    <div class="col-auto">
      <div class="card px-3 py-2 text-center">
        <div class="fw-bold text-success"><?= (int)$summary['sent'] ?></div>
        <div class="small text-muted"><?= xlt('Sent 24h') ?></div>
      </div>
    </div>
    <div class="col-auto">
      <div class="card px-3 py-2 text-center">
        <div class="fw-bold text-danger"><?= (int)$summary['error'] ?></div>
        <div class="small text-muted"><?= xlt('Errors 24h') ?></div>
      </div>
    </div>
    <div class="col-auto">
      <div class="card px-3 py-2 text-center">
        <div class="fw-bold text-warning"><?= (int)$summary['nack'] ?></div>
        <div class="small text-muted"><?= xlt('NACKs 24h') ?></div>
      </div>
    </div>
  </div>

  <div class="row g-2 mb-3">
    <?php foreach (['pending'=>'Pending','sending'=>'Sending','retry'=>'Retry waiting'] as $key=>$label): ?>
      <div class="col-auto"><div class="card px-3 py-2 text-center">
        <div class="fw-bold"><?= $queueCounts[$key] ?></div>
        <div class="small text-muted"><?= xlt($label) ?></div>
      </div></div>
    <?php endforeach; ?>
  </div>

  <!-- Log table -->
  <div class="card shadow-sm">
    <div class="card-header d-flex align-items-center justify-content-between">
      <span><?= xlt('Recent Messages') ?> (<?= count($rows) ?>)</span>
      <a class="btn btn-sm btn-outline-secondary"
         href="hl7_oru_log.php?facility_id=<?= urlencode((string)$facilityId) ?>"><?= xlt('Refresh') ?></a>
    </div>
    <div class="table-responsive">
      <table class="table table-sm table-hover align-middle mb-0">
        <thead class="table-light">
          <tr>
            <th><?= xlt('Time') ?></th>
            <th><?= xlt('Event') ?></th>
            <th><?= xlt('Episode') ?></th>
            <th><?= xlt('Patient') ?></th>
            <th><?= xlt('Transport') ?></th>
            <th><?= xlt('Endpoint') ?></th>
            <th><?= xlt('Status') ?></th>
            <th><?= xlt('ACK') ?></th>
            <th><?= xlt('Attempts') ?></th>
            <th><?= xlt('Next attempt') ?></th>
            <th><?= xlt('Error') ?></th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $r):
            $st = strtolower((string)($r['status'] ?? ''));
            $ackCode = '';
            if (preg_match('/(?:^|\r)MSA\|([A-Z]{2})(?:\||\r|$)/', (string)($r['ack_body'] ?? ''), $match)) {
                $ackCode = $match[1];
            }
            $badgeCls = match ($st) { 'sent' => 'badge-sent', 'nack' => 'badge-nack', 'pending','sending','retry' => 'text-bg-secondary', default => 'badge-error' };
            ?>
          <tr>
            <td class="text-nowrap small"><?= htmlspecialchars((string)$r['sent_datetime']) ?></td>
            <td><code><?= htmlspecialchars((string)$r['event_type']) ?></code><br><small><?= xlt('Report') ?> <?= (int)$r['report_id'] ?> / <?= xlt('Revision') ?> <?= (int)$r['revision'] ?></small></td>
            <td><?= htmlspecialchars((string)$r['episode_id']) ?></td>
            <td><?= oei_fmt_patient((int)($r['pid']??0), $_hlPatientNames) ?></td>
            <td class="small"><?= htmlspecialchars((string)$r['transport_type']) ?></td>
            <td class="small text-muted text-truncate" style="max-width:180px;"><?= htmlspecialchars((string)$r['endpoint']) ?></td>
            <td><span class="badge <?= $badgeCls ?>"><?= htmlspecialchars(strtoupper($st)) ?></span></td>
            <td><code><?= htmlspecialchars($ackCode ?: '—') ?></code></td>
            <td><?= empty($r['queued_datetime']) ? '—' : (int)$r['attempt_count'] ?></td>
            <td class="small"><?= htmlspecialchars((string)($r['next_attempt_datetime'] ?? '—')) ?></td>
            <td class="small text-danger text-truncate" style="max-width:200px;">
              <?= htmlspecialchars((string)($r['error_message'] ?? '')) ?>
            </td>
            <td>
              <button class="btn btn-sm btn-outline-secondary"
                      onclick="showRaw(<?= (int)$r['id'] ?>, <?= urlencode((string)$facilityId) ?>)"><?= xlt('Raw') ?></button>
              <?php if (in_array($st,['error','nack'],true) && !empty($r['queued_datetime'])): ?>
                <form method="post" action="hl7_oru_log.php?facility_id=<?= $facilityId ?>" class="d-inline">
                  <input type="hidden" name="csrf_token_form" value="<?= attr($csrf) ?>">
                  <input type="hidden" name="action" value="retry">
                  <input type="hidden" name="log_id" value="<?= (int)$r['id'] ?>">
                  <button class="btn btn-sm btn-outline-warning" onclick="return confirm('<?= xla('Retry original message? It may already have been received, and newer events may have been delivered.') ?>');"><?= xlt('Retry') ?></button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if (empty($rows)): ?>
          <tr><td colspan="12" class="text-center text-muted py-4"><?= xlt('No outbound messages yet') ?></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

</div><!-- /container -->

<!-- Raw message modal -->
<div class="modal fade" id="rawModal" tabindex="-1">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title"><?= xlt('Raw HL7 Message') ?></h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <pre id="rawContent">Loading…</pre>
      </div>
    </div>
  </div>
</div>

<?php if ($href): ?>
    <?= institutional_bootstrap5_js_tag() ?>
<?php endif; ?>
<script>
function showRaw(logId, facilityId) {
    const modal = new bootstrap.Modal(document.getElementById('rawModal'));
    document.getElementById('rawContent').textContent = 'Loading…';
    modal.show();
    fetch('hl7_oru_log.php?facility_id=' + facilityId + '&raw=' + logId)
        .then(r => r.text())
        .then(t => { document.getElementById('rawContent').textContent = t; })
        .catch(() => { document.getElementById('rawContent').textContent = 'Error loading message.'; });
}
</script>
</body>
</html>









