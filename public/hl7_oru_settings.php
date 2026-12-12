<?php
/** Legacy bookmarked settings URL; all settings now live on Institutional Settings. */
declare(strict_types=1);
ob_start();
require_once __DIR__ . '/_bootstrap.php';
\OpenEMR\Modules\Institutional\Core\Service\AclGuard::requireAdmin();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit(xlt('Reload Institutional Settings before saving.'));
}
header('Location: settings.php?facility_id='.(int)$_oei_facilityId.'#hl7-oru-settings');
exit;
