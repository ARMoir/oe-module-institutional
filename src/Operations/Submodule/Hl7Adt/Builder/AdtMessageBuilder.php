<?php

/**
 * src/Operations/Submodule/Hl7Adt/Builder/AdtMessageBuilder.php
 *
 * Part of the oe-module-institutional module.
 *
 * @package   Institutional
 * @link      https://www.opensourcedemr.com
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   GNU General Public License 3
 */

namespace OpenEMR\Modules\Institutional\Operations\Submodule\Hl7Adt\Builder;

/**
 * Builds HL7 v2.5.1 ADT messages from module episode data.
 *
 * Supported event types:
 *   A01 - Admit / Inpatient Admit
 *   A02 - Transfer a Patient (location change)
 *   A03 - Discharge / End Visit
 *   A04 - Register a Patient (ED arrival, outpatient)
 *   A08 - Update Patient Information (status change)
 *
 * Segment order per HL7 v2.5.1 ADT chapter:
 *   MSH  EVN  PID  [PD1]  PV1  [PV2]
 *
 * Field separator:  |
 * Component sep:    ^
 * Repetition sep:   ~
 * Escape:           \
 * Subcomponent sep: &
 */
final class AdtMessageBuilder
{
    private const HL7_VERSION    = '2.5.1';
    private const FIELD_SEP      = '|';
    private const ENCODING_CHARS = '^~\\&';
    private const SEGMENT_SEP    = "\r";   // HL7 uses CR, not CRLF

    private string $sendingApplication;
    private string $sendingFacility;
    private string $receivingApplication;
    private string $receivingFacility;
    private string $assigningAuthority;
    private string $assigningAuthorityOid;
    private string $processingId;           // P=production, T=test, D=debug

    public function __construct(
        string $sendingApplication   = 'OE-INSTITUTIONAL',
        string $sendingFacility      = 'OPENEMR',
        string $receivingApplication = '',
        string $receivingFacility    = '',
        string $processingId         = 'P',
        string $assigningAuthority   = '',
        string $assigningAuthorityOid = '',
        private readonly bool $includeSsn = false,
        private readonly bool $includeRaceEthnicity = false
    ) {
        $this->sendingApplication   = $sendingApplication;
        $this->sendingFacility      = $sendingFacility;
        $this->receivingApplication = $receivingApplication;
        $this->receivingFacility    = $receivingFacility;
        $this->processingId         = $processingId;
        $this->assigningAuthority = trim($assigningAuthority) ?: (trim($sendingFacility) ?: 'OPENEMR');
        $this->assigningAuthorityOid = trim($assigningAuthorityOid);
    }

    // -----------------------------------------------------------------------
    // Public event builders
    // -----------------------------------------------------------------------

    /**
     * A01 — Admit / begin inpatient encounter.
     * Triggered by: obs start, explicit admit disposition.
     *
     * @param array<string,mixed> $episode   oei_episode row
     * @param array<string,mixed> $patient   patient_data row (pid, fname, lname, DOB, sex, ss, addr…)
     * @param array<string,mixed>|null $location  oei_location row (current assigned location)
     */
    public function buildA01(array $episode, array $patient, ?array $location = null): string
    {
        return $this->build('A01', $episode, $patient, $location);
    }

    /** A02 — Transfer a patient to a new location. */
    public function buildA02(array $episode, array $patient, ?array $location = null): string
    {
        return $this->build('A02', $episode, $patient, $location);
    }

    /** A03 — Discharge / end visit. */
    public function buildA03(array $episode, array $patient, ?array $location = null): string
    {
        return $this->build('A03', $episode, $patient, $location);
    }

    /** A04 — Register a patient (ED arrival, walk-in). */
    public function buildA04(array $episode, array $patient, ?array $location = null): string
    {
        return $this->build('A04', $episode, $patient, $location);
    }

    /** A08 — Update patient information (status change, acuity update). */
    public function buildA08(array $episode, array $patient, ?array $location = null): string
    {
        return $this->build('A08', $episode, $patient, $location);
    }

