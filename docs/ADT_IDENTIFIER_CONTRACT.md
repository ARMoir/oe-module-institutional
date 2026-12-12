# ADT source identity and identifier contract

Author: Alex Moir

The institutional ADT generator uses patient_data.pubpid as PID-3 MR and patient_data.pid as a second PID-3 PI repetition. Leading zeros are retained. If the public MRN is missing, only PI is emitted. PV1-19 is the linked native encounter number (oei_episode.eid), typed VN. PID-18 carries the institutional episode ID (oei_episode.id), typed AN with the same assigning authority, as the local account surrogate when no separate account number exists. This is an interface contract, not a claim that a financial account exists. A missing episode ID is not fabricated.

Identifier authority: explicit HL7 assigning authority, else native facility code, else native facility name, else OPENEMR (advisory warning). MSH-4 uses the explicit sending facility if present; blank uses the native code/name. Existing stored sender values are preserved. An optional verified namespace OID is serialized as HD subcomponents with ISO. Configure a common stable explicit authority across facilities sharing patient and encounter identifiers, and distinct authorities for independent databases. Do not assume a facility OID is a patient identifier namespace OID.

Example: PID-3 00012345^^^EME^MR~678^^^EME^PI; PID-18 11^^^EME^AN; PV1-19 98765^^^EME^VN.

This changes the previous identifier contract (internal PID previously labeled MR; untyped episode ID now typed AN for the account and native encounter used for the visit). Coordinate receiver migration and reconciliation before production activation. Immutable already-queued messages retain their original payload. Verify consistency with native order/result messages or receiver-side mapping; OpenEMR core ORM/ORU generation is unchanged.

A01/A04/A08 carry available chief complaint in PV2-3 and PV2-12, not valuables fields. Notifications resolve the current assigned location by episode and facility. OE-09 now includes the mapping corrections below; this remains an interface contract rather than a full HL7 conformance claim.

## OE-09 mapping improvements

- MSH-7 and event/visit datetimes include the PHP runtime timezone offset; MSH-18 declares UNICODE UTF-8. Validate the installed site's PHP timezone against stored native timestamps before deployment. Date-only DOB has no offset.
- Event occurrence uses registration, room assignment, status history, OBS conversion and discharge timestamps as recorded. EVN-5 is the local event operator where supplied (not an NPI); EVN-3 is only populated from an explicitly known planned timestamp, never a decision timestamp. The ED to OBS conversion preserves the native encounter and visit start in PV1-44.
- A02 PV1-6 carries previous location from the pre-move episode-location record. PV1-3 remains the new location. PV1-45 retains known visit end on shared patient/visit segments.
- Country is derived from recorded country code; blank remains blank. PID-13 repeats typed home and cell numbers, PID-14 carries work number, retaining the actual number and extension. Preferred language and marital status use active list metadata when a recognized mapping exists.
- Full SSN and mapped race/ethnicity are separately opt-in on ADT settings. ORU/MDM do not inherit the sensitive fields. Unmapped/multiple demographic values are not guessed.
- Native encounter provider is preferred over institutional assignment when available. Unknown class no longer defaults to emergency. Generic discharge/transfer or LWBS/elopement do not establish the destination or AMA; blank instead of guessing. ADMIT=09, SNF=03, DISCHARGE_HOME=01, AMA=07, EXPIRE=20 per HL7 table 0112.
- Existing messages queued before this change retain their original payload. Coordinate receiver compatibility for XTN, country, event timestamps and disposition changes.

Remaining: validate exact facility-specific timezone and native provider role mapping, multi-select race/ethnicity, event-specific planned times and operators where no reliable source exists, diagnosis/insurance/NK1 segment profiles and source semantics. Do not fabricate final diagnoses, plan IDs or emergency contacts.

## Optional supplemental ADT segments

Facility-scoped settings hl7_include_diagnoses, hl7_include_insurance and hl7_include_contacts are off by default. Only A01/A03/A04/A08 carry these additions. No ORU/MDM inheritance. A linked native encounter at the same facility, no explicit sensitivity, and no BH episode are required.

- NK1 precedes PV1. Active emergency-contact relations to active native person records with valid periods take priority. One active primary/ranked phone per contact. Relationship uses mapped native list metadata. Legacy contact_relationship is a free-text emergency contact name, preserved unparsed in XPN.1 if no qualifying structured contact is found; no relationship is inferred.
- DG1 follows PV1/PV2. Active encounter-linked medical problems and active authorized encounter billing diagnosis rows (ICD-10-CM, ICD-9-CM, SNOMED), deduplicated. No unrelated problem list or CPT. DG1-6 uses local U (unspecified classification); receiver must explicitly accept it. No fabricated onset or final diagnosis.
- IN1 follows DG1. Native OpenEMR 8.6 InsuranceService::getEffectiveInsuranceRows selects coverage on the encounter service date. Native qualified payer ID IN1-3, name IN1-4, group IN1-8, effective dates IN1-12/13, subscriber name/DOB IN1-16/18, level IN1-22 (coordination of benefits priority; IN1-23 is left blank), policy number IN1-36. No subscriber SSN. IN1-2 is plan name in CE.2 only, since there is no native coded plan identifier. Receivers requiring a code need a site-specific crosswalk. Skip coverage without payer or plan name.
- PV1-8 uses the native referring provider where recorded.

Enable only for a receiver that accepts the documented local profile. These are event-time snapshots, not independent clinical-change notifications. Full native authoring and downstream acceptance are outstanding. Reference: https://hl7.eu/HL7v2x/v251/hl7v251msgstruct.htm

### Supplemental failure handling and timestamp validation
Disabled supplemental data performs no eligibility lookup. A failed eligibility check omits all optional sections. Each enabled data source is isolated: a failed lookup omits that section, records a minimal diagnostic in the PHP error log (facility, episode and section, without exception text), and preserves base ADT delivery and successful sections. This is intentionally a partial snapshot; a receiver must not treat missing optional sections as explicit deletion of previously delivered data. Existing immutable queued payloads are not rewritten.

Regression tests cover UTC, Eastern standard/daylight time, both DST boundaries and explicitly offset repeated-hour timestamps. Naive native SQL timestamps use the configured PHP timezone; a repeated wall-clock hour without an offset cannot be unambiguously reconstructed. Verify the actual site storage convention before activation.

### Native authoring integration
The release acceptance suite exercises the native medical-problem form and encounter linkage, the insurance editor's authenticated internal save API (current and future policies), and the native demographics relation form with an existing synthetic patient as the contact. It retains SQL fixtures for the explicit authorized/inactive billing and procedure exclusions, payer setup and opt-in configuration. The test asserts the saved native rows and subsequent A08 content (DG1, IN1 and structured NK1), not just an HTTP success. Native UI click-by-click usability and structured telecom authoring remain separate clinical workflow acceptance items.
