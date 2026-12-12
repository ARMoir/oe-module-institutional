<?php

/**
 * src/Operations/Submodule/Hl7Adt/Service/AdtNotificationService.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Service;

use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Builder\AdtMessageBuilder;
use OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Repository\Hl7OutboundLogRepository;
use OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository\SettingsRepository;

/**
 * Generates an immutable outbound message and enqueues it without network I/O.
 *
 * Designed to be called fire-and-forget from existing service hooks.
 * Errors are caught, logged, and never bubble up to the caller —
 * a failed HL7 send must never block clinical workflow.
 *
 * Configuration (via oei_settings):
 *   hl7_enabled            1|0
 *   hl7_transport          MLLP|HTTP
 *   hl7_mllp_host          hostname or IP
 *   hl7_mllp_port          default 2575
 *   hl7_ack_validate_control_id  1 (strict, default) | 0 (compatibility)
 *   hl7_http_url           full URL for HTTP transport
 *   hl7_http_bearer        optional Bearer token
 *   hl7_sending_app        MSH.3 default OE-INSTITUTIONAL
 *   hl7_sending_facility   MSH.4 default OPENEMR
 *   hl7_receiving_app      MSH.5
 *   hl7_receiving_facility MSH.6
 *   hl7_processing_id      P|T  (production|test)
 */
final class AdtNotificationService
{
    private SettingsRepository      $settings;
    private Hl7OutboundLogRepository $log;

    public function __construct(
        SettingsRepository       $settings,
        Hl7OutboundLogRepository $log
    ) {
        $this->settings = $settings;
        $this->log      = $log;
    }

    // -----------------------------------------------------------------------
    // Public event triggers — call from existing service hooks
    // -----------------------------------------------------------------------

    /** A04 — patient registered / arrived. Call from IntakeService / EpisodeRepository::createArrival(). */
    public function notifyArrival(array $episode, int $facilityId): void
    {
        $this->dispatch('A04', $episode, $facilityId);
    }

    /** A01 — patient admitted to observation. Call from ObsService::startObs(). */
    public function notifyAdmit(array $episode, int $facilityId): void
    {
        $this->dispatch('A01', $episode, $facilityId);
    }

    /** A02 — patient location changed. Call from AdtService::assignLocation(). */
    public function notifyTransfer(array $episode, int $facilityId, ?array $location = null): void
    {
        $this->dispatch('A02', $episode, $facilityId, $location);
    }

    /** A08 — patient info / status updated. Call from EpisodeRepository::appendStatusHistory(). */
    public function notifyUpdate(array $episode, int $facilityId): void
    {
        $this->dispatch('A08', $episode, $facilityId);
    }

    /** A03 — patient discharged / episode closed. Call from EpisodeRepository::closeWithDisposition(). */
    public function notifyDischarge(array $episode, int $facilityId): void
    {
        $this->dispatch('A03', $episode, $facilityId);
    }

    // -----------------------------------------------------------------------
    // Core dispatcher
    // -----------------------------------------------------------------------

    public function notifyPending(string $eventCode, array $episode, int $facilityId): void
    {
        if (in_array($eventCode, ['A14','A15','A16','A25','A26','A27'], true)) {
            $this->dispatch($eventCode, $episode, $facilityId);
        }
    }

