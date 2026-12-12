<?php

/**
 * src/Operations/Submodule/Settings/Repository/SettingsRepository.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

namespace OpenEMR\Modules\Institutional\Operations\Submodule\Settings\Repository;

/**
 * SettingsRepository v2.1 — adds facility_name key.
 *
 * facility_name: display name for the facility on dashboards.
 *   When set, takes priority over the OpenEMR facility table name.
 *   Leave blank to fall back to OpenEMR facility name or "Facility N".
 *   This makes the module fully self-contained for multi-facility identity.
 */
final class SettingsRepository
{
    public static function defaults(): array
    {
        return [
            // Identity — our own table, no OpenEMR dependency
            'facility_name'               => '',
            'institutional_enabled'       => '0',
            'facility_operational_mode'   => '',
            'facility_default_context'    => 'FULL',
            'facility_enabled_contexts_json' => '',
            'facility_home_page'          => '',
            'facility_manifest_profile'   => '',
            'facility_feature_overrides_json' => '',

            // Clinical thresholds
            'facility_default_id'         => '1',
            'door_to_room_target_min'     => '30',
            'door_to_provider_target_min' => '60',
            'lwbs_threshold_min'          => '120',
            'obs_runway_warning_hours'    => '6',
            'boarding_alert_hours'        => '4',
            'esi_high_acuity_max'         => '2',

            // HL7 ADT outbound
            'hl7_enabled'                 => '0',
            'hl7_event_codes'             => 'A01,A02,A03,A04,A08',
            'hl7_transport'               => 'MLLP',
            'hl7_mllp_host'               => '127.0.0.1',
            'hl7_mllp_port'               => '2575',
            'hl7_ack_validate_control_id' => '1',
            'hl7_ack_accepted_codes'       => 'AA,CA',
            'hl7_mllp_connect_timeout'     => '5',
            'hl7_mllp_ack_timeout'         => '30',
            'hl7_max_attempts'             => '5',
            'hl7_retry_interval_seconds'   => '60',
            'hl7_http_url'                => '',
            'hl7_http_bearer'             => '',
            'hl7_sending_app'             => 'OE-INSTITUTIONAL',
            'hl7_sending_facility'        => '',
            'hl7_assigning_authority'     => '',
            'hl7_assigning_authority_oid' => '',
            'hl7_receiving_app'           => '',
            'hl7_receiving_facility'      => '',
            'hl7_processing_id'           => 'T',
            'hl7_include_ssn'             => '0',
            'hl7_include_race_ethnicity'  => '0',
            'hl7_include_diagnoses'       => '0',
            'hl7_include_insurance'       => '0',
            'hl7_include_contacts'        => '0',

            // Independent outbound laboratory interface
            'hl7_oru_enabled'             => '0',
            'hl7_oru_transport'           => 'MLLP',
            'hl7_oru_mllp_host'           => '127.0.0.1',
            'hl7_oru_mllp_port'           => '2576',
            'hl7_oru_ack_validate_control_id' => '1',
            'hl7_oru_ack_accepted_codes'  => 'AA',
            'hl7_oru_mllp_connect_timeout' => '5',
            'hl7_oru_mllp_ack_timeout'    => '30',
            'hl7_oru_max_attempts'        => '5',
            'hl7_oru_retry_interval_seconds' => '60',
            'hl7_oru_http_url'            => '',
            'hl7_oru_http_bearer'         => '',
            'hl7_oru_sending_app'         => 'OE-INSTITUTIONAL',
            'hl7_oru_sending_facility'    => '',
            'hl7_oru_receiving_app'       => '',
            'hl7_oru_receiving_facility'  => '',
            'hl7_oru_processing_id'       => 'T',
            'hl7_oru_preliminary'         => '0',
            'hl7_oru_final'               => '1',
            'hl7_oru_corrected'           => '1',
            'hl7_oru_start_date'          => '',

            // Independent outbound clinical documentation
            'hl7_mdm_enabled'             => '0',
            'hl7_mdm_transport'           => 'MLLP',
            'hl7_mdm_mllp_host'           => '127.0.0.1',
            'hl7_mdm_mllp_port'           => '2577',
            'hl7_mdm_ack_validate_control_id' => '1',
            'hl7_mdm_ack_accepted_codes'  => 'AA',
            'hl7_mdm_mllp_connect_timeout' => '5',
            'hl7_mdm_mllp_ack_timeout'    => '30',
            'hl7_mdm_max_attempts'        => '5',
            'hl7_mdm_retry_interval_seconds' => '60',
            'hl7_mdm_http_url'            => '',
            'hl7_mdm_http_bearer'         => '',
            'hl7_mdm_sending_app'         => 'OE-INSTITUTIONAL',
            'hl7_mdm_sending_facility'    => '',
            'hl7_mdm_receiving_app'       => '',
            'hl7_mdm_receiving_facility'  => '',
            'hl7_mdm_processing_id'       => 'T',
            'hl7_mdm_start_date'          => '',
            'hl7_mdm_format'              => 'TX',
            'hl7_mdm_note_types'          => '',
            'hl7_mdm_edits'               => '1',
            'hl7_mdm_availability'        => 'AV',

            // Triage standard (requires mts_triage feature flag)
            // Values: ESI | MTS | CTAS
            'triage_standard'             => 'ESI',

            // IP clinical defaults (inpatient floor board & discharge planning)
            // LOS targets by service — used as fallback when no per-episode value is set
            'ip_expected_los_medsurg'     => '4',
            'ip_expected_los_telemetry'   => '3',
            'ip_expected_los_icu'         => '7',
            'ip_expected_los_ortho'       => '3',
            // Discharge operations
            'ip_discharge_target_hour'    => '11',   // AM hour facilities aim for discharge
            'ip_los_warning_hours'        => '24',   // hours before expected LOS to colour amber

            // AL vitals alert thresholds — frail elderly norms differ from acute settings
            'al_bp_systolic_high'         => '160',  // mmHg
            'al_bp_systolic_low'          => '90',   // mmHg
            'al_hr_high'                  => '110',  // bpm
            'al_hr_low'                   => '50',   // bpm
            'al_spo2_critical'            => '93',   // % — alert
            'al_spo2_low'                 => '96',   // % — warning
            'al_weight_gain_alert_kg'     => '0.9',  // kg gain since last reading

            // IP vitals alert thresholds — tighter than AL (acute clinical norms)
            'ip_bp_systolic_high'          => '180',  // mmHg
            'ip_bp_systolic_low'           => '80',   // mmHg
            'ip_hr_high'                   => '120',  // bpm
            'ip_hr_low'                    => '45',   // bpm
            'ip_spo2_critical'             => '90',   // % — red alert
            'ip_spo2_low'                  => '94',   // % — yellow warning

            // UI appearance
            // Values: light | dark
            'ui_theme'                    => 'light',
        ];
    }