    // -----------------------------------------------------------------------
    // Core builder
    // -----------------------------------------------------------------------

    public function buildPending(string $eventCode, array $episode, array $patient, ?array $location = null): string
    {
        if (!in_array($eventCode, ['A14','A15','A16','A25','A26','A27'], true)) {
            throw new \InvalidArgumentException('Unsupported pending ADT event');
        }
        return $this->build($eventCode, $episode, $patient, $location);
    }

    /** Shared patient and visit identity for observation messages. */
    public function patientVisitSegments(array $episode, array $patient, ?array $location = null): array
    {
        return [
            $this->pid((string)($episode['pid'] ?? ''), $patient, (string)($episode['id'] ?? '')),
            $this->pv1('A08', $episode, $location),
        ];
    }

    private function build(string $eventCode, array $episode, array $patient, ?array $location): string
    {
        $now        = date('YmdHisO');
        $msgCtrlId  = $this->generateMessageControlId();
        $eventTs    = $this->hl7Datetime($episode['event_datetime'] ??
            ($eventCode === 'A03' ? ($episode['end_datetime'] ?? null) :
                (in_array($eventCode, ['A01','A04'], true) ? ($episode['start_datetime'] ?? null) : null))) ?: $now;
        $pid        = (string)($episode['pid'] ?? '');

        $segments = [
            $this->msh($now, $eventCode, $msgCtrlId),
            $this->evn($eventCode, $now, $eventTs, $episode),
            $this->pid($pid, $patient, (string)($episode['id'] ?? '')),
        ];
        $supplemental = in_array($eventCode,['A01','A03','A04','A08'],true)
            ? ($episode['adt_supplemental'] ?? []) : [];
        if (!empty($supplemental['contacts'])) {
            array_push($segments,...AdtSupplementalSegments::contacts($supplemental['contacts']));
        }
        $segments[]=$this->pv1($eventCode,$episode,$location);

        // A01/A04/A08 share ADT_A01 and carry available visit context.
        if (in_array($eventCode, ['A01', 'A04', 'A08'], true)) {
            $pv2 = $this->pv2($episode);
            if ($pv2 !== '') {
                $segments[] = $pv2;
            }
        }

        if (!empty($supplemental['diagnoses'])) {
            array_push($segments,...AdtSupplementalSegments::diagnoses($supplemental['diagnoses']));
        }
        if (!empty($supplemental['insurance'])) {
            array_push($segments,...AdtSupplementalSegments::insurance($supplemental['insurance'],$this->authorityHd()));
        }
        return implode(self::SEGMENT_SEP, $segments) . self::SEGMENT_SEP;
    }

    // -----------------------------------------------------------------------
    // Segment builders
    // -----------------------------------------------------------------------

    /** MSH — Message Header */
    private function msh(string $datetime, string $eventCode, string $controlId): string
    {
        return implode('|', [
            'MSH',
            self::ENCODING_CHARS,                          // MSH.2
            $this->esc($this->sendingApplication),         // MSH.3
            $this->esc($this->sendingFacility),            // MSH.4
            $this->esc($this->receivingApplication),       // MSH.5
            $this->esc($this->receivingFacility),          // MSH.6
            $datetime,                                     // MSH.7 date/time
            '',                                            // MSH.8 security
            'ADT^' . $eventCode . '^' . match ($eventCode) {
                'A01','A04','A08' => 'ADT_A01',
                'A02' => 'ADT_A02',
                'A03' => 'ADT_A03',
                'A14' => 'ADT_A05',
                'A15' => 'ADT_A15',
                'A16' => 'ADT_A16',
                'A25','A26','A27' => 'ADT_A21',
            },             // MSH.9 message type
            $controlId,                                    // MSH.10 control ID
            $this->processingId,                           // MSH.11
            self::HL7_VERSION,                             // MSH.12
            '', '', '', '', '',                           // MSH.13-17
            'UNICODE UTF-8',                               // MSH.18
        ]);
    }

