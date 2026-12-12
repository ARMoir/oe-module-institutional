<?php
/** @author Alex Moir */
function oei_hl7_mdm_outbound_worker(): void
{
    if (PHP_SAPI !== 'cli') { return; }
    require_once __DIR__ . '/vendor/autoload.php';
    if (!\OpenEMR\Common\Database\QueryUtils::querySingleRow(
        "SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='oei_hl7_mdm_outbound_log'",[],false
    )) { return; }
    $settings = new \OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository\SettingsRepository();
    (new \OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Mdm\Service\MdmDiscoveryService($settings))->run();
    (new \OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\OutboundQueueWorker($settings, false, true))->run();
}
