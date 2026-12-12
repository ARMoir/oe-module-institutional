<?php

/**
 * src/Shared/Submodule/AdtLite/Service/AdtService.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

namespace OpenEMR\Modules\Institutional\Shared\Submodule\AdtLite\Service;

use OpenEMR\Modules\Institutional\Core\Repository\EpisodeRepository;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\AdtNotificationService;
use OpenEMR\Modules\Institutional\Shared\Submodule\AdtLite\Repository\LocationHistoryRepository;
use OpenEMR\Modules\Institutional\Shared\Submodule\AdtLite\Repository\LocationRepository;
use OpenEMR\Modules\Institutional\Shared\Submodule\BedMgmt\Repository\EpisodeLocationRepository;
use OpenEMR\Modules\Institutional\Shared\Submodule\Triage\Service\VitalsSchedulerService;

final class AdtService
{
    public function __construct(
        private readonly EpisodeRepository $episodes,
        private readonly LocationHistoryRepository $history,
        private readonly ?LocationRepository $locations = null,
        private readonly ?AdtNotificationService $adt = null,
        private readonly ?VitalsSchedulerService $vitalsScheduler = null,
        private readonly ?EpisodeLocationRepository $episodeLocs = null
    )
    {
    }

    public function assignLocation(
        int $episodeId,
        int $pid,
        ?int $eid,
        int $facilityId,
        ?int $locationId,
        string $reason = 'ROOMED',
        ?int $userId = null
    ): void
    {
        $episode = $this->episodes->fetchOne($episodeId);
        if (!$episode || !\OpenEMR\Modules\Institutional\Core\Service\FacilityRequestScope::matches($episode,$facilityId,$pid,$eid)) {
            throw new \RuntimeException('Episode does not belong to the selected facility or patient');
        }
        $location = $locationId !== null ? $this->locations?->findById($locationId) : null;
        if ($locationId !== null && (!$location || (int)$location['facility_id'] !== $facilityId || (int)$location['is_active'] !== 1)) {
            throw new \RuntimeException('Location does not belong to the selected facility or is inactive');
        }
        $previous = $this->episodeLocs?->getCurrentForEpisode($episodeId);
        if ($previous && (int)$previous['facility_id'] !== $facilityId) {
            throw new \RuntimeException('Existing location belongs to a different facility; reconcile first');
        }
        $now = date('Y-m-d H:i:s');
        $this->history->closeOpenHistory($episodeId, $now);
        $this->history->openHistory($pid, $eid, $facilityId, $episodeId, $locationId, $now, $reason);
        $this->episodes->updateLastStatus($episodeId, $now);

        // ── Sync oei_episode_location (read by fetchBoard for location_name) ───
        if ($this->episodeLocs !== null) {
            $this->episodeLocs->moveEpisode(
                $episodeId, $pid, $eid, $facilityId,
                $locationId, null, $userId, $reason
            );
        }

        // ── Auto-schedule vitals checks on rooming ────────────────────────────
        if ($this->vitalsScheduler !== null && $locationId !== null) {
            $this->vitalsScheduler->scheduleForEd($episodeId, $pid, $eid, $facilityId, $userId);
        }

        // ── A02 Transfer ──────────────────────────────────────────────────────
        if ($this->adt !== null && ($previous === null || (int)$previous['location_id'] !== $locationId)) {
            $episode = $this->episodes->fetchOne($episodeId);
            $location = null;
            if ($locationId !== null && $this->locations !== null) {
                $location = $this->locations->findById($locationId);
            }
            if ($episode !== null) {
                $episode['previous_location']=$previous;
                $episode['event_datetime']=$now;
                $episode['event_operator_id']=$userId;
                $this->adt->notifyTransfer($episode, $facilityId, $location);
            }
        }
    }
}






