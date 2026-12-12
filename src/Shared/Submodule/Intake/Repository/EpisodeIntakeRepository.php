<?php

/**
 * src/Shared/Submodule/Intake/Repository/EpisodeIntakeRepository.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

namespace OpenEMR\Modules\Institutional\Shared\Submodule\Intake\Repository;

use OpenEMR\Modules\Institutional\Core\Repository\EpisodeRepository;

final class EpisodeIntakeRepository
{
    public function __construct(private readonly EpisodeRepository $episodes) {}

    public function create(
        int $pid, int $facilityId, string $arrivalMode,
        ?int $esi, ?string $chiefComplaint, ?string $triageNote, ?int $userId
    ): int {
        return $this->episodes->createArrival($pid, $facilityId, $chiefComplaint, $esi, $userId, $arrivalMode, $triageNote);
    }
}



