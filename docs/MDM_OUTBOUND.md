# OE-13 — Outbound clinical document MDM

Author: Alex Moir

## Initial scope
Native active authorized clinical notes in form_clinical_notes with a unique institutional episode and native encounter, a live clinical_notes parent form, a matching facility, and an explicitly allowed active note type. Authorization is OpenEMR's user authorization flag, **not a signature**. The initial exporter deliberately excludes behavioral-health episodes and encounters with an explicit sensitivity value. Do not export sensitive notes merely because a facility administrator can configure the interface. Site-specific consent, access, confidentiality and receiver agreements are required.

## Configuration
OpenEMR 8.6 minimum. Fresh installation uses table.sql; existing installations apply sql/upgrade-hl7-mdm.sql. The independent native background service is oei_hl7_mdm_outbound. Institutional Settings includes the MDM outbound section immediately below ORU, with a separate MDM Log. MDM is off by default; set a start date and explicit native note-type IDs from Clinical_Note_Type, e.g. progress_note, emergency_department_note, discharge_summary (only those approved at the site). No wildcard. MLLP default port 2577, test processing ID T, strict ACK control ID and AA. HTTP uses the existing transport contract (successful HTTP response, not necessarily a downstream clinical acceptance). Separate routing, queue, retry and settings from ADT and ORU; shared patient, account, visit and assigning authority.

## Message contract
HL7 v2.5.1 MDM^T02^MDM_T02 and MDM^T08^MDM_T02; MSH, EVN, PID, PV1, TXA, OBX. TXA-2 is the native local document type code (IS); TXA-3 TEXT; TXA-9 originating native user if resolvable (not authentication); TXA-12 qualified stable OE-NOTE-<native id> EI; TXA-17 DO, not AU; TXA-19 configured AV or UN. OBX-3 carries native note-type title and an explicitly mapped LOINC from active Clinical_Note_Type notes/codes metadata when unambiguous, otherwise local 99OE. TXA-12 is not a filename/title. TXA-25 is not used in v2.5.1. No fabricated signature, author or filename.

- TX (default): escape literal HL7 delimiters first, then join logical lines with ~. Blank lines preserved.
- FT: join escaped lines with HL7 .br formatting escape.
- MULTI: one TX OBX per line with sequential set and sub-IDs.
- ED: Base64 UTF-8 plain text, ED.2 TEXT, ED.3 plain.
- HTML: Base64 UTF-8 sanitized HTML, ED.2 TEXT, ED.3 html. Attributes including remote links are removed; active or embedded media requires review. Text conversion preserves headings, paragraphs, list items and table separators. No PDF/file or CCDA export yet.

## Lifecycle
The document ID remains stable across revisions; each queue entry has an immutable message and control ID. The first eligible note queues T02. Unchanged content is not requeued. T08 is only valid for documents previously unavailable for patient care: only a receiver profile explicitly configured for UN may use T08, and both previous and current availability must be UN. The default AV workflow queues T02 and holds later edits for reconciliation. Native note changes alone do not establish a legal addendum, replacement, cancellation or authentication; T04/T06/T10/T11 and signature-aware workflows are future enhancements. Unlinking, deactivation, deletion and loss of eligibility are review errors. Retried messages are not rerouted when the destination changes. Delivery also rechecks active note/form eligibility, facility and encounter linkage, assigning authority and configured availability; ineligible queued notes are held for reconciliation. Earlier failed delivery revisions block later revisions of that note.

This is an initial implementation. Validate with synthetic notes and a receiver before production use; native note authoring UI, consent/policy, linked documents, replacements and receiver reconciliation are outside the initial acceptance scope.

References: [HL7 v2.5.1 T02](https://www.hl7.eu/HL7v2x/v251/hl7v251eventT02.htm), [T08](https://www.hl7.eu/HL7v2x/v251/hl7v251eventT08.htm), [native clinical note save handler](https://github.com/openemr/openemr/blob/v8_6_0/interface/forms/clinical_notes/save.php).
