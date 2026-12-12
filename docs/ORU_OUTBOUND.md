# OE-05 — Outbound laboratory ORU

Author: Alex Moir

The institutional module provides an opt-in native ORU^R01 interface. It uses a separate facility-scoped settings section, queue table (oei_hl7_oru_outbound_log), log and native background service (oei_hl7_oru_outbound). ADT transport and identifiers are reused; ORU does not depend on ADT being enabled. Neither OpenEMR core nor the demonstration Python exporter is modified.

## Installation and configuration

Fresh installations use table.sql. Existing installations must apply sql/upgrade-hl7-oru.sql before enabling ORU. Open Institutional Settings and scroll to HL7 v2 ORU Outbound below ADT. The existing OpenEMR background services runner handles delivery; no module-specific scheduler is required during logged-in use. Configure an explicit report export start date, destination, processing ID and result eligibility. Test mode is the default. The start date filters native report dates; previously discovered reports remain tracked. Do not enable historical export unless approved. Assign a shared stable patient/account/visit authority in the existing HL7 settings, even if ADT delivery is disabled.

## Status policy

Native preliminary reports map to OBR-25 P or A for mixed preliminary/final observations, with OBX-11 P or F as appropriate; preliminary transmission is disabled by default. Explicit final reports with all final observations map to F. Explicit corrected reports with corrected/final observations map to C at report level and C/F at observation level. Final and corrected eligibility are enabled by default, but the interface itself is disabled. Report/result statuses are taken from native status lists, not inferred from review status. No unsupported observation is silently omitted from a report. Canceled/error results, removed observations, and changes to previously final reports without explicit correction status require reconciliation, logged as review errors, not speculative D/W messages. Automatic invalidation and full lifecycle reconciliation are deferred until an agreed profile exists.

## Identity, codes, delivery

Native linked patient, institutional episode/account and encounter fields are reused from ADT. OBR-2 uses a qualified native order/sequence key; OBR-3 uses a stable report ID. OBX-4 uses a stable native observation ID. Local codes are 99OE; an alternate LOINC code is included only when the matching catalog has a unique configured standard_code in LOINC format. Site validation of catalog mappings is still required. Units and ranges are preserved without claiming unverified UCUM coding. Unsupported file-backed data is held for review.

The scanner uses bounded pages and revisits report IDs to detect value/status changes even without reliable update timestamps. Each report revision and source fingerprint is persisted in the queue; unchanged source is not re-enqueued. The native worker retains immutable payload and control ID during retries, and earlier failed revisions must be resolved before later ones can be delivered. Raw log access is restricted to the existing admin/facility scope. Never change a destination to replay previously queued PHI; reconcile with the original receiving system first. Existing queue payloads are not regenerated.

This is an initial implementation requiring synthetic integration tests and site-specific verification before clinical deployment. Native manual ordering, result finalization, report correction, transport acknowledgments, restart behavior, date boundaries, concurrent changes, report deletion and receiver-side identity reconciliation must be tested before production use. No automatic sending of inbound/invalidated results or MDM is included.