    /** EVN — Event Type */
    private function evn(string $eventCode, string $recordedTs, string $occurredTs, array $episode): string
    {
        return implode('|', [
            'EVN',
            $eventCode,     // EVN.1 event type code
            $recordedTs,    // EVN.2 recorded date/time
            $this->hl7Datetime($episode['planned_datetime'] ?? null), // EVN.3 only known planned time
            '',             // EVN.4 event reason code
            !empty($episode['event_operator_id']) ? $this->lookupProviderNpi((int)$episode['event_operator_id'], false) : '',
            $occurredTs,    // EVN.6 event occurred
        ]);
    }

    /** PID — Patient Identification */
    private function pid(string $pid, array $patient, string $episodeId): string
    {
        $fname = $this->esc($patient['fname'] ?? '');
        $lname = $this->esc($patient['lname'] ?? '');
        $dob   = $this->hl7Date($patient['DOB'] ?? null);
        $sex   = $this->mapSex($patient['sex'] ?? '');
        $ss    = $this->includeSsn ? preg_replace('/\D/', '', (string)($patient['ss'] ?? '')) : '';
        // PID-19 is a complete SSN only; never pad or invent a partial value.
        if (strlen($ss) !== 9) { $ss = ''; }

        // Public MRN first; preserve leading zeros. Internal PID is PI, never MR.
        $identifiers = [];
        $mrn = (string)($patient['pubpid'] ?? '');
        if (trim($mrn) !== '') {
            $identifiers[] = $this->cx($mrn, 'MR');
        }
        if ($pid !== '') {
            $identifiers[] = $this->cx($pid, 'PI');
        }
        $pidList = implode('~', $identifiers);

        // PID.5 — patient name: LastName^FirstName^Middle^Suffix^Prefix
        $name = rtrim(implode('^', [$lname, $fname,
            $this->esc((string)($patient['mname'] ?? '')),
            $this->esc((string)($patient['suffix'] ?? '')),
            $this->esc((string)($patient['title'] ?? ''))]), '^');

        // PID.11 — address
        $street = $this->esc($patient['street'] ?? '');
        $city   = $this->esc($patient['city'] ?? '');
        $state  = $this->esc($patient['state'] ?? '');
        $zip    = $this->esc($patient['postal_code'] ?? '');
        $country = strtoupper(trim((string)($patient['country_code'] ?? '')));
        $country = match($country) {'US'=>'USA','CA'=>'CAN','GB'=>'GBR','AU'=>'AUS','MX'=>'MEX',default=>$country};
        if (!preg_match('/^[A-Z]{3}$/D',$country)) { $country=''; }
        $addr = rtrim($street . '^^' . $city . '^' . $state . '^' . $zip . '^' . $country, '^');

        $home=$this->phone((string)($patient['phone_home']??''),'PRN','PH');
        $cell=$this->phone((string)($patient['phone_cell']??''),'ORN','CP');
        $work=$this->phone((string)($patient['phone_biz']??''),'WPN','PH');
        $phone=implode('~',array_filter([$home,$cell],static fn($v)=>$v!==''));
        $language=$this->listCode('language',(string)($patient['language']??''),'ISO639');
        $marital=$this->listCode('marital',(string)($patient['status']??''),'HL70002');
        $race=$this->includeRaceEthnicity?$this->listCode('race',(string)($patient['race']??''),'CDCREC'):'';
        $ethnicity=$this->includeRaceEthnicity?$this->listCode('ethnicity',(string)($patient['ethnicity']??''),'CDCREC'):'';

        return implode('|', [
            'PID',
            '1',            // PID.1 set ID
            '',             // PID.2 patient ID (external) — deprecated in v2.5
            $pidList,       // PID.3 patient identifier list
            '',             // PID.4 alternate patient ID — deprecated
            $name,          // PID.5 patient name
            '',             // PID.6 mother's maiden name
            $dob,           // PID.7 DOB
            $sex,           // PID.8 sex
            '',             // PID.9 patient alias
            $race,          // PID.10 race (opt-in mapped value)
            $addr,          // PID.11 address
            '',             // PID.12 county code
            $phone,         // PID.13 phone home
            $work,          // PID.14 phone business
            $language,      // PID.15 language
            $marital,       // PID.16 marital status
            '',             // PID.17 religion
            $episodeId !== '' && $episodeId !== '0' ? $this->cx($episodeId, 'AN') : '', // PID.18: episode as local account surrogate
            $ss,            // PID.19 explicit opt-in, complete SSN
            '',             // PID.20 driver's license
            '',             // PID.21 mother's identifier
            $ethnicity,     // PID.22 ethnicity (opt-in mapped value)
        ]);
    }

