<?php
/** @author Alex Moir */
function oei_hl7_oru_outbound_worker(): void
{
    if (PHP_SAPI !== 'cli') { return; }
    require_once __DIR__ . '/vendor/autoload.php';
    $settings = new \OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository\SettingsRepository();
    (new \OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Oru\Service\OruDiscoveryService($settings))->run();
    (new \OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\OutboundQueueWorker($settings, true))->run();
}