    public function get(int $facilityId, string $key): string
    {
        if (!function_exists('sqlQuery')) {
            return (string)(self::defaults()[$key] ?? '');
        }
        $row = sqlQuery(
            "SELECT setting_value FROM oei_settings WHERE facility_id=? AND setting_key=? LIMIT 1",
            [$facilityId, $key]
        );
        return $row ? (string)$row['setting_value'] : (string)(self::defaults()[$key] ?? '');
    }

    public function set(int $facilityId, string $key, string $value, ?int $userId = null): void
    {
        if (!function_exists('sqlStatement')) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        sqlStatement(
            "INSERT INTO oei_settings (facility_id, setting_key, setting_value, updated_by_user_id, updated_datetime)
             VALUES (?,?,?,?,?)
             ON DUPLICATE KEY UPDATE
               setting_value=VALUES(setting_value),
               updated_by_user_id=VALUES(updated_by_user_id),
               updated_datetime=VALUES(updated_datetime)",
            [$facilityId, $key, $value, $userId, $now]
        );
    }

    /** @param array<string,string> $values */
    public function setMany(int $facilityId, array $values, ?int $userId = null): void
    {
        foreach ($values as $k => $v) {
            $this->set($facilityId, $k, $v, $userId);
        }
    }

    /** @return array<string,string> */
    public function all(int $facilityId): array
    {
        $result = self::defaults();
        if (!function_exists('sqlStatement')) {
            return $result;
        }
        $res = sqlStatement(
            "SELECT setting_key, setting_value FROM oei_settings WHERE facility_id=?",
            [$facilityId]
        );
        while ($row = sqlFetchArray($res)) {
            $result[(string)$row['setting_key']] = (string)$row['setting_value'];
        }
        return $result;
    }
}















