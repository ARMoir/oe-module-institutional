<?php

/**
 * src/Submodule/Hl7Adt/Service/AdtNotificationService.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

namespace OpenEMR\Modules\Institutional\Submodule\Hl7Adt\Service;

use OpenEMR\Modules\Institutional\Submodule\Hl7Adt\Repository\Hl7OutboundLogRepository;
use OpenEMR\Modules\Institutional\Submodule\Settings\Repository\SettingsRepository;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Repository\Hl7OutboundLogRepository as QueueRepository;
use OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository\SettingsRepository as QueueSettings;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\AdtNotificationService as QueueNotifier;

// Compatibility facade: all notification paths use the same durable queue.
final class AdtNotificationService
{
    private QueueNotifier $notifier;

    public function __construct(SettingsRepository $settings, Hl7OutboundLogRepository $log)
    {
        $this->notifier = new QueueNotifier(new QueueSettings(), new QueueRepository());
    }
    public function notifyArrival(array $episode, int $facilityId): void { $this->notifier->notifyArrival($episode, $facilityId); }
    public function notifyAdmit(array $episode, int $facilityId): void { $this->notifier->notifyAdmit($episode, $facilityId); }
    public function notifyTransfer(array $episode, int $facilityId, ?array $location = null): void { $this->notifier->notifyTransfer($episode, $facilityId, $location); }
    public function notifyUpdate(array $episode, int $facilityId): void { $this->notifier->notifyUpdate($episode, $facilityId); }
    public function notifyDischarge(array $episode, int $facilityId): void { $this->notifier->notifyDischarge($episode, $facilityId); }
}
