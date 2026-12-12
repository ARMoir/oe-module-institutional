# OE-12 — Inbound ADT and external enterprise registration

Author: Alex Moir

Status: **Proposed future enhancement — deferred.** This document is a design proposal only. No inbound endpoint, listener, schema changes or processing service are implemented by this proposal.

## Motivation

A hospital may use OpenEMR and the institutional module as a departmental emergency department information system (EDIS) while retaining its primary EHR (for example MEDITECH, Epic or Oracle Health) for enterprise registration, patient identity, billing and inpatient workflows. An inbound ADT interface would allow patients registered in the primary EHR to appear on the institutional ED tracking board without duplicate registration.

Support standalone OpenEMR, externally registered departmental deployments and explicitly configured hybrid deployments. Existing standalone behavior must remain unchanged by default.

## Proposed architecture

Primary hospital EHR → hospital interface engine → authenticated HTTP HL7 v2 ingestion endpoint → durable inbound queue → ADT validation and identity resolution → native OpenEMR patient/encounter services → institutional episode and tracking board services.

Use a transport-independent processor. MLLP termination may be provided by a hospital interface engine; do not require an embedded long-running PHP listener or any particular third-party gateway. Reuse the existing outbound queue's architectural patterns where appropriate, without conflating inbound and outbound processing.

- Authenticate and authorize each source, scope it to explicitly mapped facilities, use TLS, enforce payload limits and keep the endpoint disabled by default.
- Persist receipt and source/control ID before issuing a positive receipt acknowledgment; distinguish receipt from successful application processing using a negotiated acknowledgment contract. Preserve original payload and audit outcome with restricted access and configurable retention.
- Deduplicate by source identity and message control ID, distinguish conflicting reuse of a control ID, and make processing transactional and idempotent. Serialize related events or otherwise guard against out-of-order updates. Provide retry, quarantine and authorized manual reconciliation/reprocessing.
- Suppress outbound echo of inbound changes while allowing legitimate locally originated updates to flow back to the enterprise system.

## Identity and data ownership

The enterprise MRN, account, encounter and assigning authority are not necessarily the local OpenEMR identifiers. Maintain a durable cross-reference keyed by source namespace, identifier type and identifier value. Preserve leading zeros and full authority information (including universal ID/type where present). Never replace OpenEMR primary keys with external identifiers or automatically match ambiguous records by name/DOB alone.

| Enterprise information | Local association |
| --- | --- |
| PID-3 MR and other typed identifiers | Native patient PID and public MRN cross-reference |
| PID-18 enterprise account | Institutional episode/account association |
| PV1-19 enterprise visit number | Native encounter and institutional episode association |
| MSH-3/4 and PV1-3 facility/location | Configured source, facility and location mappings |

Respect the existing local ADT contract in [ADT_IDENTIFIER_CONTRACT.md](ADT_IDENTIFIER_CONTRACT.md). When returning orders, results and reports to the primary EHR, preserve its original patient/account/visit identifiers through explicitly configured outbound mapping. Multiple facilities sharing a patient namespace must not create duplicate patients. Establish which system owns each demographic, registration, clinical and disposition field; missing fields in a partial update must not silently erase existing information. Conflicting identity, location, or lifecycle events require review rather than guessing.

## Phased event support

| Phase | Events | Proposed behavior |
| --- | --- | --- |
| 1 | A04, A08, A28, A31 | Register or update patients through native services; create a linked ED encounter/episode only for a mapped ED registration; update existing visit context when appropriate. A28/A31 demographic-only events do not create ED visits. |
| 2 | A01, A02, A03, A05 | Handle admit, transfer, discharge and pre-registration under the configured ownership and facility/location rules; do not create non-ED episodes indiscriminately. Preserve chart documentation. |
| 3 | A11, A12, A13 | Cancel admission, transfer or discharge with audited lifecycle reconciliation; do not delete clinical records. |
| 4 | A40 | Patient merge only after defining safe native merge semantics, cross-reference reassignment, conflict handling and operator review. |

The event table is a proposed interface profile, not a complete HL7 conformance claim. Agree on versions, event structures, required fields, local codes, null/empty behavior and acknowledgment modes with each sending system.

## Future acceptance criteria

Use disposable native OpenEMR release environments (8.5/8.6 where supported) and synthetic HL7 fixtures. Verify:

- An external ED A04 creates one native patient/encounter and a correctly linked institutional episode, visible on the ED board; replay creates no duplicates.
- A08 updates permitted fields without losing identifiers, room assignment or existing chart data. A28/A31 do not inadvertently register an ED visit.
- Distinct authorities with identical MRNs remain distinct; shared namespaces, leading zeros, account/visit mappings and ambiguous matches are handled safely.
- Non-ED events, unauthorized sources, unmapped facilities, malformed messages, duplicate/conflicting control IDs, out-of-order events and processing failures are handled explicitly.
- Queue durability, acknowledgments, retry/reprocessing, rollback, concurrent registration and suppression of outbound echo work as specified.
- Later phases verify transfer, closure, cancellations and merge safeguards, with clinical documentation preserved.
- Standalone registration and outbound ADT remain backward compatible when inbound is disabled.

## Deferred follow-on integrations

Inbound results, outbound orders, clinical reports and discharge summaries would complete a bidirectional departmental integration. These are separate enhancements requiring interface-specific clinical validation. Before production deployment, address privacy/security, access controls, audit retention, downtime reconciliation, clinical safety and site-specific acceptance.

## Scope

Keep the future implementation within the institutional module where practical, using native OpenEMR services and avoiding unnecessary core modifications. Keep the module independent of proprietary interface engines and HL7Gateway. This proposal is intentionally deferred until current interoperability and workflow enhancements are validated.