    /** PV1 — Patient Visit */
    private function pv1(string $eventCode, array $episode, ?array $location): string
    {
        // PV1.2 — patient class
        $class = $this->mapEpisodeTypeToClass((string)($episode['type'] ?? ''), (string)($episode['native_class_code'] ?? ''));

        // PV1.3 — assigned patient location: PointOfCare^Room^Bed^Facility^Status^Building^Floor
        $assignedLoc = $this->location($location);
        $priorLoc = $eventCode === 'A02' ? $this->location($episode['previous_location'] ?? null) : '';
        // Receiving facility is a pending location, not the current room.
        $pendingLoc = in_array($eventCode, ['A15','A26'], true) && !empty($episode['pending_facility'])
            ? '^^^' . $this->esc((string)$episode['pending_facility']) : '';

        // PV1.4 — admission type
        $admitType = $this->mapAdmitType($episode['arrival_mode'] ?? '');

        // PV1.7 — attending doctor (if we have provider_user_id)
        $attending = '';
        // Prefer a native encounter provider when available; do not treat an
        // assigned staff member as attending merely because they are assigned.
        if (!empty($episode['native_provider_id'])) {
            $attending = $this->lookupProviderNpi((int)$episode['native_provider_id']);
        } elseif (!array_key_exists('native_provider_id',$episode) && !empty($episode['provider_user_id'])) {
            $attending = $this->lookupProviderNpi((int)$episode['provider_user_id']);
        }

        // PV1.19: native encounter number, not module episode primary key.
        $nativeEncounter = (string)($episode['eid'] ?? '');
        $visitNumber = $nativeEncounter !== '' && $nativeEncounter !== '0' ? $this->cx($nativeEncounter, 'VN') : '';

        // PV1.36 — discharge disposition (A03 only)
        $dischDispo = '';
        if ($eventCode === 'A03') {
            $dischDispo = $this->mapDisposition($episode['disposition'] ?? '');
        }

        // PV1.44 — admit date/time
        $admitDt = $this->hl7Datetime($episode['start_datetime'] ?? null);

        // PV1.45 — discharge date/time (A03 only)
        $dischDt = $this->hl7Datetime($episode['end_datetime'] ?? null);

        return implode('|', [
            'PV1',
            '1',             // PV1.1 set ID
            $class,          // PV1.2 patient class (E=Emergency, I=Inpatient, O=Outpatient)
            $assignedLoc,    // PV1.3 assigned patient location
            $admitType,      // PV1.4 admission type
            '',              // PV1.5 preadmit number
            $priorLoc,       // PV1.6 prior patient location
            $attending,      // PV1.7 attending doctor
            !empty($episode['native_referring_provider_id']) ? $this->lookupProviderNpi((int)$episode['native_referring_provider_id']) : '', // PV1.8
            '',              // PV1.9 consulting doctor
            $this->mapEpisodeTypeToService($episode['type'] ?? ''), // PV1.10 hospital service
            '',              // PV1.11 temporary location
            '',              // PV1.12 preadmit test indicator
            '',              // PV1.13 re-admission indicator
            '',              // PV1.14 admit source
            '',              // PV1.15 ambulatory status
            '',              // PV1.16 VIP indicator
            '',              // PV1.17: admitting provider is not necessarily attending
            '',              // PV1.18 patient type
            $visitNumber,    // PV1.19 visit number
            '',              // PV1.20 financial class (PV1.21-35 below)
            '', '', '', '', '', '', '', '', '', '', '', '', '', '', '',
            $dischDispo,     // PV1.36 discharge disposition
            '',              // PV1.37 discharged to location
            '',              // PV1.38 diet type
            '',              // PV1.39 servicing facility
            '',              // PV1.40 bed status
            '',              // PV1.41 account status
            $pendingLoc,     // PV1.42 pending location
            '',              // PV1.43 prior temporary location
            $admitDt,        // PV1.44 admit date/time
            $dischDt,        // PV1.45 discharge date/time
        ]);
    }

