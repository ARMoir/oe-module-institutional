# ADT source identity and identifier contract

Author: Alex Moir

The institutional ADT generator uses patient_data.pubpid as PID-3 MR and patient_data.pid as a second PID-3 PI repetition. Leading zeros are retained. If the public MRN is missing, only PI is emitted. PV1-19 is the linked native encounter number (oei_episode.eid), typed VN. PID-18 is empty because the module has no verified patient account number.

Identifier authority: explicit HL7 assigning authority, else native facility code, else native facility name, else OPENEMR (advisory warning). MSH-4 uses the explicit sending facility if present; blank uses the native code/name. Existing stored sender values are preserved. An optional verified namespace OID is serialized as HD subcomponents with ISO. Configure a common stable explicit authority across facilities sharing patient and encounter identifiers, and distinct authorities for independent databases. Do not assume a facility OID is a patient identifier namespace OID.

Example: PID-3 00012345^^^EME^MR~678^^^EME^PI; PV1-19 98765^^^EME^VN.

This changes the previous identifier contract (internal PID labeled MR and episode ID used as account/visit). Coordinate receiver migration and reconciliation before production activation. Immutable already-queued messages retain their original payload. Verify consistency with native order/result messages or receiver-side mapping; OpenEMR core ORM/ORU generation is unchanged.

A01/A04/A08 carry available chief complaint in PV2-3 and PV2-12, not valuables fields. Notifications resolve the current assigned location by episode and facility. This is not full HL7 profile conformance; prior transfer location, remaining event-specific fields, demographics, timezone offsets, diagnoses and insurance remain separate work.
