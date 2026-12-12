<?php
/** @author Alex Moir */
// Native background service entry point. Including this file does not start delivery.
function oei_hl7_outbound_worker(): void
{
    if (PHP_SAPI !== 'cli') {
        return;
    }
    require_once __DIR__ . '/vendor/autoload.php';
    $worker = new \OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\OutboundQueueWorker(
        new \OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository\SettingsRepository()
    );
    $worker->run();
}