    /** PV2 — Patient Visit Additional Info */
    private function pv2(array $episode): string
    {
        $chief     = $this->esc($episode['chief_complaint'] ?? '');
        if ($chief === '') {
            return '';
        }

        return implode('|', [
            'PV2',
            '',         // PV2.1 prior pending location
            '',         // PV2.2 accommodation code
            '^' . $chief, // PV2.3 admit reason (CE.2 text)
            '',         // PV2.4 transfer reason
            '',         // PV2.5 patient valuables
            '',         // PV2.6 patient valuables location
            '',         // PV2.7 visit user code
            '',         // PV2.8 expected admit date
            '',         // PV2.9 expected discharge date
            '',         // PV2.10 estimated length of inpatient stay
            '',         // PV2.11 actual length of inpatient stay
            $chief,     // PV2.12 visit description (chief complaint)
        ]);
    }

    // -----------------------------------------------------------------------
    // Mapping helpers
    // -----------------------------------------------------------------------

    private function mapEpisodeTypeToClass(string $type, string $nativeClass): string
    {
        return match (strtoupper($type)) {
            'ED' => 'E', 'OBS' => 'O', 'IP' => 'I',
            default => match(strtoupper($nativeClass)) {
                'EMER'=>'E','IMP'=>'I','AMB'=>'O','PRENC'=>'P',default=>'U',
            },
        };
    }

    private function mapEpisodeTypeToService(string $type): string
    {
        return match (strtoupper($type)) {
            'ED'    => 'EMR',
            'OBS'   => 'OBS',
            'BH'    => 'PSY',
            'IP'    => '',
            default => '',
        };
    }

    private function mapAdmitType(string $mode): string
    {
        return match (strtoupper($mode)) {
            'EMS'       => 'E',   // Emergency
            default     => '',    // do not infer admission type from missing arrival mode
        };
    }

    private function mapSex(string $sex): string
    {
        return match (strtoupper($sex)) {
            'M', 'MALE'    => 'M',
            'F', 'FEMALE'  => 'F',
            default        => 'U',
        };
    }

    private function mapDisposition(string $code): string
    {
        // HL7 discharge disposition table 0112
        return match (strtoupper($code)) {
            'DISCHARGE_HOME'    => '01',  // explicitly home/self care
            'ADMIT'             => '09',  // admitted as inpatient to this hospital
            'SNF'               => '03',
            'AMA'               => '07',
            'EXPIRE','EXPIRED'   => '20',
            // Generic DISCHARGE/TRANSFER, LWBS and ELOPE do not establish
            // the destination or an against-medical-advice disposition.
            default             => '',
        };
    }

    /**
     * Look up provider NPI from OpenEMR users table.
     * Returns XCN with assigning authority (9) and identifier type (13).
     */
    private function lookupProviderNpi(int $userId, bool $preferNpi = true): string
    {
        if (!function_exists('sqlQuery')) {
            return '';
        }
        $row = sqlQuery(
            "SELECT fname, lname, npi FROM users WHERE id = ? LIMIT 1",
            [$userId]
        );
        if (!$row) {
            return '';
        }
        $npi   = $preferNpi && preg_match('/^\d{10}$/D',(string)($row['npi']??'')) ? $this->esc((string)$row['npi']) : '';
        $lname = $this->esc((string)($row['lname']  ?? ''));
        $fname = $this->esc((string)($row['fname']  ?? ''));
        $xcn = array_fill(0, 13, '');
        $xcn[0] = $npi !== '' ? $npi : $this->esc((string)$userId);
        $xcn[1] = $lname;
        $xcn[2] = $fname;
        $xcn[8] = $npi !== '' ? 'NPI&2.16.840.1.113883.4.6&ISO' : $this->authorityHd();
        $xcn[12] = $npi !== '' ? 'NPI' : 'PRN';
        return implode('^', $xcn);
    }