    private function dispatch(
        string $eventCode,
        array  $episode,
        int    $facilityId,
        ?array $location = null
    ): void {
        $pid = (int)($episode['pid'] ?? 0);
        $eid = (int)($episode['id'] ?? 0);
        if ($pid <= 0 || $eid <= 0) {
            return;
        }

        try {
            // Keep configuration and delivery failures inside the boundary.
            if ((int)($episode['facility_id'] ?? 0) !== $facilityId ||
                $this->settings->get($facilityId, 'hl7_enabled') !== '1') {
                return;
            }
            $enabledEvents = explode(',', $this->settings->get($facilityId, 'hl7_event_codes'));
            if (!in_array($eventCode, $enabledEvents, true)) {
                return;
            }
            $patient = $this->fetchPatient($pid);
            if ($patient === null) {
                return;
            }

            // Fetch current assigned location for status and admission events too.
            if ($location === null && function_exists('sqlQuery')) {
                $location = sqlQuery(
                    "SELECT l.* FROM oei_episode_location h
                     JOIN oei_location l ON l.id = h.location_id AND l.facility_id = h.facility_id
                     WHERE h.episode_id = ? AND h.facility_id = ? AND h.end_datetime IS NULL
                     ORDER BY h.start_datetime DESC, h.id DESC LIMIT 1",
                    [$eid, $facilityId]
                ) ?: null;
            }
            if (function_exists('sqlQuery') && !empty($episode['eid'])) {
                $native=sqlQuery("SELECT class_code,provider_id,referring_provider_id FROM form_encounter WHERE pid=? AND encounter=? AND facility_id=? LIMIT 1",
                    [$pid,(int)$episode['eid'],$facilityId]);
                if ($native) {
                    $episode['native_class_code']=$native['class_code'];
                    $episode['native_provider_id']=$native['provider_id'];
                    $episode['native_referring_provider_id']=$native['referring_provider_id'];
                    if (in_array($eventCode,['A01','A03','A04','A08'],true)) {
                        // A failed eligibility check must omit all supplemental
                        // data, not suppress the base ADT notification.
                        $episode['adt_supplemental'] = [];
                        try {
                            $episode['adt_supplemental'] = (new AdtSupplementalDataService())->load(
                                $episode,$patient,$this->settings->all($facilityId));
                        } catch (\Throwable) {
                            error_log('Institutional ADT: supplemental eligibility failed; facility='.$facilityId.'; episode='.$eid);
                        }
                    }
                }
            }
            $builder = $this->makeBuilder($facilityId);
            $message = match ($eventCode) {
                'A01' => $builder->buildA01($episode, $patient, $location),
                'A02' => $builder->buildA02($episode, $patient, $location),
                'A03' => $builder->buildA03($episode, $patient, $location),
                'A04' => $builder->buildA04($episode, $patient, $location),
                'A08' => $builder->buildA08($episode, $patient, $location),
                'A14','A15','A16','A25','A26','A27' => $builder->buildPending($eventCode, $episode, $patient, $location),
                default => throw new \InvalidArgumentException("Unknown event code: {$eventCode}"),
            };

            $this->sendAndLog($eventCode, $message, $episode, $facilityId);

        } catch (\Throwable $e) {
            // Log the failure without rethrowing — never block clinical workflow
            try {
                $this->log->record(
                    $eid, $pid, $facilityId,
                    $eventCode,
                    'INTERNAL', 'N/A',
                    '',
                    'ERROR', null,
                    substr($e->getMessage(), 0, 1000)
                );
            } catch (\Throwable) {
                error_log('Institutional: unable to record HL7 delivery failure.');
            }
        }
    }

    private function sendAndLog(string $eventCode, string $message, array $episode, int $facilityId): void
    {
        $transport = strtoupper($this->settings->get($facilityId, 'hl7_transport') ?: 'MLLP');
        $endpoint = $transport === 'HTTP'
            ? $this->settings->get($facilityId, 'hl7_http_url')
            : ($this->settings->get($facilityId, 'hl7_mllp_host') ?: '127.0.0.1') . ':'
                . ((int)($this->settings->get($facilityId, 'hl7_mllp_port') ?: '2575'));
        $this->log->enqueue((int)$episode['id'], (int)$episode['pid'], $facilityId,
            $eventCode, $transport, $endpoint, $message);
    }

    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    private function makeBuilder(int $facilityId): AdtMessageBuilder
    {
        $native = function_exists('sqlQuery') ? (sqlQuery(
            "SELECT facility_code, name FROM facility WHERE id = ? LIMIT 1", [$facilityId]
        ) ?: []) : [];
        $identity = AdtSourceIdentity::resolve($this->settings->all($facilityId), $native);
        return new AdtMessageBuilder(
            $this->settings->get($facilityId, 'hl7_sending_app')       ?: 'OE-INSTITUTIONAL',
            $identity['sender'],
            $this->settings->get($facilityId, 'hl7_receiving_app')      ?: '',
            $this->settings->get($facilityId, 'hl7_receiving_facility') ?: '',
            $this->settings->get($facilityId, 'hl7_processing_id')      ?: 'P',
            $identity['authority'],
            $identity['oid'],
            $this->settings->get($facilityId,'hl7_include_ssn')==='1',
            $this->settings->get($facilityId,'hl7_include_race_ethnicity')==='1'
        );
    }

    /** @return array<string,mixed>|null */
    private function fetchPatient(int $pid): ?array
    {
        if (!function_exists('sqlQuery')) {
            return null;
        }
        $row = sqlQuery(
            "SELECT pid, pubpid, fname, lname, mname, suffix, title, DOB, sex, ss, phone_home, phone_cell, phone_biz,
                    street, city, state, postal_code, country_code, language, status, race, ethnicity, contact_relationship, phone_contact
             FROM patient_data
             WHERE pid = ? LIMIT 1",
            [$pid]
        );
        return $row ?: null;
    }
}



