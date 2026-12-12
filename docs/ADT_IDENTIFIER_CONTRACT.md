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