    // -----------------------------------------------------------------------
    // Formatting utilities
    // -----------------------------------------------------------------------

    private function authorityHd(): string
    {
        $namespace = $this->esc($this->assigningAuthority);
        return $this->assigningAuthorityOid === ''
            ? $namespace : $namespace . '&' . $this->esc($this->assigningAuthorityOid) . '&ISO';
    }

    private function cx(string $identifier, string $type): string
    {
        return $this->esc($identifier) . '^^^' . $this->authorityHd() . '^' . $type;
    }

    private function location(?array $location): string
    {
        if (!$location) { return ''; }
        $code=(string)($location['code']??$location['current_code']??$location['location_code']??'');
        $name=(string)($location['name']??$location['current_name']??'');
        $room=$code!==''?$code:$name;
        if ($room==='') { return ''; }
        $unit=trim((string)($location['unit_name']??''));
        return $this->esc($unit!==''?$unit:$room).'^'.$this->esc($room).'^^'.$this->esc($this->sendingFacility);
    }

    // XTN.1 (legacy number) plus use/equipment. Preserve country prefixes,
    // extension and punctuation instead of guessing an area/country code.
    private function phone(string $value,string $use,string $equipment): string
    {
        $value=trim($value);
        return $value===''?'':$this->esc($value).'^'.$use.'^'.$equipment;
    }

    // Use only active native list metadata; no inferred race/ethnicity from name
    // or language. Ambiguous/multiple stored options are not guessed.
    private function listCode(string $list,string $value,string $system): string
    {
        $value=trim($value);
        if ($value==='' || !function_exists('sqlQuery')) { return ''; }
        $row=sqlQuery("SELECT title,notes FROM list_options WHERE list_id=? AND option_id=? AND activity=1 LIMIT 1",[$list,$value]);
        if (!$row) { return ''; }
        $code=trim((string)($row['notes']??''));
        $valid=match($list) {
            'language'=>preg_match('/^[a-z]{2,3}$/D',$code),
            'marital'=>preg_match('/^[A-Z]$/D',$code),
            'race','ethnicity'=>preg_match('/^\d{4}-\d$/D',$code),
            default=>false
        };
        return $valid?$this->esc($code).'^'.$this->esc((string)$row['title']).'^'.$system:'';
    }

    /** Format SQL datetime to HL7 YYYYMMDDHHmmss with runtime timezone offset. */
    private function hl7Datetime(?string $dt): string
    {
        if (!$dt || str_starts_with($dt,'0000-00-00')) { return ''; }
        try { return (new \DateTimeImmutable($dt))->format('YmdHisO'); }
        catch (\Exception) { return ''; }
    }

    /** Format SQL date to HL7 YYYYMMDD */
    private function hl7Date(?string $d): string
    {
        if (!$d || str_starts_with($d,'0000-00-00')) { return ''; }
        return preg_match('/^\d{4}-\d{2}-\d{2}$/D',$d) && checkdate((int)substr($d,5,2),(int)substr($d,8,2),(int)substr($d,0,4))
            ? str_replace('-','',$d) : '';
    }

    /** Escape HL7 special characters in a field value. */
    private function esc(string $val): string
    {
        // Prevent embedded segment/framing controls in demographic fields.
        $val=preg_replace('/[\x00-\x1f\x7f]/',' ',$val)??'';
        return strtr($val,['\\'=>'\\E\\','|'=>'\\F\\','^'=>'\\S\\','~'=>'\\R\\','&'=>'\\T\\']);
    }

    /** Generate a unique message control ID. */
    private function generateMessageControlId(): string
    {
        return bin2hex(random_bytes(10));
    }
}



