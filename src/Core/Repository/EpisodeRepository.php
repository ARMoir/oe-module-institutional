<?php

/**
 * src/Core/Repository/EpisodeRepository.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

namespace OpenEMR\Modules\Institutional\Core\Repository;

use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Modules\Institutional\Core\Service\NativeEncounterService;
use OpenEMR\Modules\Institutional\Core\Service\QuickArrivalPatientService;
use OpenEMR\Services\EncounterService;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service\AdtNotificationService;

final class EpisodeRepository
{
    public function __construct(
        private readonly ?AdtNotificationService $adt = null
    )
    {
    }

    public function createArrival(
        int $pid, int $facilityId, ?string $chiefComplaint, ?int $esi, ?int $userId,
        ?string $arrivalMode = null, ?string $triageNote = null, ?array $confirmedPatient = null
    ): int {
        if ($pid <= 0 || $facilityId <= 0) {
            throw new \RuntimeException(xlt('Select a patient and facility.'));
        }
        $native = new NativeEncounterService();
        $native->checkPermission($userId);
        // Instantiate before the transaction; core may initialize missing UUIDs.
        $encounters = new EncounterService();
        $episodeId = QueryUtils::inTransaction(function () use (
            $pid, $facilityId, $chiefComplaint, $esi, $userId, $arrivalMode, $triageNote, $native, $encounters, $confirmedPatient
        ): int {
            if ($confirmedPatient !== null) {
                QuickArrivalPatientService::verify($confirmedPatient, $pid);
            }
            // Serialize both registration paths for this patient. An active
            // ED/OBS episode at this facility must be resolved on the board.
            $patient = QueryUtils::querySingleRow(
                'SELECT pid, uuid, squad FROM patient_data WHERE pid = ? FOR UPDATE',
                [$pid]
            );
            if (!$patient) {
                throw new \RuntimeException(xlt('Patient not found.'));
            }
            $squad = (string)($patient['squad'] ?? '');
            if ($squad !== '' && !AclMain::aclCheckCore('squads', $squad)) {
                throw new \RuntimeException(xlt('New encounters not authorized.'));
            }
            if (QueryUtils::querySingleRow(
                "SELECT id FROM oei_episode WHERE pid = ? AND facility_id = ?
                    AND status = 'ACTIVE' AND type IN ('ED', 'OBS') LIMIT 1 FOR UPDATE",
                [$pid, $facilityId]
            )) {
                throw new \RuntimeException(xlt('An active ED or observation episode already exists at this facility. Use the tracking board.'));
            }

            $now = date('Y-m-d H:i:s');
            $eid = $native->create($encounters, $patient, $facilityId, $now, $chiefComplaint, (int)$userId);
            $id = (int)QueryUtils::sqlInsert(
                "INSERT INTO oei_episode
                    (pid, eid, facility_id, type, start_datetime, chief_complaint, acuity_esi,
                     arrival_mode, triage_note, last_status_update, created_by_user_id, created_datetime)
                 VALUES (?, ?, ?, 'ED', ?, ?, ?, ?, ?, ?, ?, ?)",
                [$pid, $eid, $facilityId, $now, $chiefComplaint, $esi,
                 $arrivalMode, $triageNote, $now, $userId, $now]
            );
            if ($id <= 0) {
                throw new \RuntimeException(xlt('Unable to create the ED episode.'));
            }
            QueryUtils::sqlStatementThrowException(
                "INSERT INTO oei_episode_status_history (episode_id, status_code, set_by_user_id, set_datetime, note)
                 VALUES (?, 'WAITING', ?, ?, NULL)",
                [$id, $userId, $now]
            );
            return $id;
        });

        // Do not publish A04 until the encounter and episode are committed.
        if ($this->adt !== null) {
            try {
                $episode = $this->fetchOne($episodeId);
                if ($episode !== null) {
                    $episode['event_operator_id']=$userId;
                    $this->adt->notifyArrival($episode, $facilityId);
                }
            } catch (\Throwable $e) {
                // A notification failure must not report a committed arrival as
                // failed or encourage the operator to register it again.
                error_log('Institutional: A04 notification failed after ED registration.');
            }
        }
        return $episodeId;
    }

    public function appendStatusHistory(int $episodeId, string $statusCode, ?int $userId, ?string $note = null, ?string $now = null, bool $notify = true): void
    {
        if (!function_exists('sqlStatement')) {
            return;
        }
        $now = $now ?: date('Y-m-d H:i:s');
        sqlStatement(
            "INSERT INTO oei_episode_status_history (episode_id, status_code, set_by_user_id, set_datetime, note)
             VALUES (?, ?, ?, ?, ?)",
            [$episodeId, $statusCode, $userId, $now, $note]
        );
        $this->updateLastStatus($episodeId, $now);

        // ── A08 Update ────────────────────────────────────────────────────────
        // Skip WAITING — that fires as A04 from createArrival already.
        if ($notify && $this->adt !== null && $statusCode !== 'WAITING') {
            $episode = $this->fetchOne($episodeId);
            if ($episode !== null) {
                $episode['event_datetime']=$now;
                $episode['event_operator_id']=$userId;
                $this->adt->notifyUpdate($episode, (int)$episode['facility_id']);
            }
        }
    }

    public function updateLastStatus(int $episodeId, string $now): void
    {
        if (!function_exists('sqlStatement')) {
            return;
        }
        sqlStatement("UPDATE oei_episode SET last_status_update = ? WHERE id = ?", [$now, $episodeId]);
    }

    public function setType(int $episodeId, string $type, string $now): void
    {
        if (!function_exists('sqlStatement')) {
            return;
        }
        sqlStatement("UPDATE oei_episode SET type = ?, last_status_update = ? WHERE id = ?", [$type, $now, $episodeId]);
    }

    public function closeWithDisposition(int $episodeId, string $disposition, string $now, ?int $userId = null): void
    {
        if (!function_exists('sqlStatement')) {
            return;
        }

        // Fetch before closing so we still have ACTIVE status for the message
        $episode = $this->fetchOne($episodeId);

        sqlStatement(
            "UPDATE oei_episode SET disposition = ?, status = 'CLOSED', end_datetime = ?, last_status_update = ? WHERE id = ?",
            [$disposition, $now, $now, $episodeId]
        );

        // ── A03 Discharge ─────────────────────────────────────────────────────
        if ($episode !== null && $this->adt !== null) {
            $episode['disposition'] = $disposition;
            $episode['end_datetime'] = $now;
            $episode['event_datetime'] = $now;
            $episode['event_operator_id'] = $userId;
            $this->adt->notifyDischarge($episode, (int)$episode['facility_id']);
        }
    }

    /** Fetch a single episode row by ID. */
    public function fetchOne(int $episodeId): ?array
    {
        if (!function_exists('sqlQuery')) {
            return null;
        }
        $row = sqlQuery(
            "SELECT id, pid, eid, facility_id, type, status, start_datetime, end_datetime,
                    chief_complaint, acuity_esi, disposition, provider_user_id, arrival_mode
             FROM oei_episode WHERE id = ? LIMIT 1",
            [$episodeId]
        );
        return $row ?: null;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function fetchBoard(int $facilityId, int $limit = 200): array
    {
        $sql = "SELECT
                    e.id, e.pid, e.eid, e.facility_id, e.type, e.start_datetime, e.chief_complaint,
                    e.acuity_esi, e.provider_user_id, e.status, e.disposition, e.last_status_update,
                    p.pid AS acl_patient_pid,p.squad AS acl_squad,
                    fe.encounter AS acl_encounter,fe.sensitivity AS acl_sensitivity,
                    l.name AS location_name,
                    l.location_type AS location_type,
                    bhs.observation_level AS bh_observation_level,
                    bhs.risk_suicide AS bh_risk_suicide,
                    bhs.risk_violence AS bh_risk_violence,
                    bhs.elopement_risk AS bh_elopement_risk,
                    bhs.is_involuntary AS bh_involuntary,
                    op.protocol_key AS obs_protocol_key,
                    disp.disposition_code AS plan_disposition_code,
                    disp.destination      AS plan_destination,
                    (
                        SELECT t.task_type FROM oei_task t
                        WHERE t.episode_id = e.id AND t.status = 'OPEN'
                        ORDER BY t.due_datetime ASC, t.id ASC
                        LIMIT 1
                    ) AS next_task_type,
                    (
                        SELECT t.due_datetime FROM oei_task t
                        WHERE t.episode_id = e.id AND t.status = 'OPEN'
                        ORDER BY t.due_datetime ASC, t.id ASC
                        LIMIT 1
                    ) AS next_task_due,
                    (
                        SELECT sh.status_code
                        FROM oei_episode_status_history sh
                        WHERE sh.episode_id = e.id
                        ORDER BY sh.set_datetime DESC, sh.id DESC
                        LIMIT 1
                    ) AS workflow_status
                FROM oei_episode e
                LEFT JOIN patient_data p ON p.pid=e.pid
                LEFT JOIN form_encounter fe ON fe.pid=e.pid AND fe.encounter=e.eid
                LEFT JOIN oei_bh_boarding bh ON bh.episode_id = e.id
                LEFT JOIN oei_episode_location h
                  ON h.episode_id = e.id AND h.end_datetime IS NULL
                LEFT JOIN oei_location l
                  ON l.id = h.location_id
                LEFT JOIN oei_bh_safety bhs
                  ON bhs.episode_id = e.id
                LEFT JOIN oei_obs_plan op
                  ON op.episode_id = e.id AND op.status = 'ACTIVE'
                LEFT JOIN oei_episode_disposition disp
                  ON disp.episode_id = e.id
                WHERE e.facility_id = ? AND e.status = 'ACTIVE'
                ORDER BY e.start_datetime DESC
                LIMIT " . (int)$limit;

        if (!function_exists('sqlStatement')) {
            return [];
        }
        $res = sqlStatement($sql, [$facilityId]);
        $rows = [];
        while ($row = sqlFetchArray($res)) {
            if (!\OpenEMR\Modules\Institutional\Core\Service\FacilityRequestScope::canReadClinicalRow($row)) { continue; }
            unset($row['acl_patient_pid'],$row['acl_squad'],$row['acl_encounter'],$row['acl_sensitivity']);
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Fetch episodes by date range (start_datetime).
     *
     * @return array<int,array<string,mixed>>
     */
    public function fetchByDateRange(int $facilityId, string $start, string $end, int $limit = 1000): array
    {
        if (!function_exists('sqlStatement')) {
            return [];
        }
        $sql = "SELECT
                    e.id, e.pid, e.eid, e.facility_id, e.type, e.start_datetime, e.end_datetime,
                    e.disposition, e.status, e.chief_complaint, e.acuity_esi,
                    e.provider_user_id, e.triage_completed_datetime, e.triage_datetime,
                    bh.placement_status AS bh_status
                FROM oei_episode e
                LEFT JOIN oei_bh_boarding bh ON bh.episode_id = e.id
                WHERE e.facility_id = ? AND e.start_datetime >= ? AND e.start_datetime <= ?
                ORDER BY e.start_datetime DESC
                LIMIT " . (int)$limit;

        $res = sqlStatement($sql, [$facilityId, $start, $end]);
        $rows = [];
        while ($row = sqlFetchArray($res)) {
            $rows[] = $row;
        }
        return $rows;
    }
}






