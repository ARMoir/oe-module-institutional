<?php

/**
 * src/Shared/Submodule/Disposition/Controller/DispositionController.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

namespace OpenEMR\Modules\Institutional\Shared\Submodule\Disposition\Controller;

use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\PendingEventService;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Modules\Institutional\Shared\Submodule\Disposition\Repository\DispositionRepository;
use OpenEMR\Modules\Institutional\Shared\Submodule\Disposition\Repository\EpisodeEventRepository;

final class DispositionController
{
    public function __construct(
        private readonly DispositionRepository $repo,
        private readonly EpisodeEventRepository $events,
        private readonly ?PendingEventService $pending = null
    ) {}

    /** @return array<string,mixed> */
    public function handle(int $facilityId, int $episodeId, int $pid, ?int $eid, ?int $userId): array
    {
        $csrf = CsrfUtils::collectCsrfToken(session:SessionWrapperFactory::getInstance()->getActiveSession());
        $message = '';

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            if (!CsrfUtils::verifyCsrfToken($_POST['csrf_token_form'] ?? '', $session)) {
                die('CSRF validation failed');
            }
            $code        = strtoupper(trim((string)($_POST['disposition_code'] ?? '')));
            $destination = trim((string)($_POST['destination'] ?? '')) ?: null;
            $decision    = trim((string)($_POST['decision_datetime'] ?? ''));
            $depart      = trim((string)($_POST['depart_datetime'] ?? ''));
            $admitFlag   = !empty($_POST['admit_flag']) ? 1 : 0;
            $notes       = trim((string)($_POST['notes'] ?? '')) ?: null;

            $decisionSql = $decision ? str_replace('T', ' ', $decision) . ':00' : null;
            $departSql   = $depart   ? str_replace('T', ' ', $depart)   . ':00' : null;

            if ($code !== '') {
                $before = $this->repo->getByEpisode($episodeId);
                $this->repo->upsert($episodeId, $pid, $eid, $facilityId,
                    $code, $destination, $decisionSql, $departSql, $admitFlag, $notes, $userId);

                $after = $this->repo->getByEpisode($episodeId);
                if ($after && $this->pending) {
                    $this->pending->emit($episodeId, $facilityId, PendingEventService::dispositionEvents($before,$after));
                }
                $now = date('Y-m-d H:i:s');
                if ($decisionSql) {
                    $this->events->addEvent($episodeId, $pid, $eid, $facilityId, 'DECISION', $decisionSql, $userId);
                }
                if ($departSql) {
                    $this->events->addEvent($episodeId, $pid, $eid, $facilityId, 'DEPART', $departSql, $userId);
                }
                $message = xlt('Disposition saved.');
            }
        }

        return [
            'disposition' => $this->repo->getByEpisode($episodeId) ?: [],
            'csrf'        => $csrf,
            'message'     => $message,
        ];
    }
}



